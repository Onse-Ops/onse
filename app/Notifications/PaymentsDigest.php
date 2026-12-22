<?php

namespace App\Notifications;

use App\Commitments\PaymentState;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Once a day, only when there is something: what waits for an answer, what is due, which accounts run short. */
class PaymentsDigest extends Notification
{
    use Queueable;

    private const MAX = 15;

    /**
     * @param  list<array<string, mixed>>  $late  rows of PaymentCalendar
     * @param  list<array<string, mixed>>  $soon
     * @param  list<array<string, mixed>>  $short
     */
    public function __construct(public array $late, public array $soon, public array $short) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->late !== []
            ? __('Payments: :late waiting for an answer, :soon due', ['late' => count($this->late), 'soon' => count($this->soon)])
            : ($this->soon !== [] ? __('Payments: :soon due', ['soon' => count($this->soon)]) : __('Payments: not enough on an account')));

        $this->section($mail, __('Waiting for an answer:'), $this->late, fn (array $r) => PaymentState::from($r['state'])->label());
        $this->section($mail, __('Due:'), $this->soon, fn (array $r) => $r['cardExpired'] ? __('the card has expired by then') : '');
        if ($this->short !== []) {
            $mail->line('**'.__('Not enough for the next 7 days:').'**');
            foreach ($this->short as $a) {
                $day = ['account' => $a['name'], 'company' => $a['entity'], 'short' => $a['short'], 'currency' => $a['currency'], 'date' => $a['dataUntil']];
                $mail->line('• '.($a['dataUntil'] !== null
                    ? __(':account (:company): :short :currency short, by data up to :date.', $day)
                    : __(':account (:company): :short :currency short; nothing imported yet.', $day)));
            }
        }

        // Old bank data is why some can't be confirmed.
        $stale = array_values(array_unique(array_map(fn (array $r) => $r['accountName'], array_filter($this->late,
            fn (array $r) => $r['id'] !== null && $r['canRecord'] && ($r['dataUntil'] === null || $r['dataUntil'] <= $r['dueOn'])))));
        if ($stale !== []) {
            $mail->line(__('Import a newer statement to confirm payments from: :accounts.', ['accounts' => implode(', ', $stale)]));
        }

        return $mail->action(__('Open the payments calendar'), route('finance.payments.index'));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  \Closure(array<string, mixed>): string  $note
     */
    private function section(MailMessage $mail, string $title, array $rows, \Closure $note): void
    {
        if ($rows === []) {
            return;
        }
        $mail->line('**'.$title.'**');
        foreach (array_slice($rows, 0, self::MAX) as $r) {
            $mail->line('• '.implode(' · ', array_filter([
                $r['dueOn'], $r['name'], ($r['type'] === 'income' ? '+' : '−')."{$r['amount']} {$r['currency']}", $r['entity'], $note($r),
            ])));
        }
        if (count($rows) > self::MAX) {
            $mail->line(__('…and :count more.', ['count' => count($rows) - self::MAX]));
        }
    }
}
