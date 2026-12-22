<?php

namespace App\Notifications;

use App\Commitments\PaymentCalendar;
use App\Models\PaymentCard;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A company card stops working soon: what is charged to it has to move. */
class CardExpiring extends Notification
{
    use Queueable;

    /** @param  list<string>  $commitments */
    public function __construct(public PaymentCard $card, public array $commitments) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $day = ['card' => $this->card->name(), 'company' => $this->card->entity->name, 'date' => $this->card->expires_on->toDateString()];
        $message = $this->card->expires_on->isBefore(today())
            ? __('The card :card (:company) expired on :date.', $day)
            : __('The card :card (:company) expires on :date.', $day);
        $mail = (new MailMessage)->subject($message)->line($message)
            ->line(__('Enter the new card with the vendors, or these payments will fail:'));
        foreach ($this->commitments as $name) {
            $mail->line('• '.$name);
        }

        // Whoever only holds the card may have no calendar to open.
        return $notifiable instanceof User && PaymentCalendar::canOpen($notifiable)
            ? $mail->action(__('Open'), route('finance.payments.index')) : $mail;
    }
}
