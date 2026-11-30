import { Head, Link, router } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Money } from '@/components/money';
import { Archive, ArchiveRestore, Pencil, Plus } from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatAmount } from '@/lib/money';
import moneyAccounts from '@/routes/finance/money-accounts';
import { statement } from '@/routes/finance/reports';

type Row = {
    id: number;
    name: string;
    type: string;
    typeLabel: string;
    currency: string;
    institution: string | null;
    identifier: string | null;
    person: string | null;
    entity: { id: number; code: string; currency: string };
    glAccountId: number;
    glCode: string;
    archived: boolean;
    canManage: boolean;
    balance: {
        native: string;
        functional: string;
        reporting: string | null;
    } | null;
};

type Props = {
    accounts: Row[];
    reportingCurrency: string;
    totals: { assets: string; owed: string; incomplete: boolean };
    filters: { archived: boolean };
    canCreate: boolean;
};

export default function MoneyAccountsIndex({
    accounts,
    reportingCurrency,
    totals,
    filters,
    canCreate,
}: Props) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={t('Money accounts')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Money accounts')}
                    description={t(
                        'Banks, cash, cards, wallets — and money people paid on the company’s behalf.',
                    )}
                    actions={
                        canCreate && (
                            <Button asChild>
                                <Link href={moneyAccounts.create()}>
                                    <Plus />
                                    {t('Add account')}
                                </Link>
                            </Button>
                        )
                    }
                />

                {!filters.archived && accounts.length > 0 && (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="surface p-4">
                            <div className="text-sm text-muted-foreground">
                                {t('Total balance')}
                            </div>
                            <div className="text-2xl font-semibold tabular-nums">
                                <Money
                                    value={totals.assets}
                                    currency={reportingCurrency}
                                />
                            </div>
                        </div>
                        <div className="surface p-4">
                            <div className="text-sm text-muted-foreground">
                                {t('Owed to individuals')}
                            </div>
                            <div className="text-2xl font-semibold tabular-nums">
                                <Money
                                    value={totals.owed}
                                    currency={reportingCurrency}
                                />
                            </div>
                        </div>
                        {totals.incomplete && (
                            <p className="text-xs text-warning sm:col-span-2">
                                {t(
                                    'Some balances are missing from the totals because an exchange rate is missing.',
                                )}
                            </p>
                        )}
                    </div>
                )}

                <label className="flex items-center gap-2 text-sm">
                    <Checkbox
                        checked={filters.archived}
                        onCheckedChange={(v) =>
                            router.get(
                                moneyAccounts.index().url,
                                v === true ? { archived: 1 } : {},
                                { preserveState: true, replace: true },
                            )
                        }
                    />
                    {t('Archived only')}
                </label>

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Account')}</TableHead>
                                <TableHead>{t('Entity')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Balance')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('In :currency', {
                                        currency: reportingCurrency,
                                    })}
                                </TableHead>
                                <TableHead className="w-24" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {accounts.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No accounts yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {accounts.map((a) => (
                                <TableRow key={a.id}>
                                    <TableCell>
                                        <Link
                                            href={statement({
                                                query: {
                                                    entity: a.entity.id,
                                                    account: a.glAccountId,
                                                },
                                            })}
                                            className="font-medium hover:underline"
                                        >
                                            {a.name}
                                        </Link>
                                        <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                            <Badge variant="outline">
                                                {a.typeLabel}
                                            </Badge>
                                            {a.person && (
                                                <span>{a.person}</span>
                                            )}
                                            {a.institution && (
                                                <span>{a.institution}</span>
                                            )}
                                            {a.identifier && (
                                                <span className="font-mono">
                                                    {a.identifier}
                                                </span>
                                            )}
                                        </div>
                                    </TableCell>
                                    <TableCell className="font-mono">
                                        {a.entity.code}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap tabular-nums">
                                        <Money
                                            value={a.balance?.native}
                                            currency={a.currency}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap text-muted-foreground tabular-nums">
                                        {a.balance?.reporting
                                            ? formatAmount(
                                                  a.balance.reporting,
                                                  reportingCurrency,
                                                  locale,
                                              )
                                            : t('no rate')}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {a.canManage && (
                                            <>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    asChild
                                                    aria-label={t('Edit')}
                                                >
                                                    <Link
                                                        href={moneyAccounts.edit(
                                                            a.id,
                                                        )}
                                                    >
                                                        <Pencil />
                                                    </Link>
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={
                                                        a.archived
                                                            ? t('Restore')
                                                            : t('Archive')
                                                    }
                                                    onClick={() =>
                                                        action.post(
                                                            moneyAccounts.archive.url(
                                                                a.id,
                                                            ),
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    {a.archived ? (
                                                        <ArchiveRestore />
                                                    ) : (
                                                        <Archive />
                                                    )}
                                                </Button>
                                            </>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>
        </>
    );
}

MoneyAccountsIndex.layout = {
    breadcrumbs: [{ title: 'Money accounts', href: moneyAccounts.index() }],
};
