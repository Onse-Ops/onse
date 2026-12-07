<?php

namespace App\Notifications;

use App\Models\TimeOffRequest;
use App\People\TimeOff\TimeOffAccess;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as Notify;

/**
 * Time off: a request to its approvers; the decision (or a cancellation by
 * someone else) to the person. Sick leave is named only to those who may
 * see it.
 */
class TimeOffChanged extends Notification
{
    use Queueable;

    public function __construct(public TimeOffRequest $request, public string $what, public string $by, public bool $details) {}

    /** After commit: requested → approvers; approved/rejected/cancelled → the person. */
    public static function send(TimeOffRequest $request, string $what, string $by): void
    {
        DB::afterCommit(function () use ($request, $what, $by) {
            $request->loadMissing('person.user');
            if ($what === 'requested') {
                foreach (TimeOffAccess::approvers($request) as $approver) {
                    $approver->notify(new self($request, $what, $by, TimeOffAccess::seesDetails($approver, $request)));
                }

                return;
            }
            $person = $request->person;
            $emails = array_values(array_unique(array_map(mb_strtolower(...), array_filter([$person->user?->email, $person->email], fn ($e) => is_string($e) && $e !== ''))));
            if ($emails !== []) {
                Notify::route('mail', $emails)->notify((new self($request, $what, $by, true))->locale($person->user->locale ?? config('app.locale')));
            }
        });
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->request;
        $name = $r->person->displayName();
        $when = $r->start_date->isSameDay($r->end_date)
            ? $r->start_date->isoFormat('LL')
            : $r->start_date->isoFormat('LL').' – '.$r->end_date->isoFormat('LL');
        $kind = $this->details ? $r->type->label() : __('Time off');

        $mail = (new MailMessage)->subject(match ($this->what) {
            'requested' => __('Time off request: :name', ['name' => $name]),
            'approved' => __('Your time off was approved'),
            'rejected' => __('Your time off was not approved'),
            default => __('Your time off was cancelled'),
        });
        $mail->line(match ($this->what) {
            'requested' => __(':name asks for time off.', ['name' => $name]),
            'approved' => __(':by approved your time off.', ['by' => $this->by]),
            'rejected' => __(':by did not approve your time off.', ['by' => $this->by]),
            default => __(':by cancelled your time off.', ['by' => $this->by]),
        });
        $mail->line(__(':kind: :when (:days working days)', ['kind' => $kind, 'when' => $when, 'days' => rtrim(rtrim((string) $r->days, '0'), '.')]));
        if ($this->what !== 'requested' && filled($r->decision_note)) {
            $mail->line(__('Note: :note', ['note' => (string) $r->decision_note]));
        }

        return $this->what === 'requested'
            ? $mail->action(__('Review the request'), route('people.calendar'))
            : $mail->action(__('Open the calendar'), route('people.calendar'));
    }
}
