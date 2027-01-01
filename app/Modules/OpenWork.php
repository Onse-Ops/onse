<?php

namespace App\Modules;

use App\Enums\AgreementStatus;
use App\Enums\InvoiceStatus;
use App\Enums\JournalStatus;
use App\Enums\JournalType;
use App\Enums\PayrollStatus;
use App\Enums\TimeOffStatus;
use App\Models\Agreement;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\TimeOffRequest;
use Illuminate\Database\Eloquent\Builder;

/**
 * Work someone must finish before its module can be turned off, because
 * nobody could reach it afterwards (product/modules.md §4). For owners: it
 * names records of every company.
 */
final class OpenWork
{
    private const SHOWN = 5;

    /** @return array{total: int, items: list<array{label: string, url: string}>} the first few, and how many there are */
    public static function of(Module $module): array
    {
        return match ($module) {
            // A manual draft could be neither posted nor deleted, one made by a rule not edited.
            Module::Accounting => self::list(
                JournalEntry::query()->with('entity:id,code')->where('status', JournalStatus::Draft)->whereIn('type', [JournalType::Manual, JournalType::Rule])->orderBy('date'),
                fn (JournalEntry $e) => ["{$e->description}, {$e->date->toDateString()}, {$e->entity->code}", route('finance.transactions.show', $e)],
            ),
            // Approved turns into paid with the last payment.
            Module::Payroll => self::list(
                PayrollRun::query()->with('entity:id,code')->whereIn('status', [PayrollStatus::Submitted, PayrollStatus::Approved])->orderBy('period'),
                fn (PayrollRun $r) => [__('Payroll')." {$r->label()}, {$r->entity->code}", route('payroll.show', $r)],
            ),
            // A credit note stays issued: nobody pays it.
            Module::Invoicing => self::list(
                Invoice::query()->with(['counterparty', 'partnerEntity', 'entity:id,code'])->where('type', 'invoice')->where('status', InvoiceStatus::Issued)->orderBy('issue_date'),
                fn (Invoice $i) => ["{$i->number}, {$i->partnerName()}, {$i->entity->code}", route('finance.invoices.show', $i)],
            ),
            Module::Agreements => self::list(
                Agreement::query()->with(['person', 'counterparty'])->whereIn('status', [AgreementStatus::Sent, AgreementStatus::PartiallySigned]),
                fn (Agreement $a) => ["{$a->title}, {$a->partyName()}", route('people.agreements.show', $a)],
            ),
            Module::Employment => self::both(self::list(
                TimeOffRequest::query()->with('person')->where('status', TimeOffStatus::Requested)->orderBy('start_date'),
                fn (TimeOffRequest $r) => ["{$r->person->displayName()}, {$r->start_date->toDateString()}", route('people.calendar', ['month' => $r->start_date->format('Y-m')])],
            ), self::list(
                Person::query()->whereNotNull('payout_pending')->orderBy('payout_pending_at'),
                fn (Person $p) => [__('Payout details').": {$p->displayName()}", route('persons.show', $p)],
            )),
            default => ['total' => 0, 'items' => []],
        };
    }

    /**
     * @param  array{total: int, items: list<array{label: string, url: string}>}  $a
     * @param  array{total: int, items: list<array{label: string, url: string}>}  $b
     * @return array{total: int, items: list<array{label: string, url: string}>}
     */
    private static function both(array $a, array $b): array
    {
        return ['total' => $a['total'] + $b['total'], 'items' => array_slice([...$a['items'], ...$b['items']], 0, self::SHOWN)];
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<T>  $query
     * @param  callable(T): array{string, string}  $line  label and address
     * @return array{total: int, items: list<array{label: string, url: string}>}
     */
    private static function list(Builder $query, callable $line): array
    {
        $items = [];
        foreach ((clone $query)->orderBy('id')->limit(self::SHOWN)->get() as $record) {
            [$label, $url] = $line($record);
            $items[] = ['label' => $label, 'url' => $url];
        }

        return ['total' => $query->count(), 'items' => $items];
    }
}
