import { Link } from '@inertiajs/react';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { Fragment, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';
import { formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';

type Json = Record<string, unknown>;

export type ActivityRow = {
    id: number;
    at: string | null;
    area: string | null;
    event: string;
    via: string | null;
    request: string | null;
    causer: { id: number; name: string } | null;
    actorLabel: string | null;
    subject: {
        type: string;
        id: number | null;
        label: string | null;
        url: string | null;
        deleted: boolean;
    } | null;
    entity: number | null;
    detail: boolean;
    changes: { attributes?: Json; old?: Json } | null;
    properties: Json | null;
};

export function useActivityLabels() {
    const { t } = useTrans();

    const areas: Record<string, string> = {
        finance: t('Finance'),
        payroll: t('Payroll'),
        people: t('People'),
        holding: t('Company structure'),
        compliance: t('Compliance'),
        equity: t('Equity'),
        budgets: t('Budgets'),
        admin: t('Administration'),
        auth: t('Sign-in and security'),
    };

    const events: Record<string, string> = {
        created: t('Created'),
        updated: t('Updated'),
        deleted: t('Deleted'),
        archived: t('Archived'),
        restored: t('Restored'),
        login: t('Signed in'),
        logout: t('Signed out'),
        login_failed: t('Sign-in failed'),
        login_linked: t('Login linked'),
        api_token_created: t('API token created'),
        api_token_revoked: t('API token revoked'),
        password_changed: t('Password changed'),
        password_reset: t('Password reset'),
        password_link_sent: t('Password link sent'),
        password_link_shown: t('Password link shown to an owner'),
        two_factor_enabled: t('Two-factor turned on'),
        two_factor_disabled: t('Two-factor turned off'),
        recovery_codes_regenerated: t('Recovery codes renewed'),
        passkey_added: t('Passkey added'),
        passkey_removed: t('Passkey removed'),
        roles_changed: t('Roles changed'),
        responsibles_changed: t('Responsible people changed'),
        rule_shared: t('Rule shared'),
        payment_confirmed: t('Payment confirmed'),
        payment_skipped: t('Payment skipped'),
        payment_reopened: t('Payment reopened'),
        permissions_changed: t('Permissions changed'),
        owner_retained: t('Owner kept'),
        module_turned_on: t('Module turned on'),
        module_turned_off: t('Module turned off'),
        integration_created: t('Integration created'),
        integration_updated: t('Integration updated'),
        integration_token_rotated: t('Integration token renewed'),
        integration_revoked: t('Integration revoked'),
        settings_updated: t('Settings changed'),
        logo_updated: t('Logo updated'),
        logo_removed: t('Logo removed'),
        approval_limit_changed: t('Approval limit changed'),
        sensitive_updated: t('Personal identifiers changed'),
        draft_created: t('Draft created'),
        draft_updated: t('Draft updated'),
        draft_deleted: t('Draft deleted'),
        journal_posted: t('Entry posted'),
        journal_reversed: t('Entry reversed'),
        attachment_added: t('File attached'),
        attachment_removed: t('File removed'),
        period_locked: t('Month closed'),
        period_unlocked: t('Month reopened'),
        chart_installed: t('Chart of accounts installed'),
        bank_imported: t('Bank statement imported'),
        wallet_synced: t('Wallet synced'),
        wallet_moved: t('Wallet moved'),
        wallet_start_moved: t('Wallet start date moved'),
        wallet_tx_reopened: t('Transfer reopened'),
        rates_fetched: t('Rates fetched'),
        rates_backfill_started: t('Past rates requested'),
        budget_saved: t('Budget saved'),
        budget_filled: t('Budget filled in'),
        exported: t('Exported'),
        line_corrected: t('Line corrected'),
        recalculated: t('Recalculated'),
        paid: t('Payment recorded'),
        paid_to_other_address: t(
            'Paid to an address other than the approved one',
        ),
        payment_reversed: t('Payment reversed'),
        refunded: t('Refund recorded'),
        refund_reversed: t('Refund reversed'),
        profile_self_updated: t('Profile updated'),
        profile_completed: t('Profile completed'),
        payout_requested: t('Payout change requested'),
        payout_approved: t('Payout change approved'),
        payout_rejected: t('Payout change rejected'),
        payout_self_approved: t('Own payout change approved'),
        people_policy_updated: t('People policy changed'),
        document_uploaded: t('Document uploaded'),
        document_viewed: t('Document opened'),
        document_verified: t('Document verified'),
        document_unverified: t('Verification removed'),
        document_deleted: t('Document removed'),
        documents_requested: t('Documents requested'),
        compliance_exported: t('Compliance pack downloaded'),
        agreement_created: t('Agreement created'),
        agreement_sent: t('Sent for signature'),
        agreement_viewed: t('Opened for signing'),
        agreement_signed: t('Signed'),
        agreement_declined: t('Declined'),
        agreement_completed: t('Fully signed'),
        agreement_reminded: t('Reminder sent'),
        agreement_voided: t('Voided'),
        agreement_tamper_detected: t('Document mismatch detected'),
        exercised: t('Options exercised'),
        cancelled: t('Cancelled'),
    };

    const subjects: Record<string, string> = {
        Person: t('Person'),
        PersonDocument: t('Document'),
        Engagement: t('Engagement'),
        Compensation: t('Pay record'),
        Agreement: t('Agreement'),
        AgreementTemplate: t('Agreement template'),
        AgreementSigner: t('Signer'),
        JournalEntry: t('Transaction'),
        Attachment: t('File'),
        AccountingPeriod: t('Month'),
        BankImport: t('Bank statement'),
        BankImportRow: t('Bank line'),
        Counterparty: t('Counterparty'),
        Currency: t('Currency'),
        ExchangeRate: t('Exchange rate'),
        GlAccount: t('Account'),
        MoneyAccount: t('Bank or cash account'),
        RecurringTemplate: t('Recurring transaction'),
        Commitment: t('Commitment'),
        PostingRule: t('Posting rule'),
        PaymentCard: t('Card'),
        Wallet: t('Wallet'),
        WalletRule: t('Wallet rule'),
        BankRule: t('Bank rule'),
        WalletTransaction: t('Wallet transfer'),
        PayrollRun: t('Payroll'),
        PayrollLine: t('Payroll line'),
        PayrollPayment: t('Payroll payment'),
        PayrollRefund: t('Refund'),
        Entity: t('Entity'),
        EntityGroup: t('Entity group'),
        EntityOfficer: t('Officer'),
        EntityOwnership: t('Shareholding'),
        EquityPlan: t('Equity plan'),
        EquityGrant: t('Equity grant'),
        EquityEvent: t('Equity event'),
        BudgetVersion: t('Budget'),
        PnlLine: t('P&L line'),
        Role: t('Role'),
        SsoGroupMapping: t('SSO group mapping'),
        Integration: t('Integration'),
        User: t('User'),
        TimeOffRequest: t('Time off'),
        Holiday: t('Holiday'),
        CalendarEvent: t('Company event'),
    };

    return { areas, events, subjects };
}

function show(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }
    if (typeof value === 'boolean') {
        return value ? '✓' : '✗';
    }

    return typeof value === 'string' || typeof value === 'number'
        ? String(value)
        : JSON.stringify(value);
}

const humanize = (key: string) => key.replace(/_id$/, '').replace(/_/g, ' ');

/**
 * A feed of activity lines. Consecutive lines of one request (one click)
 * are folded under the first, so "approve payroll" reads as one action.
 */
export function ActivityList({
    rows,
    entityCodes = {},
    compact = false,
    empty,
}: {
    rows: ActivityRow[];
    entityCodes?: Record<number, string>;
    compact?: boolean;
    empty?: string;
}) {
    const { t } = useTrans();
    const groups: ActivityRow[][] = [];
    for (const row of rows) {
        const last = groups[groups.length - 1];
        if (last && row.request && last[0].request === row.request) {
            last.push(row);
        } else {
            groups.push([row]);
        }
    }

    if (rows.length === 0) {
        return (
            <p className="py-6 text-center text-sm text-muted-foreground">
                {empty ?? t('Nothing recorded yet.')}
            </p>
        );
    }

    return (
        <ul className="divide-y">
            {groups.map((group) => (
                <ActivityGroup
                    key={group[0].id}
                    group={group}
                    entityCodes={entityCodes}
                    compact={compact}
                />
            ))}
        </ul>
    );
}

function ActivityGroup({
    group,
    entityCodes,
    compact,
}: {
    group: ActivityRow[];
    entityCodes: Record<number, string>;
    compact: boolean;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const [head, ...rest] = group;

    return (
        <li className="py-3">
            <ActivityLine
                row={head}
                entityCodes={entityCodes}
                compact={compact}
            />
            {rest.length > 0 && (
                <div className="mt-1.5 ml-4 border-l pl-3">
                    <button
                        type="button"
                        className="flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground pointer-coarse:min-h-11"
                        aria-expanded={open}
                        onClick={() => setOpen(!open)}
                    >
                        {open ? (
                            <ChevronDown className="size-3.5" />
                        ) : (
                            <ChevronRight className="size-3.5" />
                        )}
                        {t('Same action: :n more changes', {
                            n: rest.length,
                        })}
                    </button>
                    {open && (
                        <ul className="mt-2 space-y-3">
                            {rest.map((r) => (
                                <li key={r.id}>
                                    <ActivityLine
                                        row={r}
                                        entityCodes={entityCodes}
                                        compact={compact}
                                        nested
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </li>
    );
}

function ActivityLine({
    row,
    entityCodes,
    compact,
    nested = false,
}: {
    row: ActivityRow;
    entityCodes: Record<number, string>;
    compact: boolean;
    nested?: boolean;
}) {
    const { t, locale } = useTrans();
    const { areas, events, subjects } = useActivityLabels();
    const [open, setOpen] = useState(false);
    const attributes = row.changes?.attributes ?? {};
    const old = row.changes?.old ?? {};
    const changed = Object.keys(attributes);
    const status =
        'status' in attributes && typeof attributes.status === 'string'
            ? attributes.status
            : null;
    const hasDetails =
        row.detail &&
        (changed.length > 0 || Object.keys(row.properties ?? {}).length > 0);
    const actor =
        row.causer?.name ??
        row.actorLabel ??
        (row.via === 'system' ? t('System') : t('Someone'));
    const subjectType = row.subject
        ? (subjects[row.subject.type] ?? row.subject.type)
        : null;
    const subjectName = row.subject
        ? (row.subject.label ?? `#${row.subject.id}`)
        : null;

    return (
        <div className={cn('text-sm', nested && 'text-[13px]')}>
            <div className="flex flex-wrap items-baseline gap-x-1.5 gap-y-1">
                <span className="font-medium">{actor}</span>
                <Badge
                    variant={
                        row.event === 'login_failed' ||
                        row.event === 'agreement_tamper_detected'
                            ? 'negative'
                            : row.event.includes('deleted') ||
                                row.event.includes('reversed') ||
                                row.event.includes('voided')
                              ? 'warning'
                              : 'secondary'
                    }
                >
                    {events[row.event] ?? row.event.replace(/_/g, ' ')}
                </Badge>
                {subjectType && (
                    <span className="min-w-0 break-words">
                        <span className="text-muted-foreground">
                            {subjectType}
                        </span>{' '}
                        {row.subject?.url ? (
                            <Link
                                href={row.subject.url}
                                className="font-medium hover:underline"
                            >
                                {subjectName}
                            </Link>
                        ) : (
                            <span className="font-medium">{subjectName}</span>
                        )}
                    </span>
                )}
                {status && row.event === 'updated' && (
                    <span className="text-muted-foreground">
                        {t('status')}:{' '}
                        {'status' in old ? `${show(old.status)} → ` : ''}
                        {status}
                    </span>
                )}
            </div>
            <div className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-muted-foreground">
                <time dateTime={row.at ?? undefined} className="tabular-nums">
                    {formatDateTime(row.at, locale)}
                </time>
                {!compact && row.area && (
                    <span>· {areas[row.area] ?? row.area}</span>
                )}
                {row.entity !== null && entityCodes[row.entity] && (
                    <span>· {entityCodes[row.entity]}</span>
                )}
                {row.via && row.via !== 'web' && (
                    <span>
                        ·{' '}
                        {row.via === 'api'
                            ? t('via API')
                            : row.via === 'mcp'
                              ? t('via AI assistant')
                              : t('automatic')}
                    </span>
                )}
                {changed.length > 0 && !open && row.detail && (
                    <span className="truncate">
                        · {changed.map(humanize).join(', ')}
                    </span>
                )}
                {hasDetails && (
                    <button
                        type="button"
                        className="text-foreground/70 underline-offset-2 hover:underline pointer-coarse:-my-3.5 pointer-coarse:py-3.5"
                        aria-expanded={open}
                        onClick={() => setOpen(!open)}
                    >
                        {open ? t('Hide') : t('Details')}
                    </button>
                )}
            </div>
            {open && hasDetails && (
                <ActivityDetails
                    attributes={attributes}
                    old={old}
                    properties={row.properties ?? {}}
                />
            )}
        </div>
    );
}

function ActivityDetails({
    attributes,
    old,
    properties,
}: {
    attributes: Json;
    old: Json;
    properties: Json;
}) {
    const keys = Object.keys(attributes);
    const props = Object.entries(properties).filter(
        ([k]) => !['old', 'new'].includes(k),
    );

    return (
        <div className="mt-2 space-y-2 rounded-md bg-muted/50 p-3 text-xs">
            {keys.length > 0 && (
                <dl className="grid grid-cols-[minmax(6rem,auto)_1fr] gap-x-4 gap-y-1">
                    {keys.map((key) => (
                        <Fragment key={key}>
                            <dt className="text-muted-foreground">
                                {humanize(key)}
                            </dt>
                            <dd className="min-w-0 break-words">
                                {key in old && (
                                    <>
                                        <span className="text-muted-foreground line-through">
                                            {show(old[key])}
                                        </span>{' '}
                                        →{' '}
                                    </>
                                )}
                                {show(attributes[key])}
                            </dd>
                        </Fragment>
                    ))}
                </dl>
            )}
            {('old' in properties || 'new' in properties) && (
                <dl className="grid grid-cols-[minmax(6rem,auto)_1fr] gap-x-4 gap-y-1">
                    <dt className="text-muted-foreground">−</dt>
                    <dd className="min-w-0 break-words">
                        {show(properties.old)}
                    </dd>
                    <dt className="text-muted-foreground">+</dt>
                    <dd className="min-w-0 break-words">
                        {show(properties.new)}
                    </dd>
                </dl>
            )}
            {props.length > 0 && (
                <dl className="grid grid-cols-[minmax(6rem,auto)_1fr] gap-x-4 gap-y-1">
                    {props.map(([k, v]) => (
                        <Fragment key={k}>
                            <dt className="text-muted-foreground">
                                {humanize(k)}
                            </dt>
                            <dd className="min-w-0 break-words">{show(v)}</dd>
                        </Fragment>
                    ))}
                </dl>
            )}
        </div>
    );
}
