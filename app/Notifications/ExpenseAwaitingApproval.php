<?php

namespace App\Notifications;

use App\Models\JournalEntry;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ExpenseAwaitingApproval extends Notification
{
    use Queueable;

    public function __construct(public JournalEntry $entry, public string $requester) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Awaiting approval: :description', ['description' => $this->entry->description]))
            ->line(__(':name recorded an entry above the approval limit.', ['name' => $this->requester]))
            ->action(__('Review and post'), route('finance.transactions.show', $this->entry));
    }
}
