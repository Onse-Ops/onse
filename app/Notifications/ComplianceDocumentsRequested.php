<?php

namespace App\Notifications;

use App\Enums\ComplianceRequirement;
use App\Models\ComplianceRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A company asks the person for missing compliance documents. Sent only to
 * the person's own login; it names what is missing, never anything on file.
 */
class ComplianceDocumentsRequested extends Notification
{
    use Queueable;

    public function __construct(public ComplianceRequest $request) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $company = $this->request->entity->name;
        $mail = (new MailMessage)
            ->subject(__(':company asks for your documents', ['company' => $company]))
            ->line(__(':company needs these documents from you as an officer or owner:', ['company' => $company]));
        foreach ($this->request->requirements as $key) {
            $requirement = ComplianceRequirement::tryFrom($key);
            if ($requirement !== null) {
                $mail->line('• '.$requirement->label());
            }
        }

        return $mail
            ->line(__('Upload them in your profile. Files are stored encrypted.'))
            ->action(__('Upload documents'), route('portal.profile', ['step' => 'documents']));
    }
}
