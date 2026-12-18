<?php

namespace App\Notifications;

use App\Models\CounterpartyDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A contract or paper with a counterparty expires soon — to those who handle them for our company. */
class CounterpartyDocumentExpiring extends Notification
{
    use Queueable;

    public function __construct(public CounterpartyDocument $document) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = __(':document with :counterparty (:company) expires on :date.', [
            'document' => $this->document->displayName(),
            'counterparty' => $this->document->counterparty->name,
            'company' => $this->document->entity->name,
            'date' => $this->document->expires_on?->toDateString(),
        ]);

        return (new MailMessage)->subject($message)->line($message)
            ->line(__('Renew or end it, and upload the new version when you have it.'))
            ->action(__('Open'), route('finance.counterparties.show', $this->document->counterparty_id));
    }
}
