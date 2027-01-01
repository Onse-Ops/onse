import { Head, Link } from '@inertiajs/react';
import { AlertTriangle, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import { HistoryButton } from '@/components/activity/activity-card';
import { PageHeader } from '@/components/admin/page-header';
import { FilesCard, type FileRow } from '@/components/documents/files-card';
import {
    CommitmentTable,
    CommitmentTotals,
    type CommitmentMonthly,
    type CommitmentRow,
} from '@/components/finance/commitment-table';
import {
    CounterpartyDialog,
    type CounterpartyDetails,
} from '@/components/finance/counterparty-dialog';
import { PageTabs, usePageTab, type PageTab } from '@/components/page-tabs';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useModules } from '@/hooks/use-modules';
import { useTrans } from '@/hooks/use-trans';
import { countryName, formatDate } from '@/lib/intl';
import { formatAmount, isZero } from '@/lib/money';
import counterparties from '@/routes/finance/counterparties';
import commitmentRoutes from '@/routes/finance/commitments';
import agreementRoutes from '@/routes/people/agreements';

type Option = { value: string; label: string };

/** Figures in the reporting currency, as exact decimal strings. */
type Figures = {
    receivable: string;
    payable: string;
    overdueReceivable: string;
    overduePayable: string;
    invoiced12m: string;
    billed12m: string;
};

type Finance = {
    currency: string;
    totals: Figures;
    perEntity: (Figures & {
        entity: { id: number; code: string; name: string };
    })[];
    /** Currencies left out of the totals for want of a rate. */
    missingRates: string[];
    /** Over all their invoices; `invoices` lists the latest 100. */
    overdueCount: number;
    lastActivity: string | null;
    invoices: {
        id: number;
        kind: 'sales' | 'purchase';
        type: string;
        number: string | null;
        status: string;
        statusLabel: string;
        overdue: boolean;
        entity: string;
        issueDate: string;
        dueDate: string | null;
        currency: string;
        total: string;
        due: string;
        url: string;
    }[];
    /** All invoices and transactions; the lists hold the latest 100. */
    invoiceCount: number;
    transactionCount: number;
    /** One row per transaction; the amount is its size, in the company's currency. */
    transactions: {
        entryId: number;
        date: string;
        entity: string;
        type: string;
        description: string;
        currency: string;
        amount: string;
        url: string;
    }[];
};

type Props = {
    counterparty: CounterpartyDetails & {
        id: number;
        kindLabel: string;
        archived: boolean;
    };
    documents: FileRow[];
    documentTypes: Option[];
    companies: { id: number; name: string }[];
    kinds: Option[];
    countries: string[];
    canEdit: boolean;
    agreements: {
        id: number;
        title: string;
        entity: string;
        status: string;
        statusLabel: string;
        expiryDate: string | null;
    }[];
    canCreateAgreement: boolean;
    /** Null without finance.view anywhere. */
    finance: Finance | null;
    /** What we pay them, or they pay us, on repeat; null like `finance`. */
    services: { rows: CommitmentRow[]; monthly: CommitmentMonthly } | null;
    canAddService: boolean;
};

/**
 * One counterparty: money with them (in the companies where the viewer
 * reads finances), their contracts and papers, and what needs attention.
 */
