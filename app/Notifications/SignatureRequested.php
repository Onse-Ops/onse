<?php

namespace App\Notifications;

use App\Models\Agreement;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class SignatureRequested extends Notification
{
    use Queueable;

    public function __construct(public Agreement $agreement, public string $url, public bool $reminder = false) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $entity = $this->agreement->entity->legal_name ?? $this->agreement->entity->name;

        return (new MailMessage)
            ->subject(($this->reminder ? __('Reminder: ') : '').__('Please sign: :title', ['title' => $this->agreement->title]))
            ->line(__(':entity has sent you ":title" to sign.', ['entity' => $entity, 'title' => $this->agreement->title]))
            ->action(__('Review and sign'), $this->url)
            ->line(__('This link is personal. You will get a one-time code by email to confirm your signature.'));
    }
}
