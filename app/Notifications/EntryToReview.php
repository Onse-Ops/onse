<?php

namespace App\Notifications;

use App\Models\JournalEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Someone without finance access recorded something by a posting rule. */
class EntryToReview extends Notification
{
    use Queueable;

    public function __construct(public JournalEntry $entry, public string $sender, public string $rule) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('To review: :description', ['description' => $this->entry->description]))
            ->line(__(':name sent this in with “:rule”. It is a draft until finance posts it.', ['name' => $this->sender, 'rule' => $this->rule]))
            ->action(__('Review and post'), route('finance.transactions.show', $this->entry));
    }
}
