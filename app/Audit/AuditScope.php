<?php

namespace App\Audit;

use App\Models\AccountingPeriod;
use App\Models\Agreement;
use App\Models\AgreementSigner;
use App\Models\AgreementTemplate;
use App\Models\Attachment;
use App\Models\BankImport;
use App\Models\BankImportRow;
use App\Models\BankRule;
use App\Models\BudgetVersion;
use App\Models\CalendarEvent;
use App\Models\Commitment;
use App\Models\Compensation;
use App\Models\ComplianceRequest;
use App\Models\Counterparty;
use App\Models\Currency;
use App\Models\DocumentType;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityField;
use App\Models\EntityGroup;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use App\Models\EquityEvent;
use App\Models\EquityGrant;
use App\Models\EquityPlan;
use App\Models\ExchangeRate;
use App\Models\GlAccount;
use App\Models\Holiday;
use App\Models\Integration;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PaymentCard;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollRefund;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\PnlLine;
use App\Models\PostingRule;
use App\Models\RecurringTemplate;
use App\Models\Role;
use App\Models\SsoGroupMapping;
use App\Models\TaxRate;
use App\Models\TimeOffRequest;
use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletRule;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Where an activity belongs: its area (who may read it), the entity it
 * happened in, and the people it concerns. One map for every audited
 * subject, so a new model is classified in one place.
 *
 * "Own" people are those the subject is about (their record, contract,
 * pay line…): they may read the details. Other linked people (everyone on
 * an approved payroll) only see that it happened.
 */
final class AuditScope
{
    public const AREAS = ['finance', 'payroll', 'people', 'compliance', 'holding', 'equity', 'budgets', 'admin', 'auth'];

    /** Area by subject class. */
    private const AREA_BY_CLASS = [
        AccountingPeriod::class => 'finance', Attachment::class => 'finance', BankImport::class => 'finance',
        BankImportRow::class => 'finance', Counterparty::class => 'finance', Currency::class => 'finance',
        ExchangeRate::class => 'finance', GlAccount::class => 'finance', JournalEntry::class => 'finance',
        Invoice::class => 'finance', TaxRate::class => 'finance',
        MoneyAccount::class => 'finance', Commitment::class => 'finance', PostingRule::class => 'finance', RecurringTemplate::class => 'finance', PaymentCard::class => 'finance', Wallet::class => 'finance',
        WalletRule::class => 'finance', BankRule::class => 'finance', WalletTransaction::class => 'finance',
        PayrollRun::class => 'payroll', PayrollLine::class => 'payroll', PayrollPayment::class => 'payroll', PayrollRefund::class => 'payroll',
        Person::class => 'people', PersonDocument::class => 'people', Engagement::class => 'people', Compensation::class => 'people',
        Agreement::class => 'people', AgreementSigner::class => 'people', AgreementTemplate::class => 'people',
        TimeOffRequest::class => 'people', Holiday::class => 'people', CalendarEvent::class => 'people',
        ComplianceRequest::class => 'compliance',
        Entity::class => 'holding', EntityField::class => 'holding', EntityGroup::class => 'holding', EntityOfficer::class => 'holding', EntityOwnership::class => 'holding',
        EquityPlan::class => 'equity', EquityGrant::class => 'equity', EquityEvent::class => 'equity',
        BudgetVersion::class => 'budgets', PnlLine::class => 'budgets',
        DocumentType::class => 'admin', Role::class => 'admin', SsoGroupMapping::class => 'admin', Integration::class => 'admin', User::class => 'admin',
    ];

    /** Older rows were written under these log names. */
    private const AREA_BY_LOG = ['rbac' => 'admin', 'compliance' => 'compliance', 'equity' => 'equity', 'people' => 'people', 'payroll' => 'payroll', 'finance' => 'finance', 'auth' => 'auth', 'admin' => 'admin'];

    /** Events that are about signing in and account security. */
    private const AUTH_EVENTS = ['login', 'logout', 'login_failed', 'api_token_created', 'api_token_revoked', 'password_changed', 'password_reset',
        'two_factor_enabled', 'two_factor_disabled', 'recovery_codes_regenerated', 'passkey_added', 'passkey_removed', 'password_link_sent', 'password_link_shown'];

    /**
     * @return array{area: string, entityId: int|null, own: list<int>, related: list<int>}
     */
    public static function resolve(?Model $subject, ?string $logName, ?string $event): array
    {
        // A log named after an area wins (a month closed on an entity is
        // finance); generic logs (admin, default) fall back to the subject.
        $area = match (true) {
            in_array($event, self::AUTH_EVENTS, true) => 'auth',
            in_array($logName, self::AREAS, true) && $logName !== 'admin' => $logName,
            default => ($subject !== null ? (self::AREA_BY_CLASS[$subject::class] ?? null) : null) ?? self::AREA_BY_LOG[$logName ?? ''] ?? 'admin',
        };

        [$entityId, $own, $related] = $subject !== null ? self::links($subject, $event) : [null, [], []];

        return [
            'area' => $area,
            'entityId' => $entityId,
            'own' => array_values(array_unique(array_filter($own))),
            'related' => array_values(array_diff(array_unique(array_filter($related)), $own)),
        ];
    }