export default function CounterpartyShow({
    counterparty: c,
    documents,
    documentTypes,
    companies,
    kinds,
    countries,
    canEdit,
    agreements,
    canCreateAgreement,
    finance,
    services,
    canAddService,
}: Props) {
    const { t, locale } = useTrans();
    // Each amount with its currency's decimals (up to 8 for crypto).
    const money = (value: string, currency: string) =>
        formatAmount(value, currency, locale);

    const on = useModules();
    const waiting = agreements.filter(
        (a) => a.status === 'sent' || a.status === 'partially_signed',
    );
    const expiring = documents.filter(
        (d) => d.expiresInDays !== null && d.expiresInDays <= 30,
    );
    const overdueCount = finance?.overdueCount ?? 0;

    const tabs: PageTab[] = [
        { key: 'overview', label: t('Overview') },
        ...(finance && on('invoicing')
            ? [
                  {
                      key: 'invoices',
                      label: t('Invoices and bills'),
                      count: finance.invoiceCount,
                  },
              ]
            : []),
        ...(finance
            ? [
                  {
                      key: 'transactions',
                      label: t('Transactions'),
                      count: finance.transactionCount,
                  },
              ]
            : []),
        ...(services
            ? [
                  {
                      key: 'services',
                      label: t('Services'),
                      count: services.rows.length,
                  },
              ]
            : []),
        {
            key: 'contracts',
            label: t('Contracts and documents'),
            count: agreements.length + documents.length,
        },
    ];
    const [tab, selectTab] = usePageTab(tabs);

    return (
        <>
            <Head title={c.name} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={c.name}
                    description={c.kindLabel}
                    actions={
                        <>
                            <HistoryButton subject={`Counterparty:${c.id}`} />
                            {canEdit && (
                                <CounterpartyDialog
                                    kinds={kinds}
                                    countries={countries}
                                    counterparty={c}
                                    trigger={
                                        <Button variant="outline">
                                            <Pencil />
                                            {t('Edit')}
                                        </Button>
                                    }
                                />
                            )}
                        </>
                    }
                />
                {c.archived && (
                    <div>
                        <Badge variant="secondary">{t('Archived')}</Badge>
                    </div>
                )}

                <PageTabs tabs={tabs} current={tab} onChange={selectTab} />

                {tab === 'overview' && (
                    <>
                        {finance && (
                            <FinanceOverview finance={finance} money={money} />
                        )}

                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Needs attention')}</CardTitle>
                            </CardHeader>
                            <CardContent>
                                {overdueCount +
                                    waiting.length +
                                    expiring.length ===
                                0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t('Nothing needs attention.')}
                                    </p>
                                ) : (
                                    <ul className="divide-y text-sm">
                                        {overdueCount > 0 && (
                                            <AttentionItem
                                                label={t(
                                                    'Overdue invoices or bills: :count',
                                                    {
                                                        count: overdueCount,
                                                    },
                                                )}
                                                onOpen={() =>
                                                    selectTab('invoices')
                                                }
                                                openLabel={t('Open')}
                                            />
                                        )}
                                        {waiting.length > 0 && (
                                            <AttentionItem
                                                label={t(
                                                    'Agreements waiting for signatures: :count',
                                                    {
                                                        count: waiting.length,
                                                    },
                                                )}
                                                onOpen={() =>
                                                    selectTab('contracts')
                                                }
                                                openLabel={t('Open')}
                                            />
                                        )}
                                        {expiring.length > 0 && (
                                            <AttentionItem
                                                label={t(
                                                    'Documents expired or expiring within 30 days: :count',
                                                    {
                                                        count: expiring.length,
                                                    },
                                                )}
                                                onOpen={() =>
                                                    selectTab('contracts')
                                                }
                                                openLabel={t('Open')}
                                            />
                                        )}
                                    </ul>
                                )}
                            </CardContent>
                        </Card>

                        <DetailsCard counterparty={c} />
                    </>
                )}

                {tab === 'invoices' && finance && (
                    <div className="surface">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Number')}</TableHead>
                                    <TableHead>{t('Kind')}</TableHead>
                                    <TableHead>{t('Entity')}</TableHead>
                                    <TableHead>{t('Issued')}</TableHead>
                                    <TableHead>{t('Due')}</TableHead>
                                    <TableHead className="text-right">
                                        {t('Total')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Open')}
                                    </TableHead>
                                    <TableHead>{t('Status')}</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {finance.invoices.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={8}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            {t('No invoices or bills yet.')}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {finance.invoices.map((i) => (
                                    <TableRow key={i.id}>
                                        <TableCell className="font-medium">
                                            <Link
                                                href={i.url}
                                                className="hover:underline"
                                            >
                                                {i.number ?? t('Draft')}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            {i.type === 'credit_note'
                                                ? t('Credit note')
                                                : i.kind === 'sales'
                                                  ? t('Sales invoice')
                                                  : t('Bill')}
                                        </TableCell>
                                        <TableCell>{i.entity}</TableCell>
                                        <TableCell>
                                            {formatDate(i.issueDate, locale)}
                                        </TableCell>
                                        <TableCell>
                                            {i.dueDate
                                                ? formatDate(i.dueDate, locale)
                                                : '—'}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {money(i.total, i.currency)}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {isZero(i.due)
                                                ? '—'
                                                : money(i.due, i.currency)}
                                        </TableCell>
                                        <TableCell>
                                            {i.overdue ? (
                                                <Badge variant="warning">
                                                    <AlertTriangle />
                                                    {t('Overdue')}
                                                </Badge>
                                            ) : (
                                                <Badge variant="muted">
                                                    {i.statusLabel}
                                                </Badge>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                        {finance.invoiceCount > finance.invoices.length && (
                            <p className="p-3 text-xs text-muted-foreground">
                                {t('The latest :shown of :count.', {
                                    shown: finance.invoices.length,
                                    count: finance.invoiceCount,
                                })}
                            </p>
                        )}
                    </div>
                )}

                {tab === 'transactions' && finance && (
                    <div className="surface">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Date')}</TableHead>
                                    <TableHead>{t('Entity')}</TableHead>
                                    <TableHead>{t('Type')}</TableHead>
                                    <TableHead>{t('Description')}</TableHead>
                                    <TableHead className="text-right">
                                        {t('Amount')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {finance.transactions.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={5}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            {t(
                                                'No transactions with them yet.',
                                            )}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {finance.transactions.map((l) => (
                                    <TableRow key={l.entryId}>
                                        <TableCell>
                                            <Link
                                                href={l.url}
                                                className="hover:underline"
                                            >
                                                {formatDate(l.date, locale)}
                                            </Link>
                                        </TableCell>
                                        <TableCell>{l.entity}</TableCell>
                                        <TableCell>{l.type}</TableCell>
                                        <TableCell className="max-w-md truncate">
                                            {l.description}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {formatAmount(
                                                l.amount,
                                                l.currency,
                                                locale,
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                        <p className="p-3 text-xs text-muted-foreground">
                            {finance.transactionCount >
                            finance.transactions.length
                                ? t(
                                      'Posted transactions with them, newest first: the latest :shown of :count.',
                                      {
                                          shown: finance.transactions.length,
                                          count: finance.transactionCount,
                                      },
                                  )
                                : t(
                                      'Posted transactions with them, newest first.',
                                  )}
                        </p>
                    </div>
                )}

                {tab === 'services' && services && (
                    <>
                        {canAddService && (
                            <div>
                                <Button asChild>
                                    <Link
                                        href={commitmentRoutes.create({
                                            query: { counterparty: c.id },
                                        })}
                                    >
                                        <Plus />
                                        {t('Add commitment')}
                                    </Link>
                                </Button>
                            </div>
                        )}
                        <CommitmentTotals monthly={services.monthly} />
                        <CommitmentTable
                            rows={services.rows}
                            showCounterparty={false}
                            empty={t(
                                'No subscriptions or other regular payments with them yet.',
                            )}
                        />
                    </>
                )}

                {tab === 'contracts' && (
                    <ContractsTab
                        counterpartyId={c.id}
                        agreements={agreements}
                        canCreateAgreement={canCreateAgreement}
                        documents={documents}
                        documentTypes={documentTypes}
                        companies={companies}
                    />
                )}
            </div>
        </>
    );
}

/** The headline figures, then the same per company of ours. */
function FinanceOverview({
    finance,
    money,
}: {
    finance: Finance;
    money: (value: string, currency: string) => string;
}) {
    const { t, locale } = useTrans();
    // Owed, overdue, invoiced and billed all come from invoices.
    const invoicing = useModules()('invoicing');
    const f = finance.totals;
    const cur = finance.currency;

    return (
        <>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                {invoicing && (
                    <>
                        <StatTile
                            label={t('They owe us')}
                            value={money(f.receivable, cur)}
                            overdue={
                                isZero(f.overdueReceivable)
                                    ? null
                                    : t(':amount overdue', {
                                          amount: money(
                                              f.overdueReceivable,
                                              cur,
                                          ),
                                      })
                            }
                        />
                        <StatTile
                            label={t('We owe them')}
                            value={money(f.payable, cur)}
                            overdue={
                                isZero(f.overduePayable)
                                    ? null
                                    : t(':amount overdue', {
                                          amount: money(f.overduePayable, cur),
                                      })
                            }
                        />
                        <StatTile
                            label={t('Invoiced, last 12 months')}
                            value={money(f.invoiced12m, cur)}
                        />
                        <StatTile
                            label={t('Billed, last 12 months')}
                            value={money(f.billed12m, cur)}
                        />
                    </>
                )}
                <StatTile
                    label={t('Last transaction')}
                    value={
                        finance.lastActivity
                            ? formatDate(finance.lastActivity, locale)
                            : '—'
                    }
                />
            </div>
            {invoicing && (
                <p className="-mt-3 text-xs text-muted-foreground">
                    {t(
                        'In :currency at today’s rates, net of tax for invoiced and billed.',
                        {
                            currency: cur,
                        },
                    )}
                    {finance.missingRates.length > 0 &&
                        ` ${t('Left out for want of a rate: :currencies.', {
                            currencies: finance.missingRates.join(', '),
                        })}`}
                </p>
            )}

            {finance.perEntity.length > 1 && (
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Our company')}</TableHead>
                                <TableHead className="text-right">
                                    {t('They owe us')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('We owe them')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('Overdue')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('Invoiced, 12 months')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('Billed, 12 months')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {finance.perEntity.map((r) => (
                                <TableRow key={r.entity.id}>
                                    <TableCell className="font-medium">
                                        {r.entity.name}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {money(r.receivable, cur)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {money(r.payable, cur)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {isZero(r.overdueReceivable) &&
                                            isZero(r.overduePayable) &&
                                            '—'}
                                        {!isZero(r.overdueReceivable) && (
                                            <div>
                                                {t('to us :amount', {
                                                    amount: money(
                                                        r.overdueReceivable,
                                                        cur,
                                                    ),
                                                })}
                                            </div>
                                        )}
                                        {!isZero(r.overduePayable) && (
                                            <div>
                                                {t('by us :amount', {
                                                    amount: money(
                                                        r.overduePayable,
                                                        cur,
                                                    ),
                                                })}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {money(r.invoiced12m, cur)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {money(r.billed12m, cur)}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}
        </>
    );
}

/** One headline figure; an overdue part shows as a status badge, not colour alone. */
function StatTile({
    label,
    value,
    overdue,
}: {
    label: string;
    value: string;
    overdue?: string | null;
}) {
    return (
        <div className="flex flex-col gap-1 surface p-4">
            <div className="text-sm text-muted-foreground">{label}</div>
            <div className="text-xl font-semibold">{value}</div>
            {overdue && (
                <div>
                    <Badge variant="warning">
                        <AlertTriangle />
                        {overdue}
                    </Badge>
                </div>
            )}
        </div>
    );
}

function AttentionItem({
    label,
    onOpen,
    openLabel,
}: {
    label: string;
    onOpen: () => void;
    openLabel: string;
}) {
    return (
        <li className="flex items-center justify-between gap-2 py-2">
            <span className="flex items-center gap-2">
                <AlertTriangle className="size-4 text-warning" />
                {label}
            </span>
            <Button variant="ghost" size="sm" onClick={onOpen}>
                {openLabel}
            </Button>
        </li>
    );
}

function DetailsCard({
    counterparty: c,
}: {
    counterparty: Props['counterparty'];
}) {
    const { t, locale } = useTrans();
    const details: [string, string | null][] = [
        [t('Tax ID'), c.taxId],
        [t('Country'), c.country ? countryName(c.country, locale) : null],
        [t('Address'), c.address],
        [t('Email'), c.email],
        [t('Login'), c.login],
        [t('Notes'), c.notes],
    ];

    if (!c.website && details.every(([, v]) => !v)) {
        return null;
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Details')}</CardTitle>
            </CardHeader>
            <CardContent>
                <dl className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                    {c.website && (
                        <div>
                            <dt className="text-muted-foreground">
                                {t('Website')}
                            </dt>
                            <dd>
                                <a
                                    href={c.website}
                                    target="_blank"
                                    rel="noreferrer noopener"
                                    className="hover:underline"
                                >
                                    {c.website.replace(/^https?:\/\//, '')}
                                </a>
                            </dd>
                        </div>
                    )}
                    {details
                        .filter(([, v]) => v)
                        .map(([label, value]) => (
                            <div key={label}>
                                <dt className="text-muted-foreground">
                                    {label}
                                </dt>
                                <dd className="break-words whitespace-pre-line">
                                    {value}
                                </dd>
                            </div>
                        ))}
                </dl>
            </CardContent>
        </Card>
    );
}

/** Agreements signed through Onse, then the files each company keeps. */
function ContractsTab({
    counterpartyId,
    agreements,
    canCreateAgreement,
    documents,
    documentTypes,
    companies,
}: {
    counterpartyId: number;
    agreements: Props['agreements'];
    canCreateAgreement: boolean;
    documents: FileRow[];
    documentTypes: Option[];
    companies: Props['companies'];
}) {
    const { t, locale } = useTrans();
    const [company, setCompany] = useState<number | null>(
        companies[0]?.id ?? null,
    );

    return (
        <>
            {(canCreateAgreement || agreements.length > 0) && (
                <Card>
                    <CardHeader className="flex flex-row items-start justify-between gap-4 max-sm:flex-wrap">
                        <div className="grid gap-1.5">
                            <CardTitle>{t('Agreements')}</CardTitle>
                            <CardDescription>
                                {t(
                                    'Contracts signed through Onse. Once everyone has signed, the signed PDF is filed below.',
                                )}
                            </CardDescription>
                        </div>
                        {canCreateAgreement && (
                            <Button size="sm" asChild>
                                <Link
                                    href={agreementRoutes.create({
                                        query: { counterparty: counterpartyId },
                                    })}
                                >
                                    <Plus />
                                    {t('Send for signature')}
                                </Link>
                            </Button>
                        )}
                    </CardHeader>
                    <CardContent>
                        {agreements.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                {t('No agreements.')}
                            </p>
                        ) : (
                            <ul className="divide-y text-sm">
                                {agreements.map((a) => (
                                    <li
                                        key={a.id}
                                        className="flex flex-wrap items-center justify-between gap-2 py-2"
                                    >
                                        <div className="min-w-0">
                                            <Link
                                                href={agreementRoutes.show(
                                                    a.id,
                                                )}
                                                className="font-medium hover:underline"
                                            >
                                                {a.title}
                                            </Link>
                                            <div className="text-xs text-muted-foreground">
                                                {a.entity}
                                                {a.expiryDate &&
                                                    ` · ${t('until :date', { date: formatDate(a.expiryDate, locale) })}`}
                                            </div>
                                        </div>
                                        <Badge
                                            variant={
                                                a.status === 'signed'
                                                    ? 'secondary'
                                                    : 'outline'
                                            }
                                        >
                                            {a.statusLabel}
                                        </Badge>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </CardContent>
                </Card>
            )}

            <FilesCard
                title={t('Documents')}
                description={t(
                    'Contracts, NDAs, orders and certificates. Each file belongs to one of our companies and is seen only by people with access to it. Files are stored encrypted.',
                )}
                titlePlaceholder={t('e.g. Services agreement 2026')}
                documents={documents}
                types={documentTypes}
                canManage={company !== null}
                endpoints={{
                    store: counterparties.documents.store.url(counterpartyId),
                    update: (id) => counterparties.documents.update.url(id),
                    destroy: (id) => counterparties.documents.destroy.url(id),
                }}
                uploadData={
                    company !== null ? { entity_id: company } : undefined
                }
                uploadControls={
                    companies.length > 1 && (
                        <div className="grid max-w-sm gap-2">
                            <Label htmlFor="cp-doc-company">
                                {t('Our company')}
                            </Label>
                            <NativeSelect
                                id="cp-doc-company"
                                value={company ?? ''}
                                onChange={(e) =>
                                    setCompany(Number(e.target.value))
                                }
                            >
                                {companies.map((e) => (
                                    <option key={e.id} value={e.id}>
                                        {e.name}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                    )
                }
                only={['documents']}
            />
        </>
    );
}

CounterpartyShow.layout = {
    breadcrumbs: [{ title: 'Counterparties', href: counterparties.index() }],
};
