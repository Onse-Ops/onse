<?php

namespace App\Http\Middleware;

use App\Commitments\PaymentCalendar;
use App\Enums\JournalStatus;
use App\Enums\Permission;
use App\Models\BankImportRow;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Modules\Module;
use App\Modules\Modules;
use App\People\TimeOff\PeopleCalendar;
use App\Support\CurrentEntity;
use App\Support\Translations;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $locale = app()->getLocale();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            // Sidebar badge: statement lines and wallet transfers waiting to be booked.
            'inboxCount' => fn () => $user instanceof User ? array_sum($this->inboxCounts($user)) : 0,
            // Per Inbox tab, so each tab shows what waits there.
            'inboxCounts' => fn () => $user instanceof User ? $this->inboxCounts($user) : [],
            // Sidebar badge on the people calendar: time off waiting for this user's decision.
            'timeOffCount' => fn () => $user instanceof User && Modules::on(Module::Employment) ? count(app(PeopleCalendar::class)->toDecide($user)) : 0,
            'auth' => [
                'user' => $user,
                'ssoLinked' => $user instanceof User && $user->isSsoLinked(),
                // permission => held globally or in at least one entity.
                // Drives navigation only; every endpoint authorises itself.
                'can' => $user instanceof User ? [
                    ...$user->access()->toNavigationFlags(),
                    'owner' => $user->access()->isOwner,
                    // Screens that need the permission for all entities.
                    'entities.manage:global' => $user->access()->can(Permission::EntitiesManage),
                    'people.view:global' => $user->access()->can(Permission::PeopleView),
                    'agreements.manage:global' => $user->access()->can(Permission::AgreementsManage),
                    'compliance.manage:global' => $user->access()->can(Permission::ComplianceManage),
                    // The people calendar: anyone with a person record, or who reads people.
                    'calendar' => Modules::on(Module::Employment) && PeopleCalendar::canOpen($user),
                    // The payments calendar: finance, or whoever looks after a commitment.
                    'payments' => Modules::on(Module::Commitments) && PaymentCalendar::canOpen($user),
                ] : [],
            ],
            // Which modules are on: navigation and shared pages leave out the rest.
            // Not told to guests (login, signing links).
            'modules' => fn () => $user instanceof User ? Modules::flags() : [],
            // Header entity switcher: "All entities" (null) or one entity.
            'entitySwitcher' => fn () => $user instanceof User && $user->access()->canAnywhere(Permission::EntitiesView) ? [
                'current' => CurrentEntity::id($request),
                'entities' => Entity::query()->accessibleBy($user, Permission::EntitiesView)->selectable(CurrentEntity::id($request))->orderBy('code')
                    ->get(['id', 'code', 'name'])->map(fn (Entity $e) => ['id' => $e->id, 'code' => $e->code, 'name' => $e->name]),
            ] : null,
            'locale' => $locale,
            'locales' => config('onse.locales'),
            'translations' => Inertia::once(fn () => Translations::forLocale($locale))->as('translations-'.$locale),
            // Public demo instance: shows the "resets nightly" banner.
            'demo' => (bool) config('onse.demo'),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /** @var array<int, array{bank: int, wallets: int, payments: int, drafts: int}> per user id, once per request */
    private array $inboxCounts = [];

    /** @return array{bank: int, wallets: int, payments: int, drafts: int} */
    private function inboxCounts(User $user): array
    {
        if (isset($this->inboxCounts[$user->id])) {
            return $this->inboxCounts[$user->id];
        }
        $access = $user->access();
        $counts = ['bank' => 0, 'wallets' => 0, 'payments' => Modules::on(Module::Commitments) ? PaymentCalendar::waitingCount($user) : 0, 'drafts' => 0];
        if ($access->canAnywhere(Permission::FinanceView)) {
            $counts['bank'] = BankImportRow::query()->where('status', 'pending')
                ->whereHas('moneyAccount', fn ($q) => $q->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinanceView)->select('id')))
                ->count();
        }
        // Drafts waiting to be posted (payroll drafts follow their run).
        if ($access->canAnywhere(Permission::FinancePost)) {
            $counts['drafts'] = JournalEntry::query()->where('status', JournalStatus::Draft)
                ->where(fn ($q) => $q->whereNull('meta->source')->orWhere('meta->source', '!=', 'payroll'))
                ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinancePost)->select('id'))
                ->count();
        }
        if ($access->canAnywhere(Permission::WalletsView)) {
            $counts['wallets'] = WalletTransaction::query()->where('status', WalletTransaction::PENDING)
                ->whereHas('wallet', fn ($q) => $q->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::WalletsView)->select('id')))
                ->count();
        }

        return $this->inboxCounts[$user->id] = $counts;
    }
}
