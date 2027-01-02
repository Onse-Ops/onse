import { Head, Link } from '@inertiajs/react';
import { AlertTriangle, Check } from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { PaymentTable, type Payment } from '@/components/finance/payment-table';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatDate } from '@/lib/intl';
import { formatAmount } from '@/lib/money';
import commitments from '@/routes/finance/commitments';
import payments from '@/routes/finance/payments';

type Account = {
    id: number;
    name: string;
    entity: string;
    currency: string;
    needed: string;
    /** False when a payment's currency has no rate. */
    complete: boolean;
    balance: string;
    short: string | null;
    dataUntil: string | null;
};

type Props = {
    today: string;
    until: string;
    attention: Payment[];
    upcoming: Payment[];
    answered: Payment[];
    totals: {
        currency: string;
        expense: string;
        income: string;
        missingRates: string[];
    };
    accounts: Account[];
    canOpenCommitments: boolean;
    /** From an email: the payment to answer. */
    open: number | null;
};

/** What should be paid or come in, when, and whether it was. */
export default function Payments({
    today,
    until,
    attention,
    upcoming,
    answered,
    totals,
    accounts,
    canOpenCommitments,
    open,
}: Props) {
    const { t, locale } = useTrans();
    const money = (v: string) => formatAmount(v, totals.currency, locale);
    const days = [...new Set(upcoming.map((p) => p.dueOn))];

    return (
        <>
            <Head title={t('Payments calendar')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Payments calendar')}
                    description={t(
                        'What should be paid or come in until :date, from your commitments.',
                        { date: formatDate(until, locale) },
                    )}
                    actions={
                        canOpenCommitments && (
                            <Button variant="outline" asChild>
                                <Link href={commitments.index()}>
                                    {t('Commitments')}
                                </Link>
                            </Button>
                        )
                    }
                />

                {attention.length > 0 && (
                    <section className="grid gap-2">
                        <h2 className="text-sm font-medium">
                            {t('Needs an answer')}
                        </h2>
                        <PaymentTable
                            rows={attention}
                            today={today}
                            open={open}
                        />
                    </section>
                )}

                <div className="grid gap-2">
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <Tile
                            label={t('To pay, next 30 days')}
                            value={money(totals.expense)}
                        />
                        <Tile
                            label={t('To come in, next 30 days')}
                            value={money(totals.income)}
                        />
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {t('In :currency at today’s rates.', {
                            currency: totals.currency,
                        })}
                        {totals.missingRates.length > 0 &&
                            ` ${t('Left out for want of a rate: :currencies.', {
                                currencies: totals.missingRates.join(', '),
                            })}`}
                    </p>
                </div>

                {accounts.length > 0 && (
                    <section className="grid gap-2">
                        <h2 className="text-sm font-medium">
                            {t('Enough on the accounts for the next 7 days?')}
                        </h2>
                        <Funding accounts={accounts} />
                    </section>
                )}

                <section className="grid gap-2">
                    <h2 className="text-sm font-medium">{t('Coming up')}</h2>
                    {days.length === 0 ? (
                        <p className="rounded-md border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">
                            {t('Nothing is due in the next 30 days.')}
                        </p>
                    ) : (
                        <PaymentTable
                            rows={upcoming}
                            today={today}
                            open={open}
                        />
                    )}
                </section>

                {answered.length > 0 && (
                    <section className="grid gap-2">
                        <h2 className="text-sm font-medium">
                            {t('Dealt with in the last 30 days')}
                        </h2>
                        <PaymentTable rows={answered} today={today} />
                    </section>
                )}
            </div>
        </>
    );
}

function Tile({ label, value }: { label: string; value: string }) {
    return (
        <div className="flex flex-col gap-1 surface p-4">
            <div className="text-sm text-muted-foreground">{label}</div>
            <div className="text-xl font-semibold">{value}</div>
        </div>
    );
}

function Funding({ accounts }: { accounts: Account[] }) {
    const { t, locale } = useTrans();

    return (
        <div className="surface">
            <Table phone="lines">
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('Account')}</TableHead>
                        <TableHead className="text-right">
                            {t('To leave it')}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('Balance in the books')}
                        </TableHead>
                        <TableHead>{t('Data up to')}</TableHead>
                        <TableHead />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {accounts.map((a) => (
                        <TableRow key={a.id}>
                            <TableCell phone="title">
                                <div className="font-medium">{a.name}</div>
                                <div className="text-xs text-muted-foreground">
                                    {a.entity}
                                </div>
                            </TableCell>
                            <TableCell
                                phone="detail"
                                phoneLabel={t('To leave it')}
                                className="text-right tabular-nums"
                            >
                                {formatAmount(a.needed, a.currency, locale)}
                                {!a.complete && (
                                    <div className="text-xs text-muted-foreground">
                                        {t(
                                            'without payments that have no rate',
                                        )}
                                    </div>
                                )}
                            </TableCell>
                            <TableCell
                                phone="amount"
                                className="text-right tabular-nums"
                            >
                                {formatAmount(a.balance, a.currency, locale)}
                            </TableCell>
                            <TableCell
                                phone="detail"
                                phoneLabel={t('Data up to')}
                                className="whitespace-nowrap"
                            >
                                {a.dataUntil
                                    ? formatDate(a.dataUntil, locale)
                                    : t('Nothing imported yet')}
                            </TableCell>
                            <TableCell phone="status">
                                {a.short ? (
                                    <Badge variant="warning">
                                        <AlertTriangle />
                                        {t(':amount short', {
                                            amount: formatAmount(
                                                a.short,
                                                a.currency,
                                                locale,
                                            ),
                                        })}
                                    </Badge>
                                ) : (
                                    // With payments left out nobody can say it is enough.
                                    a.complete && (
                                        <Badge variant="muted">
                                            <Check />
                                            {t('Enough')}
                                        </Badge>
                                    )
                                )}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}

Payments.layout = {
    breadcrumbs: [{ title: 'Payments calendar', href: payments.index() }],
};
