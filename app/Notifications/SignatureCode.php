<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SignatureCode extends Notification
{
    public function __construct(public string $code, public string $title) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Your signing code: :code', ['code' => $this->code]))
            ->line(__('Use this code to sign ":title". It expires in 10 minutes.', ['title' => $this->title]))
            ->line($this->code)
            ->line(__('If you did not ask to sign anything, ignore this email.'));
    }
}
