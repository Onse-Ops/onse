<?php

namespace App\Commitments;

use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Models\Commitment;
use App\Models\ExpectedPayment;
use App\Models\PaymentCard;
use App\Models\User;
use App\Notifications\CardExpiring;
use App\Notifications\CommitmentRenews;
use App\Notifications\PaymentsDigest;
use App\Notifications\ServiceMayBeBlocked;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;

/**
 * Tells people about payments instead of waiting for them to look. Those
 * who look after a commitment hear everything about it; the paying
 * company's finance (finance.post there) hears when something is wrong, or
 * when nobody active looks after it. Run daily, after the matcher: an
 * urgent warning once per payment, one digest a day.
 */
final class PaymentAlerts
{
    /** Transfers need someone to make them: said a little ahead. */
    private const AHEAD_BY_HAND = 3;

    private const AHEAD = 1;

    /** An unpaid invoice is reminded for a week, not for ever: it has its own page. */
    private const INVOICE_DAYS = 7;

    private const CARD_DAYS = 30;

    /** Before the last day to cancel. */
    private const RENEWAL_DAYS = 14;

    /** @var Collection<int, User>|null */
    private ?Collection $users = null;

    public function __construct(private readonly PaymentCalendar $calendar) {}

    /**
     * Payments the vendor may block over from tomorrow (or already): the
     * last day it can still be put right.
     *
     * @return int how many payments were warned about
     */
    public function urgent(): int
    {
        $today = CarbonImmutable::today();
        $count = 0;
        ExpectedPayment::query()->with(['commitment' => fn ($q) => $q->with(['entity', 'counterparty', 'moneyAccount', 'card', 'responsibles'])])
            ->where('status', ExpectedPayment::OPEN)->whereNull('urgent_notified_at')
            ->whereDate('due_on', '<=', $today->toDateString())
            ->whereHas('commitment', fn ($q) => $q->where('type', 'expense'))
            ->orderBy('due_on')->orderBy('id')->get()
            ->filter(fn (ExpectedPayment $p) => $today->greaterThanOrEqualTo(self::urgentFrom($p)))
            ->each(function (ExpectedPayment $p) use (&$count) {
                $c = $p->commitment;
                $this->once(function () use ($p, $c) {
                    if (! $this->send($this->responsibles($c)->merge($this->finance($c->entity_id))->unique('id'), fn () => new ServiceMayBeBlocked($p))) {
                        return false;
                    }
                    $p->forceFill(['urgent_notified_at' => now()])->save();

                    return true;
                }, $count);
            });

        return $count;
    }

    /**
     * The last day before they may block it. An automatic charge may still
     * come in during its own day, so it is never urgent before the next one.
     */
    private static function urgentFrom(ExpectedPayment $p): CarbonImmutable
    {
        $automatic = in_array($p->commitment->payment_method, [PaymentMethod::Card, PaymentMethod::DirectDebit], true);

        return $p->due_on->addDays(max($automatic ? 1 : 0, $p->commitment->grace_days - 1));
    }

    /** @return int how many people got one */
    public function digests(): int
    {
        $today = CarbonImmutable::today();
        $count = 0;
        foreach ($this->users() as $user) {
            if (($user->payments_digest_on !== null && $user->payments_digest_on->greaterThanOrEqualTo($today)) || ! PaymentCalendar::canOpen($user)) {
                continue;
            }
            $this->once(function () use ($user, $today) {
                $digest = $this->digest($user, $today);
                if ($digest !== null) {
                    $user->notify((new PaymentsDigest(...$digest))->locale($user->locale));
                }
                $user->forceFill(['payments_digest_on' => $today->toDateString()])->saveQuietly();

                return $digest !== null;
            }, $count);
        }

        return $count;
    }

    /**
     * What the person's email says, or null when there is nothing to say.
     *
     * @return array{late: list<array<string, mixed>>, soon: list<array<string, mixed>>, short: list<array<string, mixed>>}|null
     */
    public function digest(User $user, CarbonImmutable $today): ?array
    {
        $page = $this->calendar->build($user);
        $posts = $user->access()->canAnywhere(Permission::FinancePost);
        // Theirs to deal with: they look after it, or nobody does and they record money there.
        $theirs = fn (array $r) => $r['mine'] || ($r['unattended'] && $r['canResolve']) || ($r['id'] === null && $posts && $user->can(Permission::FinancePost->value, $r['entityId']));

        $late = array_filter($page['attention'], fn (array $r) => $r['id'] === null
            ? $theirs($r) && $r['dueOn'] >= $today->subDays(self::INVOICE_DAYS)->toDateString()
            : $theirs($r) || ($r['canResolve'] && $r['state'] !== PaymentState::Unconfirmed->value));
        $soon = array_filter($page['upcoming'], function (array $r) use ($theirs, $today) {
            // An invoice is paid by hand too; money coming in only matters on its day.
            $byHand = $r['id'] === null || in_array($r['methodKey'], [PaymentMethod::Transfer->value, PaymentMethod::Crypto->value], true);
            $ahead = $r['type'] === 'income' ? 0 : ($byHand ? self::AHEAD_BY_HAND : self::AHEAD);

            return in_array($r['state'], [PaymentState::Due->value, PaymentState::Upcoming->value], true)
                && $r['dueOn'] <= $today->addDays($ahead)->toDateString() && $theirs($r);
        });
        $short = array_filter($page['accounts'], fn (array $a) => $a['short'] !== null && $user->can(Permission::FinancePost->value, $a['entityId']));

        return $late === [] && $soon === [] && $short === [] ? null
            : ['late' => array_values($late), 'soon' => array_values($soon), 'short' => array_values($short)];
    }

