<?php

namespace App\Notifications;

use App\Commitments\PaymentCalendar;
use App\Enums\Permission;
use App\Ledger\Money;
use App\Models\Commitment;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A commitment renews: the last days to cancel it. */
class CommitmentRenews extends Notification
{
    use Queueable;

    public function __construct(public Commitment $commitment) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $c = $this->commitment;
        $mail = (new MailMessage)
            ->subject(__(':name: cancel by :date or keep it', ['name' => $c->description, 'date' => $c->cancelBy()?->toDateString()]))
            ->line($c->auto_renew
                ? __(':name renews by itself on :date.', ['name' => $c->description, 'date' => $c->renews_on?->toDateString()])
                : __(':name is up for renewal on :date.', ['name' => $c->description, 'date' => $c->renews_on?->toDateString()]))
            ->line(__('It costs :amount :currency each time, paid by :company.', ['amount' => Money::str(Money::of($c->amount)), 'currency' => $c->currency(), 'company' => $c->entity->name]))
            ->line($notifiable instanceof User && $notifiable->can(Permission::FinancePost->value, $c->entity_id)
                ? __('To stop it, cancel by :date. If you keep it, set the next renewal date.', ['date' => $c->cancelBy()?->toDateString()])
                : __('To stop it, cancel by :date, and tell finance what you decided.', ['date' => $c->cancelBy()?->toDateString()]));

        // Editing it needs finance; the others have a calendar once a payment is laid out.
        return match (true) {
            ! $notifiable instanceof User => $mail,
            $notifiable->can(Permission::FinancePost->value, $c->entity_id) => $mail->action(__('Open'), route('finance.commitments.edit', $c)),
            PaymentCalendar::canOpen($notifiable) => $mail->action(__('Open'), route('finance.payments.index')),
            default => $mail,
        };
    }
}
