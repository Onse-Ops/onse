<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class BudgetOverrun extends Notification
{
    use Queueable;

    /**
     * @param  list<array{line: string, actual: string, budget: string, percent: string}>  $lines
     */
    public function __construct(public string $entity, public string $month, public string $currency, public array $lines, public string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject(__(':entity is over budget in :month', ['entity' => $this->entity, 'month' => $this->month]))
            ->line(__('These costs are above budget:'));

        foreach ($this->lines as $l) {
            $mail->line(__(':line: :actual :currency vs :budget budgeted (+:percent%)', [...$l, 'currency' => $this->currency]));
        }

        return $mail->action(__('Open the P&L'), $this->url);
    }
}
