import { Head, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/admin/page-header';
import {
    MissingRates,
    OverviewFilters,
    type OverviewEntityProps,
} from '@/components/finance/overview-filters';
import { Money } from '@/components/money';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import reports from '@/routes/finance/reports';

type Item = {
    account: string;
    who: string | null;
    entity: string;
    entityId: number;
    accountId: number;
    currency: string | null;
    native: string | null;
    value: string | null;
};

type Group = { code: string; name: string; total: string; items: Item[] };

type Props = OverviewEntityProps & {
    report: {
        currency: string;
        sections: { owe: Group[]; owed: Group[]; intercompany: Group[] };
        owe: string;
        owed: string;
        net: string;
        intercompany: string;
        missingRates: string[];
    };
    filters: { entity: number | 'all'; asOf: string };
};

export default function Debts({
    report,
    filters,
    entities,
    canConsolidate,
    currency,
}: Props) {
    const { t } = useTrans();
    const c = report.currency;
    const consolidated = filters.entity === 'all';
    const empty =
        report.sections.owe.length === 0 &&
        report.sections.owed.length === 0 &&
        report.sections.intercompany.length === 0;

    return (
        <>
            <Head title={t('Debts')} />
            <div className="flex max-w-6xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Debts')}
                    description={t(
                        'What we owe and what is owed to us on the day, by person, supplier or lender.',
                    )}
                />
                <OverviewFilters
                    url={reports.debts().url}
                    query={{ entity: filters.entity, as_of: filters.asOf }}
                    entities={entities}
                    canConsolidate={canConsolidate}
                    currency={currency}
                />

                <div className="grid gap-3 sm:grid-cols-3">
                    <Stat label={t('We owe')} value={report.owe} currency={c} />
                    <Stat
                        label={t('Owed to us')}
                        value={report.owed}
                        currency={c}
                    />
                    <div className="flex flex-col gap-1 surface p-4">
                        <span className="text-sm text-muted-foreground">
                            {t('Net')}
                        </span>
                        <span className="text-2xl font-medium tracking-tight">
                            <Money value={report.net} currency={c} />
                        </span>
                        <span className="text-xs text-muted-foreground">
                            {t('Owed to us less what we owe')}
                        </span>
                    </div>
                </div>

                {empty && (
                    <p className="text-sm text-muted-foreground">
                        {t('Nobody owes anything on this day.')}
                    </p>
                )}

                <Section
                    title={t('We owe')}
                    groups={report.sections.owe}
                    currency={c}
                    consolidated={consolidated}
                    asOf={filters.asOf}
                />
                <Section
                    title={t('Owed to us')}
                    groups={report.sections.owed}
                    currency={c}
                    consolidated={consolidated}
                    asOf={filters.asOf}
                />
                <Section
                    title={t('Between our companies')}
                    description={
                        consolidated
                            ? t(
                                  'Positive: owed to the company named; negative: it owes. These cancel out in the holding and are not in the totals above.',
                              )
                            : t(
                                  'Positive: another of our companies owes this one; negative: this one owes it.',
                              )
                    }
                    groups={report.sections.intercompany}
                    currency={c}
                    consolidated={consolidated}
                    asOf={filters.asOf}
                />

                <p className="text-xs text-pretty text-muted-foreground">
                    {t(
                        'Balances are valued at the rate of the day, from the currency they are held in (a USDT wallet stays in USDT). Only posted entries count.',
                    )}
                </p>
                <MissingRates rates={report.missingRates} />
            </div>
        </>
    );
}

function Stat({
    label,
    value,
    currency,
}: {
    label: string;
    value: string;
    currency: string;
}) {
    return (
        <div className="flex flex-col gap-1 surface p-4">
            <span className="text-sm text-muted-foreground">{label}</span>
            <span className="text-2xl font-medium tracking-tight">
                <Money value={value} currency={currency} tone="none" />
            </span>
        </div>
    );
}

function Section({
    title,
    description,
    groups,
    currency,
    consolidated,
    asOf,
}: {
    title: string;
    description?: string;
    groups: Group[];
    currency: string;
    consolidated: boolean;
    asOf: string;
}) {
    const { t } = useTrans();
    if (groups.length === 0) {
        return null;
    }

    return (
        <section className="flex flex-col gap-2">
            <div>
                <h2 className="font-semibold">{title}</h2>
                {description && (
                    <p className="text-sm text-pretty text-muted-foreground">
                        {description}
                    </p>
                )}
            </div>
            <div className="surface overflow-x-auto">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{t('Who')}</TableHead>
                            <TableHead>{t('Account')}</TableHead>
                            <TableHead className="text-right">
                                {t('Held as')}
                            </TableHead>
                            <TableHead className="text-right">
                                {currency}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {groups.map((g) => (
                            <GroupRows
                                key={g.code}
                                group={g}
                                consolidated={consolidated}
                                asOf={asOf}
                            />
                        ))}
                    </TableBody>
                </Table>
            </div>
        </section>
    );
}

function GroupRows({
    group,
    consolidated,
    asOf,
}: {
    group: Group;
    consolidated: boolean;
    asOf: string;
}) {
    const { t } = useTrans();

    return (
        <>
            <TableRow className="bg-muted/40 font-medium hover:bg-muted/40">
                <TableCell colSpan={3}>
                    <span className="mr-2 font-mono text-xs text-muted-foreground">
                        {group.code}
                    </span>
                    {group.name}
                </TableCell>
                <TableCell className="text-right">
                    <Money value={group.total} />
                </TableCell>
            </TableRow>
            {group.items.map((i) => (
                <TableRow key={`${i.accountId}|${i.who ?? ''}`}>
                    <TableCell className="pl-6">
                        {i.who ?? (
                            <span className="text-muted-foreground">
                                {t('Not named')}
                            </span>
                        )}
                        {consolidated && (
                            <span className="ml-2 font-mono text-xs text-muted-foreground">
                                {i.entity}
                            </span>
                        )}
                    </TableCell>
                    <TableCell>
                        <Link
                            href={reports.statement({
                                query: {
                                    entity: i.entityId,
                                    account: i.accountId,
                                    to: asOf,
                                },
                            })}
                            className="text-sm text-muted-foreground hover:underline"
                        >
                            {i.account}
                        </Link>
                    </TableCell>
                    <TableCell className="text-right">
                        {i.native !== null && i.currency ? (
                            <Money
                                value={i.native}
                                currency={i.currency}
                                tone="none"
                            />
                        ) : (
                            <span className="text-muted-foreground">—</span>
                        )}
                    </TableCell>
                    <TableCell className="text-right">
                        {i.value !== null ? <Money value={i.value} /> : '—'}
                    </TableCell>
                </TableRow>
            ))}
        </>
    );
}
