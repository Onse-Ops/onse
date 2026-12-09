<?php

namespace App\Notifications;

use App\Models\EntityDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A company document expires soon — to the company's managers. */
class EntityDocumentExpiring extends Notification
{
    use Queueable;

    public function __construct(public EntityDocument $document) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = __(':document of :company expires on :date.', [
            'document' => $this->document->displayName(),
            'company' => $this->document->entity->name,
            'date' => $this->document->expires_on?->toDateString(),
        ]);

        return (new MailMessage)->subject($message)->line($message)
            ->line(__('Upload the renewed document when you have it.'))
            ->action(__('Open'), route('holding.entities.show', $this->document->entity_id));
    }
}