    /** Cards that stop working within a month, with what is charged to them. */
    public function cards(): int
    {
        $today = CarbonImmutable::today();
        $count = 0;
        PaymentCard::query()->with(['entity', 'person.user', 'commitments' => fn ($q) => $q->where('is_active', true)->with('responsibles')->orderBy('description')])
            ->whereNull('archived_at')->whereNull('expiry_reminded_at')
            ->whereDate('expires_on', '<=', $today->addDays(self::CARD_DAYS)->toDateString())
            ->whereHas('commitments', fn ($q) => $q->where('is_active', true))
            ->orderBy('id')->get()
            ->each(function (PaymentCard $card) use (&$count) {
                $this->once(function () use ($card) {
                    $finance = $this->finance($card->entity_id);
                    // Whoever holds it orders the new one.
                    $holder = $card->person?->user;
                    $all = $finance->when($holder !== null && $holder->is_active, fn (Collection $c) => $c->push($holder));
                    $sent = $this->send($all->unique('id'), fn () => new CardExpiring($card, array_values($card->commitments->map(fn (Commitment $c) => $c->description)->all())));
                    // The others hear only about what they look after.
                    $card->commitments->flatMap(fn (Commitment $c) => $this->responsibles($c)->map(fn (User $u) => ['user' => $u, 'name' => $c->description]))
                        ->reject(fn (array $x) => $all->contains('id', $x['user']->id))
                        ->groupBy(fn (array $x) => $x['user']->id)
                        ->each(function (Collection $xs) use ($card, &$sent) {
                            $sent = $this->send(collect([$xs->first()['user']]), fn () => new CardExpiring($card, array_values($xs->pluck('name')->all()))) || $sent;
                        });
                    if (! $sent) {
                        return false;
                    }
                    $card->forceFill(['expiry_reminded_at' => now()])->saveQuietly();

                    return true;
                }, $count);
            });

        return $count;
    }

    /** Renewals whose last day to cancel comes within two weeks. */
    public function renewals(): int
    {
        $today = CarbonImmutable::today();
        $count = 0;
        Commitment::query()->with(['entity', 'counterparty', 'moneyAccount', 'responsibles'])
            ->where('is_active', true)->whereNull('renewal_reminded_at')->whereNotNull('renews_on')
            ->whereDate('renews_on', '>=', $today->toDateString())->orderBy('id')->get()
            ->filter(fn (Commitment $c) => $c->cancelBy()?->greaterThanOrEqualTo($today) && $c->cancelBy()->lessThanOrEqualTo($today->addDays(self::RENEWAL_DAYS)))
            ->each(function (Commitment $c) use (&$count) {
                $this->once(function () use ($c) {
                    $to = $this->responsibles($c);
                    // Someone who can set the next date has to hear it, or later renewals pass unnoticed.
                    if (! $to->contains(fn (User $u) => $u->can(Permission::FinancePost->value, $c->entity_id))) {
                        $to = $to->merge($this->finance($c->entity_id));
                    }
                    if (! $this->send($to, fn () => new CommitmentRenews($c))) {
                        return false;
                    }
                    $c->forceFill(['renewal_reminded_at' => now()])->saveQuietly();

                    return true;
                }, $count);
            });

        return $count;
    }

    /** @return Collection<int, User> */
    private function responsibles(Commitment $c): Collection
    {
        return $c->responsibles->filter(fn (User $u) => $u->is_active)->values()->toBase();
    }

    /** @return Collection<int, User> */
    private function finance(int $entityId): Collection
    {
        return $this->users()->filter(fn (User $u) => $u->can(Permission::FinancePost->value, $entityId))->values();
    }

    /** @return Collection<int, User> */
    private function users(): Collection
    {
        return $this->users ??= User::query()->humans()->where('is_active', true)->orderBy('id')->get()->toBase();
    }

    /**
     * @param  Collection<int, User>  $users
     * @param  \Closure(): Notification  $notification
     * @return bool whether anyone got it; if not (mail is down) it must be tried again
     */
    private function send(Collection $users, \Closure $notification): bool
    {
        $sent = false;
        foreach ($users as $user) {
            try {
                $user->notify($notification()->locale($user->locale));
                $sent = true;
            } catch (\Throwable $e) {
                // One bad address must not keep the others from hearing it.
                report($e);
            }
        }

        return $sent;
    }

    /**
     * One failing item is reported and tried again tomorrow; the rest go on.
     *
     * @param  \Closure(): bool  $work  false = nothing was sent
     */
    private function once(\Closure $work, int &$count): void
    {
        try {
            if ($work()) {
                $count++;
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
