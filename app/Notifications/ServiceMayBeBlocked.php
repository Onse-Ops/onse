<?php

namespace App\Notifications;

use App\Commitments\PaymentCalendar;
use App\Ledger\Money;
use App\Models\ExpectedPayment;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A payment nobody confirmed, on the last day before the vendor may block the service. */
class ServiceMayBeBlocked extends Notification
{
    use Queueable;

    public function __construct(public ExpectedPayment $payment) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $p = $this->payment;
        $c = $p->commitment;
        $blocked = $p->due_on->addDays($c->grace_days);
        // What its open bill still asks, for those who may see the bill.
        [$amount, $currency] = $notifiable instanceof User ? PaymentCalendar::owed($notifiable, $p) : [Money::of($p->amount), $p->currency_code];

        return (new MailMessage)->error()
            ->greeting(__('Payment not confirmed'))
            ->subject(__('Urgent: :name may be blocked', ['name' => $c->description]))
            ->line($blocked->isPast()
                ? __('Nobody confirmed this payment, and the days they wait are over. They may block the service now.')
                : __('Nobody confirmed this payment. They may block the service from :date.', ['date' => $blocked->toDateString()]))
            ->line(__(':name, :amount :currency, due :date.', [
                'name' => $c->counterparty !== null ? "{$c->description} ({$c->counterparty->name})" : $c->description,
                'amount' => Money::str($amount), 'currency' => $currency, 'date' => $p->due_on->toDateString(),
            ]))
            ->line(__('Paid by :company with :with.', ['company' => $c->entity->name, 'with' => $c->card?->name() ?? $c->moneyAccount->name]))
            ->line(__('Check with the vendor whether it went through. If it did, confirm it; if not, pay it today.'))
            ->action(__('Open the payment'), route('finance.payments.index', ['payment' => $p->id]));
    }
}
