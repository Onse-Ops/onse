<?php

namespace App\Notifications;

use App\Models\Agreement;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Completed / declined / expiring — to the agreement's owner and parties. */
class AgreementUpdated extends Notification
{
    use Queueable;

    public function __construct(public Agreement $agreement, public string $what, public ?string $url = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = match ($this->what) {
            'completed' => __('":title" has been signed by everyone.', ['title' => $this->agreement->title]),
            'declined' => __('":title" was declined.', ['title' => $this->agreement->title]),
            'expiring' => __('":title" expires on :date.', ['title' => $this->agreement->title, 'date' => $this->agreement->expiry_date?->toDateString()]),
            default => $this->agreement->title,
        };

        $mail = (new MailMessage)->subject($message)->line($message);

        return $this->url ? $mail->action(__('Open'), $this->url) : $mail;
    }
}
