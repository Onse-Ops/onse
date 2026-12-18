<?php

namespace App\Notifications;

use App\Models\PersonDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A person's document expires soon: to the person (their own login) and to
 * compliance managers of the companies that rely on it.
 */
class PersonDocumentExpiring extends Notification
{
    use Queueable;

    public function __construct(public PersonDocument $document, public bool $toPerson, public ?int $entityId = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $date = $this->document->expires_on?->isoFormat('LL');
        $type = $this->document->type->label();

        if ($this->toPerson) {
            $message = __('Your :document expires on :date.', ['document' => mb_strtolower($type), 'date' => $date]);

            return (new MailMessage)->subject($message)->line($message)
                ->line(__('Upload the renewed document when you have it.'))
                ->action(__('Upload documents'), route('portal.profile', ['step' => 'documents']));
        }

        $message = __(':document of :name expires on :date.', [
            'document' => $type,
            'name' => $this->document->person->displayName(),
            'date' => $date,
        ]);
        $mail = (new MailMessage)->subject($message)->line($message)
            ->line(__('Ask for the renewed document from the Compliance tab.'));

        return $this->entityId !== null
            ? $mail->action(__('Open'), route('holding.entities.show', ['entity' => $this->entityId, 'tab' => 'compliance']))
            : $mail;
    }
}
