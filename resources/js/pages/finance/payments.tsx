import { Head, Link, useForm } from '@inertiajs/react';
import { AlertTriangle, Check, Undo2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDate } from '@/lib/intl';
import { formatAmount } from '@/lib/money';
import commitments from '@/routes/finance/commitments';
import payments from '@/routes/finance/payments';

type Payment = {
    id: number;
    commitmentId: number;
    name: string;
    type: 'expense' | 'income';
    entity: string;
    counterparty: string | null;
    dueOn: string;
    /** When they may block the service; null for money in. */
    blockedOn: string | null;
    amount: string;
    currency: string;
    varies: boolean;
    method: string | null;
    paidWith: string;
    cardExpired: boolean;
    dataUntil: string | null;
    state:
        | 'upcoming'
        | 'due'
        | 'unconfirmed'
        | 'overdue'
        | 'at_risk'
        | 'paid'
        | 'skipped';
    stateLabel: string;
    paidOn: string | null;
    note: string | null;
    resolvedBy: string | null;
    responsibles: string[];
    canResolve: boolean;
};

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
                        <PaymentTable rows={attention} today={today} />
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
                        <PaymentTable rows={upcoming} today={today} />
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
            <Table>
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
                            <TableCell>
                                <div className="font-medium">{a.name}</div>
                                <div className="text-xs text-muted-foreground">
                                    {a.entity}
                                </div>
                            </TableCell>
                            <TableCell className="text-right tabular-nums">
                                {formatAmount(a.needed, a.currency, locale)}
                                {!a.complete && (
                                    <div className="text-xs text-muted-foreground">
                                        {t(
                                            'without payments that have no rate',
                                        )}
                                    </div>
                                )}
                            </TableCell>
                            <TableCell className="text-right tabular-nums">
                                {formatAmount(a.balance, a.currency, locale)}
                            </TableCell>
                            <TableCell className="whitespace-nowrap">
                                {a.dataUntil
                                    ? formatDate(a.dataUntil, locale)
                                    : t('Nothing imported yet')}
                            </TableCell>
                            <TableCell>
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

const VARIANT = {
    upcoming: 'muted',
    due: 'info',
    unconfirmed: 'outline',
    overdue: 'warning',
    at_risk: 'negative',
    paid: 'positive',
    skipped: 'muted',
} as const;

