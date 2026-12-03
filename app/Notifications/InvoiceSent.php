<?php

namespace App\Notifications;

use App\Invoicing\InvoiceDocument;
use App\Models\Invoice;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The invoice PDF to the customer, in English like the document. */
class InvoiceSent extends Notification
{
    use Queueable;

    public function __construct(public Invoice $invoice, public ?string $message = null) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invoice = $this->invoice;
        $seller = $invoice->parties['seller']['name'] ?? $invoice->entity->name;
        $what = $invoice->isCreditNote() ? 'Credit note' : 'Invoice';

        $mail = (new MailMessage)
            ->subject("{$what} {$invoice->number} from {$seller}")
            ->greeting('Hello,')
            ->line("Please find attached {$what} {$invoice->number} for {$invoice->currency_code} ".InvoiceDocument::data($invoice)['total'].'.');
        if (! $invoice->isCreditNote() && $invoice->due_date !== null) {
            $mail->line('It is due on '.$invoice->due_date->toDateString().'.');
        }
        if (filled($this->message)) {
            $mail->line((string) $this->message);
        }

        return $mail->salutation("Kind regards,\n{$seller}")
            ->attachData(InvoiceDocument::pdf($invoice), InvoiceDocument::fileName($invoice), ['mime' => 'application/pdf']);
    }
}