    /**
     * @return array{0: int|null, 1: list<int|null>, 2: list<int|null>}
     */
    private static function links(Model $s, ?string $event): array
    {
        $a = fn (string $key): ?int => ($v = $s->getAttribute($key)) === null ? null : (int) $v;

        return match ($s::class) {
            Entity::class => [(int) $s->getKey(), [], []],
            AccountingPeriod::class, EquityPlan::class, GlAccount::class, Commitment::class, PostingRule::class, RecurringTemplate::class,
            Wallet::class, WalletRule::class, BankRule::class, JournalEntry::class, Invoice::class, TaxRate::class => [$a('entity_id'), [], []],
            MoneyAccount::class, PaymentCard::class => [$a('entity_id'), [], [$a('person_id')]],
            Engagement::class, EntityOfficer::class, Agreement::class, TimeOffRequest::class, ComplianceRequest::class => [$a('entity_id'), [$a('person_id')], []],
            Holiday::class, CalendarEvent::class => [$a('entity_id'), [], []],
            EntityOwnership::class => [$a('entity_id'), [$a('owner_person_id')], []],
            Person::class => [null, [(int) $s->getKey()], []],
            PersonDocument::class => [null, [$a('person_id')], []],
            User::class => [null, [self::personOfUser((int) $s->getKey())], []],
            Compensation::class => [self::col('engagements', $a('engagement_id'), 'entity_id'), [self::col('engagements', $a('engagement_id'), 'person_id')], []],
            AgreementSigner::class => [self::col('agreements', $a('agreement_id'), 'entity_id'), [$a('person_id')], []],
            EquityGrant::class => [self::col('equity_plans', $a('equity_plan_id'), 'entity_id'), [$a('person_id')], []],
            EquityEvent::class => self::equityEvent($a('equity_grant_id')),
            PayrollLine::class => [self::col('payroll_runs', $a('payroll_run_id'), 'entity_id'), [$a('person_id')], []],
            // Everyone on the run hears that it was approved or paid, without the figures.
            PayrollRun::class => [$a('entity_id'), [], $event === 'deleted' ? [] : self::runPeople((int) $s->getKey())],
            PayrollPayment::class => self::payment((int) $s->getKey(), $a('payroll_run_id'), $a('overpaid_person_id')),
            PayrollRefund::class => self::payment($a('payroll_payment_id'), null, null),
            Attachment::class => [$s->getAttribute('attachable_type') === (new JournalEntry)->getMorphClass()
                ? self::col('journal_entries', $a('attachable_id'), 'entity_id') : null, [], []],
            BankImport::class, BankImportRow::class => [self::col('money_accounts', $a('money_account_id'), 'entity_id'), [], []],
            WalletTransaction::class => [self::col('wallets', $a('wallet_id'), 'entity_id'), [], []],
            default => [null, [], []],
        };
    }

    private static function col(string $table, ?int $id, string $column): ?int
    {
        if ($id === null) {
            return null;
        }
        $v = DB::table($table)->where('id', $id)->value($column);

        return $v === null ? null : (int) $v;
    }

    private static function personOfUser(int $userId): ?int
    {
        $id = DB::table('persons')->where('user_id', $userId)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @return list<int> */
    private static function runPeople(int $runId): array
    {
        return array_values(DB::table('payroll_lines')->where('payroll_run_id', $runId)->distinct()->pluck('person_id')->map(fn ($v) => (int) $v)->all());
    }

    /** @return array{0: int|null, 1: list<int|null>, 2: list<int|null>} */
    private static function equityEvent(?int $grantId): array
    {
        $grant = $grantId ? DB::table('equity_grants')->where('id', $grantId)->first(['equity_plan_id', 'person_id']) : null;

        return [$grant ? self::col('equity_plans', (int) $grant->equity_plan_id, 'entity_id') : null, [$grant ? (int) $grant->person_id : null], []];
    }

    /** @return array{0: int|null, 1: list<int|null>, 2: list<int|null>} */
    private static function payment(?int $paymentId, ?int $runId, ?int $overpaid): array
    {
        if ($paymentId === null) {
            return [null, [], []];
        }
        $runId ??= ($v = DB::table('payroll_payments')->where('id', $paymentId)->value('payroll_run_id')) === null ? null : (int) $v;
        $overpaid ??= ($v = DB::table('payroll_payments')->where('id', $paymentId)->value('overpaid_person_id')) === null ? null : (int) $v;
        $people = DB::table('payroll_payment_items')->join('payroll_lines', 'payroll_lines.id', '=', 'payroll_payment_items.payroll_line_id')
            ->where('payroll_payment_items.payroll_payment_id', $paymentId)->distinct()->pluck('payroll_lines.person_id')->map(fn ($v) => (int) $v)->all();

        return [self::col('payroll_runs', $runId, 'entity_id'), array_values([...$people, $overpaid]), []];
    }
}