function PaymentTable({ rows, today }: { rows: Payment[]; today: string }) {
    const { t, locale } = useTrans();

    // Why it says so: the state alone doesn't tell what to do.
    const reason = (p: Payment): string | null => {
        const data = p.dataUntil
            ? t('Bank data only up to :date.', {
                  date: formatDate(p.dataUntil, locale),
              })
            : t('No bank data for this account.');
        // Whether the data reaches past the date; nobody has looked for the payment in it.
        const covered = p.dataUntil !== null && p.dataUntil > p.dueOn;
        switch (p.state) {
            case 'at_risk':
                return covered
                    ? t(
                          'Nobody confirmed the payment, and their grace days are over.',
                      )
                    : `${t('Their grace days are over.')} ${data}`;
            case 'overdue':
                return t(
                    'The bank data covers this date, but nobody confirmed the payment.',
                );
            case 'unconfirmed':
                return covered
                    ? t('Not confirmed yet; still within the days we wait.')
                    : data;
            case 'paid':
                return [
                    p.paidOn && formatDate(p.paidOn, locale),
                    p.resolvedBy,
                    p.note,
                ]
                    .filter(Boolean)
                    .join(' · ');
            case 'skipped':
                return [p.resolvedBy, p.note].filter(Boolean).join(' · ');
            default:
                return null;
        }
    };

    return (
        <div className="surface">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('Date')}</TableHead>
                        <TableHead>{t('Payment')}</TableHead>
                        <TableHead className="text-right">
                            {t('Amount')}
                        </TableHead>
                        <TableHead>{t('How it is paid')}</TableHead>
                        <TableHead>{t('Status')}</TableHead>
                        <TableHead className="w-40" />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.map((p, i) => (
                        <TableRow key={p.id}>
                            <TableCell className="align-top whitespace-nowrap">
                                {/* The day once, for all its payments. */}
                                {rows[i - 1]?.dueOn !== p.dueOn &&
                                    formatDate(p.dueOn, locale)}
                            </TableCell>
                            <TableCell>
                                <div className="font-medium">{p.name}</div>
                                <div className="text-xs text-muted-foreground">
                                    {[
                                        p.counterparty,
                                        p.entity,
                                        p.responsibles.join(', '),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </div>
                            </TableCell>
                            <TableCell className="text-right whitespace-nowrap tabular-nums">
                                {p.varies && '≈ '}
                                {formatAmount(
                                    p.type === 'expense'
                                        ? `-${p.amount}`
                                        : p.amount,
                                    p.currency,
                                    locale,
                                    { signed: true },
                                )}
                            </TableCell>
                            <TableCell>
                                {p.method ?? t('Not set')}
                                <div className="text-xs text-muted-foreground">
                                    {p.paidWith}
                                </div>
                                {p.cardExpired &&
                                    p.state !== 'paid' &&
                                    p.state !== 'skipped' && (
                                        <Badge variant="warning">
                                            <AlertTriangle />
                                            {t('Card expired by then')}
                                        </Badge>
                                    )}
                            </TableCell>
                            <TableCell>
                                <Badge variant={VARIANT[p.state]}>
                                    {(p.state === 'at_risk' ||
                                        p.state === 'overdue') && (
                                        <AlertTriangle />
                                    )}
                                    {p.stateLabel}
                                </Badge>
                                <div className="max-w-64 text-xs text-muted-foreground">
                                    {reason(p)}
                                    {(p.state === 'unconfirmed' ||
                                        p.state === 'overdue') &&
                                        p.blockedOn &&
                                        ` ${t('They may block it from :date.', {
                                            date: formatDate(
                                                p.blockedOn,
                                                locale,
                                            ),
                                        })}`}
                                </div>
                            </TableCell>
                            <TableCell className="text-right whitespace-nowrap">
                                {p.canResolve &&
                                    (p.state === 'paid' ||
                                    p.state === 'skipped' ? (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                action.put(
                                                    payments.reopen.url(p.id),
                                                )
                                            }
                                        >
                                            <Undo2 />
                                            {t('Undo')}
                                        </Button>
                                    ) : (
                                        <>
                                            <PaidDialog
                                                payment={p}
                                                today={today}
                                            />
                                            <ConfirmButton
                                                variant="ghost"
                                                size="sm"
                                                title={t('Skip this payment?')}
                                                description={t(
                                                    'Use it when nothing has to be paid this time. The next dates stay.',
                                                )}
                                                confirmLabel={t('Skip')}
                                                onConfirm={() =>
                                                    action.put(
                                                        payments.skip.url(p.id),
                                                    )
                                                }
                                            >
                                                {t('Skip')}
                                            </ConfirmButton>
                                        </>
                                    ))}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}

function PaidDialog({
    payment: p,
    today,
}: {
    payment: Payment;
    today: string;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const income = p.type === 'income';
    const form = useForm({
        paid_on: p.dueOn < today ? p.dueOn : today,
        note: '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(payments.paid.url(p.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    <Check />
                    {income ? t('Received') : t('Paid')}
                </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{p.name}</DialogTitle>
                        <DialogDescription>
                            {t(
                                'Confirms the payment here. It does not record a transaction: that comes from the bank import or a draft.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="paid-on">
                            {income ? t('Received on') : t('Paid on')}
                        </Label>
                        <Input
                            id="paid-on"
                            type="date"
                            max={today}
                            value={form.data.paid_on}
                            onChange={(e) =>
                                form.setData('paid_on', e.target.value)
                            }
                            required
                        />
                        <InputError message={errors.paid_on} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="paid-note">
                            {t('Note (optional)')}
                        </Label>
                        <Input
                            id="paid-note"
                            value={form.data.note}
                            maxLength={500}
                            onChange={(e) =>
                                form.setData('note', e.target.value)
                            }
                        />
                        <InputError message={errors.note ?? errors.payment} />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {t('Confirm')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

Payments.layout = {
    breadcrumbs: [{ title: 'Payments calendar', href: payments.index() }],
};
