<?php

namespace App\Notifications;

use App\Models\Person;
use App\People\PayoutNetworks;
use App\People\PayoutSeal;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notify;

/**
 * To the person, whenever their payout details are submitted, approved or
 * rejected, so a change they didn't make (a taken-over login) gets noticed.
 * Shows only the start and end of each value.
 */
class PayoutDetailsChanged extends Notification
{
    use Queueable;

    /** @param  array<string, string|null>|null  $details */
    public function __construct(public string $what, public ?array $details) {}

    /**
     * To their login's email and their directory email (when different).
     *
     * @param  array<string, string|null>|null  $details
     */
    public static function send(Person $person, string $what, ?array $details): void
    {
        $emails = array_values(array_unique(array_map(mb_strtolower(...), array_filter([$person->user?->email, $person->email], fn ($e) => is_string($e) && $e !== ''))));
        if ($emails === []) {
            return;
        }

        Notify::route('mail', $emails)->notify((new self($what, $details))->locale($person->user->locale ?? config('app.locale')));
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject(match ($this->what) {
            'approved' => __('Your new payout details were approved'),
            'rejected' => __('The change to your payout details was rejected'),
            default => __('Your payout details were changed'),
        });

        $mail->line(match ($this->what) {
            'approved' => __('HR approved your new payout details. Your pay goes here from now on:'),
            'rejected' => __('HR rejected the change to your payout details. Your earlier details stay.'),
            default => __('New payout details were submitted for your account. They wait for HR approval:'),
        });

        if ($this->what !== 'rejected') {
            foreach ($this->summary() as $line) {
                $mail->line($line);
            }
        }

        return $mail->line(__("If you didn't make this change, contact HR right away and change your password."));
    }

    /** @return list<string> */
    private function summary(): array
    {
        $lines = [];
        if (filled($this->details['iban'] ?? null)) {
            $lines[] = __('IBAN: :value', ['value' => PayoutSeal::short((string) $this->details['iban'])]);
        }
        if (filled($this->details['crypto_address'] ?? null)) {
            $network = PayoutNetworks::key($this->details['crypto_network'] ?? null);
            $lines[] = __(':network address: :value', [
                'network' => $network !== null ? (string) config("crypto.chains.{$network}.name", $network) : __('Crypto'),
                'value' => PayoutSeal::short((string) $this->details['crypto_address']),
            ]);
        }

        return $lines;
    }
}
