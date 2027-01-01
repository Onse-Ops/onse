import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Money } from '@/components/money';
import {
    AlertTriangle,
    Banknote,
    CheckCircle2,
    Download,
    FileUp,
    Pencil,
    Plus,
    RefreshCw,
    Send,
    Trash2,
    Undo2,
} from 'lucide-react';
import {
    useEffect,
    useMemo,
    useState,
    type FormEvent,
    type ReactNode,
} from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { HistoryButton } from '@/components/activity/activity-card';
import InputError from '@/components/input-error';
import {
    PayrollProgressNote,
    type PayrollProgress,
} from '@/components/payroll/progress';
import { statusVariant, type PayrollTotal } from '@/components/payroll/status';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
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
import { NativeSelect } from '@/components/ui/native-select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { formatDate, todayLocal, formatMonth } from '@/lib/intl';
import { formatAmount, isZero, signOf, sumDecimals } from '@/lib/money';
import transactions from '@/routes/finance/transactions';
import payroll from '@/routes/payroll';
import { Combobox } from '@/components/ui/combobox';
import { CurrencyPicker } from '@/components/finance/pickers';
import {
    PayoutPlan,
    quote,
    type PlanAccount,
} from '@/components/payroll/payout-plan';
import { convert, settles } from '@/lib/payout-math';

type Line = {
    id: number;
    person: {
        id: number;
        name: string;
        cryptoAddress: string | null;
        cryptoNetwork: string | null;
        iban: string | null;
    };
    engagement: string | null;
    kind: string;
    currency: string;
    computedBase: string;
    base: string;
    baseOverridden: boolean;
    skipped: boolean;
    entryRequired: boolean;
    bonus: string;
    allowance: string;
    deduction: string;
    employerTax: string;
    gross: string;
    net: string;
    settled: string;
    remaining: string;
    payoutMethod: string;
    /** Why the company can't pay this line the way it says (unpaid lines only). */
    payoutProblem: string | null;
    /** Planned (or suggested) paying account, while paying. */
    payFromAccountId: number | null;
    note: string | null;
    calculation: string | null;
    hasInvoice: boolean;
    invoiceName: string | null;
};

type Payment = {
    id: number;
    date: string;
    account: string;
    currency: string;
    entry: { id: number; number: string | null };
    reference: string | null;
    reversed: boolean;
    matched: boolean;
    overpaid: string | null;
    owedBack: string | null;
    overpaidPerson: string | null;
    refunds: {
        id: number;
        date: string;
        amount: string;
        account: string;
        entry: { id: number; number: string | null };
        reversed: boolean;
        matched: boolean;
    }[];
    items: {
        person: string;
        paid: string;
        settled: string;
        lineCurrency: string;
    }[];
};

type MoneyAccountOption = PlanAccount;

/** Opens the payment form filled in for one account and these lines. */
type PayRequest = { accountId: number; lineIds: number[]; key: number };

type Props = {
    run: {
        id: number;
        entity: { id: number; code: string; name: string; currency: string };
        period: string;
        status: string;
        statusLabel: string;
        progress: PayrollProgress;
        accrualEntry: { id: number; number: string | null } | null;
        createdBy: string | null;
        approvedBy: string | null;
        approvedAt: string | null;
        totals: PayrollTotal[];
        combined: {
            currency: string;
            net: string;
            gross: string;
            date: string;
            missing: string[];
        } | null;
        lines: Line[];
        payments: Payment[];
    };
    moneyAccounts: MoneyAccountOption[];
    /** Units of an account currency per unit of a line currency today, "EUR>USDT". */
    payQuotes: Record<string, string | null>;
    lineDecimals: Record<string, number>;
    engagements: { id: number; label: string }[];
    currencies: string[];
    can: { prepare: boolean; approve: boolean; pay: boolean };
};

export default function PayrollShow({
    run,
    moneyAccounts,
    payQuotes,
    lineDecimals,
    engagements,
    currencies,
    can,
}: Props) {
    const { t, locale } = useTrans();
    const [payRequest, setPayRequest] = useState<PayRequest | null>(null);
    const errors = usePage().props.errors as Record<string, string>;
    const draft = run.status === 'draft';
    const post = (url: string) =>
        action.post(url, {}, { preserveScroll: true });

    return (
        <>
            <Head
                title={`${t('Payroll')} ${formatMonth(run.period, locale)}`}
            />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={`${t('Payroll')} ${formatMonth(run.period, locale)} · ${run.entity.code}`}
                    description={run.entity.name}
                    actions={
                        <>
                            <HistoryButton subject={`PayrollRun:${run.id}`} />
                            <Button variant="outline" asChild>
                                <a href={payroll.pdf.url(run.id)} download>
                                    <Download />
                                    {t('Download PDF')}
                                </a>
                            </Button>
                            {draft && can.prepare && (
                                <ConfirmButton
                                    variant="ghost"
                                    title={t('Delete this payroll?')}
                                    description={
                                        run.lines.length === 0
                                            ? t('It has no lines.')
                                            : t(
                                                  'Its :n lines and attached invoices are deleted. Nothing was booked yet.',
                                                  {
                                                      n: String(
                                                          run.lines.length,
                                                      ),
                                                  },
                                              )
                                    }
                                    confirmLabel={t('Delete')}
                                    onConfirm={() =>
                                        action.delete(
                                            payroll.destroy.url(run.id),
                                        )
                                    }
                                >
                                    <Trash2 />
                                    {t('Delete')}
                                </ConfirmButton>
                            )}
                            {draft && can.prepare && (
                                <>
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            post(payroll.regenerate.url(run.id))
                                        }
                                    >
                                        <RefreshCw />
                                        {t('Recalculate')}
                                    </Button>
                                    <Button
                                        onClick={() =>
                                            post(payroll.submit.url(run.id))
                                        }
                                    >
                                        <Send />
                                        {t('Submit for approval')}
                                    </Button>
                                </>
                            )}
                            {run.status === 'submitted' &&
                                (can.prepare || can.approve) && (
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            post(payroll.return.url(run.id))
                                        }
                                    >
                                        <Undo2 />
                                        {t('Back to draft')}
                                    </Button>
                                )}
                            {run.status === 'submitted' && can.approve && (
                                <ConfirmButton
                                    tone="positive"
                                    title={t('Approve this payroll?')}
                                    description={t(
                                        'The accrual is posted to the books on the last day of the month.',
                                    )}
                                    confirmLabel={t('Approve')}
                                    onConfirm={() =>
                                        post(payroll.approve.url(run.id))
                                    }
                                >
                                    <CheckCircle2 />
                                    {t('Approve')}
                                </ConfirmButton>
                            )}
                            {run.status === 'approved' &&
                                can.pay &&
                                moneyAccounts.length > 0 && (
                                    <PayDialog
                                        run={run}
                                        accounts={moneyAccounts}
                                        quotes={payQuotes}
                                        lineDecimals={lineDecimals}
                                        request={payRequest}
                                    />
                                )}
                            {(run.status === 'approved' ||
                                run.status === 'paid') &&
                                can.approve && (
                                    <ConfirmButton
                                        variant="outline"
                                        title={t('Recalculate this payroll?')}
                                        description={t(
                                            'Pay added since approval (for example a second currency) becomes new lines, and unpaid lines are recalculated from the current pay records. A correcting entry is posted; paid lines stay as they are.',
                                        )}
                                        confirmLabel={t('Recalculate')}
                                        onConfirm={() =>
                                            post(
                                                payroll.recalculate.url(run.id),
                                            )
                                        }
                                    >
                                        <RefreshCw />
                                        {t('Recalculate')}
                                    </ConfirmButton>
                                )}
                            {(run.status === 'approved' ||
                                run.status === 'paid') &&
                                can.approve &&
                                run.payments.every((p) => p.reversed) && (
                                    <ConfirmButton
                                        title={t('Reopen this payroll?')}
                                        description={t(
                                            'The accrual is reversed and the payroll goes back to draft.',
                                        )}
                                        confirmLabel={t('Reopen')}
                                        onConfirm={() =>
                                            post(payroll.reopen.url(run.id))
                                        }
                                    >
                                        <Undo2 />
                                        {t('Reopen')}
                                    </ConfirmButton>
                                )}
                        </>
                    }
                />
                <InputError
                    message={
                        errors.run ??
                        errors.items ??
                        errors.period ??
                        errors.entry ??
                        errors.lines ??
                        errors.date ??
                        errors.payment ??
                        errors.invoice
                    }
                />

                <div className="flex flex-wrap items-center gap-3 text-sm">
                    <Badge variant={statusVariant(run.status)}>
                        {run.statusLabel}
                    </Badge>
                    <PayrollProgressNote
                        status={run.status}
                        progress={run.progress}
                    />
                    {run.accrualEntry && (
                        <Link
                            href={transactions.show(run.accrualEntry.id)}
                            className="text-muted-foreground hover:underline"
                        >
                            {t('Accrual :number', {
                                number: run.accrualEntry.number ?? '',
                            })}
                        </Link>
                    )}
                    {run.approvedBy && (
                        <span className="text-muted-foreground">
                            {t('Approved by :name', { name: run.approvedBy })}
                        </span>
                    )}
                </div>

                {run.combined && (
                    <Card>
                        <CardContent className="grid gap-3 pt-6 text-sm">
                            <div>
                                <div className="text-muted-foreground">
                                    {t('Net pay in total')}
                                </div>
                                <div className="text-2xl font-medium tracking-tight tabular-nums">
                                    ≈{' '}
                                    <Money
                                        value={run.combined.net}
                                        currency={run.combined.currency}
                                    />
                                </div>
                                <div className="text-xs text-muted-foreground">
                                    {t('Gross :gross · at the rates of :date', {
                                        gross: formatAmount(
                                            run.combined.gross,
                                            run.combined.currency,
                                            locale,
                                        ),
                                        date: formatDate(
                                            run.combined.date,
                                            locale,
                                        ),
                                    })}
                                    {run.combined.missing.length > 0 &&
                                        ` · ${t('without :currencies (no rate)', { currencies: run.combined.missing.join(', ') })}`}
                                </div>
                            </div>
                            {run.totals.length > 1 ||
                            run.totals[0]?.currency !==
                                run.combined.currency ? (
                                <ul className="grid gap-1 border-t pt-3 text-xs sm:grid-cols-3">
                                    {run.totals.map((x) => (
                                        <li
                                            key={x.currency}
                                            className="flex justify-between gap-2 sm:block"
                                        >
                                            <span className="text-muted-foreground">
                                                {x.currency}
                                            </span>{' '}
                                            <span className="font-medium tabular-nums">
                                                {formatAmount(
                                                    x.net,
                                                    x.currency,
                                                    locale,
                                                )}
                                            </span>
                                            {!isZero(x.employerTax) && (
                                                <span className="text-muted-foreground">
                                                    {' '}
                                                    {t(
                                                        '+ :tax employer taxes',
                                                        {
                                                            tax: formatAmount(
                                                                x.employerTax,
                                                                x.currency,
                                                                locale,
                                                            ),
                                                        },
                                                    )}
                                                </span>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            ) : null}
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader className="flex flex-row items-start justify-between gap-4 max-sm:flex-wrap">
                        <CardTitle>{t('People')}</CardTitle>
                        {draft && can.prepare && engagements.length > 0 && (
                            <AddLineDialog
                                runId={run.id}
                                engagements={engagements}
                                currencies={currencies}
                                defaultCurrency={run.entity.currency}
                            />
                        )}
                    </CardHeader>
                    <CardContent className="overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Person')}</TableHead>
                                    <TableHead className="text-right">
                                        {t('Base pay')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Bonus')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Allowance')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Deductions')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Net pay')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Employer taxes')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Paid')}
                                    </TableHead>
                                    <TableHead className="w-28" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {run.lines.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={9}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            {t(
                                                'Nobody has pay in this month. Add pay on the person’s page, then recalculate.',
                                            )}
                                        </TableCell>
                                    </TableRow>
                                )}
                                {run.lines.map((l) => {
                                    const n = (v: string) =>
                                        isZero(v)
                                            ? '—'
                                            : formatAmount(v, null, locale);

                                    return (
                                        <TableRow key={l.id}>
                                            <TableCell>
                                                <div className="font-medium">
                                                    {l.person.name}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {l.engagement} ·{' '}
                                                    {l.currency} ·{' '}
                                                    {l.kind === 'contractor'
                                                        ? t('Contractor')
                                                        : t('Salary')}
                                                </div>
                                                {l.calculation && (
                                                    <div className="max-w-sm text-xs text-muted-foreground">
                                                        {l.calculation}
                                                    </div>
                                                )}
                                                {l.note && (
                                                    <div className="text-xs italic">
                                                        {l.note}
                                                    </div>
                                                )}
                                                {l.payoutProblem && (
                                                    <div className="flex max-w-sm items-start gap-1 text-xs text-amber-600 dark:text-amber-400">
                                                        <AlertTriangle className="mt-0.5 size-3 shrink-0" />
                                                        {l.payoutProblem}
                                                    </div>
                                                )}
                                                {l.skipped && (
                                                    <Badge
                                                        variant="outline"
                                                        className="mt-1"
                                                    >
                                                        {t(
                                                            'Nothing to enter this month',
                                                        )}
                                                    </Badge>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {n(l.base)}
                                                {l.baseOverridden && (
                                                    <div className="text-xs text-warning">
                                                        {t('was :amount', {
                                                            amount: formatAmount(
                                                                l.computedBase,
                                                                null,
                                                                locale,
                                                            ),
                                                        })}
                                                    </div>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {n(l.bonus)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {n(l.allowance)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {n(l.deduction)}
                                            </TableCell>
                                            <TableCell className="text-right font-medium tabular-nums">
                                                <Money value={l.net} />
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {n(l.employerTax)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {n(l.settled)}
                                            </TableCell>
                                            <TableCell className="text-right whitespace-nowrap">
                                                {draft && can.prepare && (
                                                    <LineDialog line={l} />
                                                )}
                                                {run.status === 'approved' &&
                                                    can.approve &&
                                                    isZero(l.settled) && (
                                                        <LineDialog
                                                            line={l}
                                                            correction
                                                        />
                                                    )}
                                                {(can.prepare ||
                                                    l.hasInvoice) && (
                                                    <InvoiceButton
                                                        line={l}
                                                        canUpload={can.prepare}
                                                    />
                                                )}
                                                {run.status !== 'draft' &&
                                                    run.status !==
                                                        'submitted' && (
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            asChild
                                                            aria-label={t(
                                                                'Payslip',
                                                            )}
                                                        >
                                                            <a
                                                                href={payroll.lines.payslip.url(
                                                                    l.id,
                                                                )}
                                                            >
                                                                <Download />
                                                            </a>
                                                        </Button>
                                                    )}
                                                {draft && can.prepare && (
                                                    <ConfirmButton
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={t('Remove')}
                                                        title={t(
                                                            'Remove :name from this payroll?',
                                                            {
                                                                name: l.person
                                                                    .name,
                                                            },
                                                        )}
                                                        confirmLabel={t(
                                                            'Remove',
                                                        )}
                                                        onConfirm={() =>
                                                            action.delete(
                                                                payroll.lines.destroy.url(
                                                                    l.id,
                                                                ),
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <Trash2 />
                                                    </ConfirmButton>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                {run.status === 'approved' &&
                    can.pay &&
                    moneyAccounts.length > 0 && (
                        <PayoutPlan
                            lines={run.lines}
                            accounts={moneyAccounts}
                            quotes={payQuotes}
                            onPay={(accountId, lineIds) =>
                                setPayRequest({
                                    accountId,
                                    lineIds,
                                    key: Date.now(),
                                })
                            }
                        />
                    )}

                {run.payments.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Payments')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ul className="divide-y text-sm">
                                {run.payments.map((p) => (
                                    <li
                                        key={p.id}
                                        className={`flex flex-wrap items-start justify-between gap-2 py-3 ${p.reversed ? 'text-muted-foreground line-through' : ''}`}
                                    >
                                        <div>
                                            <div className="font-medium">
                                                {formatDate(p.date, locale)} ·{' '}
                                                {p.account}
                                                {p.matched && (
                                                    <Badge
                                                        variant="outline"
                                                        className="ml-2 no-underline"
                                                    >
                                                        {t('Matched on-chain')}
                                                    </Badge>
                                                )}
                                            </div>
                                            <div className="text-xs">
                                                {p.items
                                                    .map(
                                                        (i) =>
                                                            `${i.person}: ${formatAmount(i.paid, p.currency, locale)}${p.currency !== i.lineCurrency ? ` (${formatAmount(i.settled, i.lineCurrency, locale)})` : ''}`,
                                                    )
                                                    .join(' · ')}
                                            </div>
                                            {p.reference && (
                                                <div className="text-xs">
                                                    {p.reference}
                                                </div>
                                            )}
                                            {p.overpaid && !p.reversed && (
                                                <div className="mt-1 text-xs">
                                                    {isZero(p.owedBack)
                                                        ? t(
                                                              ':amount sent too much, paid back by :name.',
                                                              {
                                                                  amount: formatAmount(
                                                                      p.overpaid,
                                                                      p.currency,
                                                                      locale,
                                                                  ),
                                                                  name:
                                                                      p.overpaidPerson ??
                                                                      '',
                                                              },
                                                          )
                                                        : t(
                                                              ':amount sent too much: :name owes back :owed.',
                                                              {
                                                                  amount: formatAmount(
                                                                      p.overpaid,
                                                                      p.currency,
                                                                      locale,
                                                                  ),
                                                                  name:
                                                                      p.overpaidPerson ??
                                                                      '',
                                                                  owed: formatAmount(
                                                                      p.owedBack ??
                                                                          '0',
                                                                      p.currency,
                                                                      locale,
                                                                  ),
                                                              },
                                                          )}
                                                </div>
                                            )}
                                            {p.refunds.map((r) => (
                                                <div
                                                    key={r.id}
                                                    className={`mt-1 flex flex-wrap items-center gap-2 text-xs ${r.reversed ? 'text-muted-foreground line-through' : ''}`}
                                                >
                                                    <span>
                                                        {t(
                                                            'Refund :date · :account · :amount',
                                                            {
                                                                date: formatDate(
                                                                    r.date,
                                                                    locale,
                                                                ),
                                                                account:
                                                                    r.account,
                                                                amount: formatAmount(
                                                                    r.amount,
                                                                    p.currency,
                                                                    locale,
                                                                ),
                                                            },
                                                        )}
                                                    </span>
                                                    <Link
                                                        href={transactions.show(
                                                            r.entry.id,
                                                        )}
                                                        className="hover:underline"
                                                    >
                                                        {r.entry.number}
                                                    </Link>
                                                    {!r.reversed && can.pay && (
                                                        <ConfirmButton
                                                            variant="ghost"
                                                            size="sm"
                                                            title={t(
                                                                'Reverse this refund?',
                                                            )}
                                                            description={t(
                                                                'A reversing entry is posted; a matched transfer goes back to the wallet inbox.',
                                                            )}
                                                            confirmLabel={t(
                                                                'Reverse',
                                                            )}
                                                            onConfirm={() =>
                                                                post(
                                                                    payroll.refunds.reverse.url(
                                                                        r.id,
                                                                    ),
                                                                )
                                                            }
                                                        >
                                                            {t('Reverse')}
                                                        </ConfirmButton>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <Link
                                                href={transactions.show(
                                                    p.entry.id,
                                                )}
                                                className="text-xs hover:underline"
                                            >
                                                {p.entry.number}
                                            </Link>
                                            {!p.reversed &&
                                                can.pay &&
                                                !isZero(p.owedBack) && (
                                                    <RefundDialog
                                                        payment={p}
                                                        runId={run.id}
                                                        entityCurrency={
                                                            run.entity.currency
                                                        }
                                                        accounts={moneyAccounts.filter(
                                                            (a) =>
                                                                a.currency ===
                                                                p.currency,
                                                        )}
                                                    />
                                                )}
                                            {!p.reversed && can.pay && (
                                                <ConfirmButton
                                                    variant="ghost"
                                                    size="sm"
                                                    title={t(
                                                        'Reverse this payment?',
                                                    )}
                                                    description={t(
                                                        'A reversing entry is posted; a matched transfer goes back to the wallet inbox.',
                                                    )}
                                                    confirmLabel={t('Reverse')}
                                                    onConfirm={() =>
                                                        post(
                                                            payroll.payments.reverse.url(
                                                                p.id,
                                                            ),
                                                        )
                                                    }
                                                >
                                                    {t('Reverse')}
                                                </ConfirmButton>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}
            </div>
        </>
    );
}

function LineDialog({
    line,
    correction = false,
}: {
    line: Line;
    /** An approved, unpaid line: saving posts a correcting entry. */
    correction?: boolean;
}) {
    const { t, locale } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        base: line.baseOverridden ? line.base : '',
        bonus: isZero(line.bonus) ? '' : line.bonus,
        allowance: isZero(line.allowance) ? '' : line.allowance,
        deduction: isZero(line.deduction) ? '' : line.deduction,
        employer_tax: isZero(line.employerTax) ? '' : line.employerTax,
        note: line.note ?? '',
        skipped: line.skipped,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const url = correction
            ? payroll.lines.correct.url(line.id)
            : payroll.lines.update.url(line.id);
        form.put(url, {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    aria-label={correction ? t('Correct') : t('Edit')}
                    title={correction ? t('Correct') : t('Edit')}
                >
                    <Pencil />
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{line.person.name}</DialogTitle>
                        <DialogDescription>
                            {correction &&
                                `${t(
                                    'This payroll is approved and nothing is paid on this line yet. Saving recalculates it from the current pay records and posts a correcting entry for this line only.',
                                )} `}
                            {t(
                                'Amounts in :currency. Leave the base empty to use the calculated :amount.',
                                {
                                    currency: line.currency,
                                    amount: formatAmount(
                                        line.computedBase,
                                        null,
                                        locale,
                                    ),
                                },
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Amount
                            id="base"
                            label={t('Base pay')}
                            value={form.data.base}
                            placeholder={line.computedBase}
                            onChange={(v) => form.setData('base', v)}
                            error={form.errors.base}
                        />
                        <Amount
                            id="bonus"
                            label={t('Bonus')}
                            value={form.data.bonus}
                            onChange={(v) => form.setData('bonus', v)}
                            error={form.errors.bonus}
                        />
                        <Amount
                            id="allowance"
                            label={t('Allowance')}
                            value={form.data.allowance}
                            onChange={(v) => form.setData('allowance', v)}
                            error={form.errors.allowance}
                        />
                        <Amount
                            id="deduction"
                            label={t('Deductions (withheld)')}
                            value={form.data.deduction}
                            onChange={(v) => form.setData('deduction', v)}
                            error={form.errors.deduction}
                        />
                        <Amount
                            id="employer_tax"
                            label={t('Employer taxes')}
                            value={form.data.employer_tax}
                            onChange={(v) => form.setData('employer_tax', v)}
                            error={form.errors.employer_tax}
                        />
                    </div>
                    {!correction && (line.entryRequired || line.skipped) && (
                        <div className="flex items-start gap-2">
                            <Checkbox
                                id="skipped"
                                checked={form.data.skipped}
                                onCheckedChange={(v) =>
                                    form.setData('skipped', v === true)
                                }
                            />
                            <Label
                                htmlFor="skipped"
                                className="grid gap-1 font-normal"
                            >
                                <span className="font-medium">
                                    {t('Nothing to enter this month')}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {t(
                                        'No hours, days or deliverables to pay this month. The line stays when the payroll is recalculated.',
                                    )}
                                </span>
                            </Label>
                        </div>
                    )}
                    <div className="grid gap-2">
                        <Label htmlFor="note">{t('Note')}</Label>
                        <Textarea
                            id="note"
                            rows={2}
                            value={form.data.note}
                            onChange={(e) =>
                                form.setData('note', e.target.value)
                            }
                        />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function AddLineDialog({
    runId,
    engagements,
    currencies,
    defaultCurrency,
}: {
    runId: number;
    engagements: { id: number; label: string }[];
    currencies: string[];
    defaultCurrency: string;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        engagement_id: String(engagements[0]?.id ?? ''),
        currency_code: defaultCurrency,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(payroll.lines.store.url(runId), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    <Plus />
                    {t('Add person')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Add person')}</DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="engagement_id">{t('Engagement')}</Label>
                        <Combobox
                            id="engagement_id"
                            value={
                                form.data.engagement_id == null
                                    ? ''
                                    : String(form.data.engagement_id)
                            }
                            onChange={(v) => form.setData('engagement_id', v)}
                            options={engagements.map((e) => ({
                                value: String(e.id),
                                label: e.label,
                            }))}
                        />
                        <InputError message={form.errors.engagement_id} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="currency_code">{t('Currency')}</Label>
                        <CurrencyPicker
                            id="currency_code"
                            currencies={currencies}
                            value={form.data.currency_code}
                            onChange={(v) => form.setData('currency_code', v)}
                        />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {t('Add')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function InvoiceButton({
    line,
    canUpload,
}: {
    line: Line;
    canUpload: boolean;
}) {
    const { t } = useTrans();

    if (line.hasInvoice) {
        return (
            <Button
                variant="ghost"
                size="icon"
                asChild
                aria-label={t('Invoice: :name', {
                    name: line.invoiceName ?? '',
                })}
                title={line.invoiceName ?? ''}
            >
                <a href={payroll.lines.invoice.show.url(line.id)}>
                    <FileUp />
                </a>
            </Button>
        );
    }
    if (!canUpload || line.kind !== 'contractor') {
        return null;
    }

    return (
        <label
            className="inline-flex size-9 cursor-pointer items-center justify-center rounded-md text-muted-foreground hover:bg-accent"
            title={t('Attach invoice')}
        >
            <FileUp className="size-4" />
            <input
                type="file"
                className="sr-only"
                accept="application/pdf,image/png,image/jpeg"
                aria-label={t('Attach invoice')}
                onChange={(e) => {
                    const file = e.target.files?.[0];
                    if (file) {
                        action.post(
                            payroll.lines.invoice.store.url(line.id),
                            { invoice: file },
                            { forceFormData: true, preserveScroll: true },
                        );
                    }
                }}
            />
        </label>
    );
}

/** Same address? (case-insensitive for EVM, exact for TRON — as the server.) */
function sameAddress(a: string | null, b: string): boolean {
    if (!a) {
        return false;
    }
    return a.startsWith('0x') || b.startsWith('0x')
        ? a.toLowerCase() === b.toLowerCase()
        : a === b;
}

type Candidate = {
    id: number;
    date: string;
    /** The day it is booked on. */
    day: string;
    amount: string;
    currency: string;
    to: string;
    from: string;
    txHash: string;
    knownPayee: boolean;
};

function PayDialog({
    run,
    accounts,
    quotes,
    lineDecimals,
    request,
}: {
    run: Props['run'];
    accounts: MoneyAccountOption[];
    quotes: Record<string, string | null>;
    lineDecimals: Record<string, number>;
    request: PayRequest | null;
}) {
    const { t, locale } = useTrans();
    const [open, setOpen] = useState(false);
    const open_lines = run.lines.filter((l) => !isZero(l.remaining));
    const [selected, setSelected] = useState<
        Record<number, { paid: string; settled: string } | undefined>
    >({});
    const form = useForm({
        money_account_id: String(accounts[0]?.id ?? ''),
        date: todayLocal(),
        rate: '',
        reference: '',
        wallet_transaction_id: '',
        owed_back: true,
        other_address: false,
    });
    const account = accounts.find(
        (a) => String(a.id) === form.data.money_account_id,
    );
    const [candidates, setCandidates] = useState<Candidate[]>([]);
    const errors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (!open || !account?.crypto) {
            setCandidates([]);
            return;
        }
        fetch(
            payroll.candidates.url(run.id, {
                query: { money_account_id: account.id },
            }),
            { headers: { Accept: 'application/json' } },
        )
            .then((r) => (r.ok ? r.json() : []))
            .then(setCandidates)
            .catch(() => setCandidates([]));
    }, [open, account?.id, account?.crypto, run.id]);

    // Owed in the line's currency, paid in the account's: today's rate
    // suggests the amount, and what was paid decides how much it settles.
    const rateFor = (l: Line, a = account) =>
        a ? quote(quotes, l.currency, a.currency) : null;
    const suggested = (l: Line, a = account) =>
        a
            ? a.currency === l.currency
                ? l.remaining
                : (convert(l.remaining, rateFor(l, a), a.sendDecimals) ?? '')
            : '';
    const settledFor = (l: Line, paid: string, fallback: string) =>
        account && account.currency !== l.currency
            ? (settles(
                  paid,
                  l.remaining,
                  rateFor(l),
                  account.sendDecimals,
                  lineDecimals[l.currency] ?? 2,
              ) ?? fallback)
            : paid;

    const toggle = (l: Line, on: boolean) =>
        setSelected((s) => ({
            ...s,
            [l.id]: on
                ? { paid: suggested(l), settled: l.remaining }
                : undefined,
        }));

    // From the payout plan: this account, these people, amounts filled in.
    useEffect(() => {
        if (!request) {
            return;
        }
        const a = accounts.find((x) => x.id === request.accountId);
        form.setData((d) => ({
            ...d,
            money_account_id: String(request.accountId),
            wallet_transaction_id: '',
            other_address: false,
        }));
        setSelected(
            Object.fromEntries(
                open_lines
                    .filter((l) => request.lineIds.includes(l.id))
                    .map((l) => [
                        l.id,
                        { paid: suggested(l, a), settled: l.remaining },
                    ]),
            ),
        );
        setOpen(true);
        // Only when a new request comes in.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [request?.key]);

    const items = useMemo(
        () =>
            Object.entries(selected)
                // Only lines still owed (a payment elsewhere may have closed one).
                .filter(
                    ([id, v]) =>
                        v && open_lines.some((l) => l.id === Number(id)),
                )
                .map(([id, v]) => ({
                    line_id: Number(id),
                    paid: v!.paid,
                    settled: v!.settled,
                })),
        [selected, open_lines],
    );

    // A transfer bigger than the payment: the rest is owed back (one person only).
    const tx = candidates.find(
        (c) => String(c.id) === form.data.wallet_transaction_id,
    );
    const excess = tx
        ? sumDecimals([
              tx.amount,
              `-${sumDecimals(items.map((i) => i.paid || '0'))}`,
          ])
        : '0';
    const overpaid = !!tx && items.length > 0 && signOf(excess) > 0;
    // People ticked whose approved address isn't where the transfer went.
    const elsewhere = tx
        ? items
              .map((i) => open_lines.find((l) => l.id === i.line_id))
              .filter(
                  (l): l is Line =>
                      !!l && !sameAddress(l.person.cryptoAddress, tx.to),
              )
        : [];
    const overpaidPerson =
        items.length === 1
            ? open_lines.find((l) => l.id === items[0].line_id)?.person.name
            : undefined;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            rate: d.rate || null,
            wallet_transaction_id: d.wallet_transaction_id || null,
            owed_back: overpaid && d.owed_back,
            other_address: elsewhere.length > 0 && d.other_address,
            items,
        }));
        form.post(payroll.pay.url(run.id), {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                setSelected({});
            },
        });
    };

    const differentCurrency = open_lines.some(
        (l) => selected[l.id] && account && l.currency !== account.currency,
    );

    return (
        <Dialog
            open={open}
            onOpenChange={(o) => {
                // Start fresh each time: amounts owed may have changed.
                if (o) {
                    setSelected({});
                }
                setOpen(o);
            }}
        >
            <DialogTrigger asChild>
                <Button>
                    <Banknote />
                    {t('Record payment')}
                </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-2xl">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Record payment')}</DialogTitle>
                        <DialogDescription>
                            {t(
                                'One payment from one account; pick everyone it covers. Partial amounts are fine.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <Field
                        id="pay-account"
                        label={t('Paid from')}
                        error={errors.money_account_id}
                    >
                        <Combobox
                            id="pay-account"
                            value={
                                form.data.money_account_id == null
                                    ? ''
                                    : String(form.data.money_account_id)
                            }
                            onChange={(v) => {
                                form.setData((d) => ({
                                    ...d,
                                    money_account_id: v,
                                    wallet_transaction_id: '',
                                }));
                                setSelected({});
                            }}
                            options={accounts.map((a) => ({
                                value: String(a.id),
                                label: a.name,
                                hint: a.currency,
                            }))}
                        />
                    </Field>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            id="pay-date"
                            label={t('Date')}
                            error={errors.date}
                        >
                            <Input
                                id="pay-date"
                                type="date"
                                value={form.data.date}
                                onChange={(e) =>
                                    form.setData('date', e.target.value)
                                }
                                // A matched transfer sets the date: the day it happened.
                                readOnly={!!form.data.wallet_transaction_id}
                                required
                            />
                            {!!form.data.wallet_transaction_id && (
                                <p className="text-xs text-muted-foreground">
                                    {t('The date of the matched transfer.')}
                                </p>
                            )}
                        </Field>
                        <Field id="pay-ref" label={t('Reference')}>
                            <Input
                                id="pay-ref"
                                value={form.data.reference}
                                onChange={(e) =>
                                    form.setData('reference', e.target.value)
                                }
                            />
                        </Field>
                    </div>

                    <div className="max-h-72 space-y-2 overflow-y-auto">
                        {open_lines.map((l) => {
                            const s = selected[l.id];
                            const sameCurrency =
                                account?.currency === l.currency;

                            return (
                                <div
                                    key={l.id}
                                    className="grid items-center gap-2 rounded-md border p-2 sm:grid-cols-[1fr_9rem_9rem]"
                                >
                                    <label className="flex items-center gap-2 text-sm">
                                        <Checkbox
                                            checked={!!s}
                                            onCheckedChange={(v) =>
                                                toggle(l, v === true)
                                            }
                                        />
                                        <span>
                                            {l.person.name}
                                            <span className="block text-xs text-muted-foreground">
                                                {t(':amount owed', {
                                                    amount: formatAmount(
                                                        l.remaining,
                                                        l.currency,
                                                        locale,
                                                    ),
                                                })}
                                            </span>
                                            {account &&
                                                !sameCurrency &&
                                                rateFor(l) && (
                                                    <span className="block text-xs text-muted-foreground">
                                                        {t(
                                                            '1 :from = :rate :to today',
                                                            {
                                                                from: l.currency,
                                                                rate: formatAmount(
                                                                    rateFor(l),
                                                                    null,
                                                                    locale,
                                                                    {
                                                                        maxDecimals: 6,
                                                                    },
                                                                ),
                                                                to: account.currency,
                                                            },
                                                        )}
                                                    </span>
                                                )}
                                        </span>
                                    </label>
                                    {s && (
                                        <>
                                            <label className="grid gap-1 text-xs text-muted-foreground">
                                                {t('Paid (:currency)', {
                                                    currency:
                                                        account?.currency ?? '',
                                                })}
                                                <Input
                                                    inputMode="decimal"
                                                    placeholder={
                                                        account?.currency
                                                    }
                                                    value={s.paid}
                                                    onChange={(e) =>
                                                        setSelected((x) => ({
                                                            ...x,
                                                            [l.id]: {
                                                                ...s,
                                                                paid: e.target
                                                                    .value,
                                                                settled:
                                                                    settledFor(
                                                                        l,
                                                                        e.target
                                                                            .value,
                                                                        s.settled,
                                                                    ),
                                                            },
                                                        }))
                                                    }
                                                />
                                            </label>
                                            {!sameCurrency ? (
                                                <label className="grid gap-1 text-xs text-muted-foreground">
                                                    {t('Settles (:currency)', {
                                                        currency: l.currency,
                                                    })}
                                                    <Input
                                                        inputMode="decimal"
                                                        placeholder={l.currency}
                                                        value={s.settled}
                                                        onChange={(e) =>
                                                            setSelected(
                                                                (x) => ({
                                                                    ...x,
                                                                    [l.id]: {
                                                                        ...s,
                                                                        settled:
                                                                            e
                                                                                .target
                                                                                .value,
                                                                    },
                                                                }),
                                                            )
                                                        }
                                                    />
                                                </label>
                                            ) : (
                                                <span />
                                            )}
                                        </>
                                    )}
                                </div>
                            );
                        })}
                        <InputError
                            message={
                                Object.entries(errors).find(([k]) =>
                                    k.startsWith('items'),
                                )?.[1]
                            }
                        />
                    </div>

                    {account && account.currency !== run.entity.currency && (
                        <Field
                            id="pay-rate"
                            label={t('Rate: 1 :from in :to (optional)', {
                                from: account.currency,
                                to: run.entity.currency,
                            })}
                            error={errors.rate}
                        >
                            <Input
                                id="pay-rate"
                                inputMode="decimal"
                                value={form.data.rate}
                                onChange={(e) =>
                                    form.setData('rate', e.target.value)
                                }
                                placeholder={t('Stored rate of the day')}
                            />
                        </Field>
                    )}
                    {differentCurrency && (
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'Paid and settled amounts can differ; the difference is booked as an exchange gain or loss.',
                            )}
                        </p>
                    )}

                    {account?.crypto && (
                        <Field
                            id="pay-tx"
                            label={t('Match an on-chain transfer (optional)')}
                            error={errors.wallet_transaction_id}
                        >
                            <NativeSelect
                                id="pay-tx"
                                value={form.data.wallet_transaction_id}
                                onChange={(e) => {
                                    form.setData(
                                        'wallet_transaction_id',
                                        e.target.value,
                                    );
                                    // One person ticked: the transfer is what they were paid.
                                    const tx = candidates.find(
                                        (c) => String(c.id) === e.target.value,
                                    );
                                    // The payment is booked on the transfer's day.
                                    if (tx) {
                                        form.setData('date', tx.day);
                                    }
                                    const ticked = Object.entries(
                                        selected,
                                    ).filter(([, v]) => v);
                                    if (tx && ticked.length === 1) {
                                        const [id, v] = ticked[0];
                                        const line = open_lines.find(
                                            (l) => l.id === Number(id),
                                        );
                                        const same =
                                            line?.currency ===
                                            account?.currency;
                                        // Never more than owed: a bigger transfer offers "owed back".
                                        const paid =
                                            same &&
                                            line &&
                                            signOf(
                                                sumDecimals([
                                                    tx.amount,
                                                    `-${line.remaining}`,
                                                ]),
                                            ) > 0
                                                ? line.remaining
                                                : tx.amount;
                                        setSelected((x) => ({
                                            ...x,
                                            [id]: {
                                                paid,
                                                // Another currency: settles what the transfer is worth.
                                                settled: line
                                                    ? settledFor(
                                                          line,
                                                          paid,
                                                          v!.settled,
                                                      )
                                                    : v!.settled,
                                            },
                                        }));
                                    }
                                }}
                            >
                                <option value="">{t('Do not match')}</option>
                                {candidates.map((c) => (
                                    // <option> may only hold text: a component here crashes the page.
                                    <option key={c.id} value={c.id}>
                                        {`${formatDate(c.date, locale)} · ${formatAmount(c.amount, c.currency, locale)} → ${c.to.slice(0, 8)}…${c.knownPayee ? ` ✓ ${t('payee')}` : ''}`}
                                    </option>
                                ))}
                            </NativeSelect>
                        </Field>
                    )}
                    {tx && elsewhere.length > 0 && (
                        <div className="space-y-1">
                            <label className="flex items-start gap-2 rounded-md border border-warning/50 p-3 text-sm">
                                <Checkbox
                                    checked={form.data.other_address}
                                    onCheckedChange={(v) =>
                                        form.setData(
                                            'other_address',
                                            v === true,
                                        )
                                    }
                                />
                                <span>
                                    <span className="flex items-center gap-1.5 font-medium">
                                        <AlertTriangle className="size-4 shrink-0 text-warning" />
                                        {t(
                                            'This transfer did not go to the approved address of :names',
                                            {
                                                names: elsewhere
                                                    .map((l) => l.person.name)
                                                    .join(', '),
                                            },
                                        )}
                                    </span>
                                    <span className="block font-mono text-xs break-all text-muted-foreground">
                                        {`→ ${tx.to}`}
                                    </span>
                                    <span className="block text-xs text-muted-foreground">
                                        {t(
                                            'Tick to confirm you paid this address on purpose. It is recorded in the activity log.',
                                        )}
                                    </span>
                                </span>
                            </label>
                            <InputError message={errors.other_address} />
                        </div>
                    )}
                    {overpaid &&
                        tx &&
                        (overpaidPerson ? (
                            <label className="flex items-start gap-2 rounded-md border p-3 text-sm">
                                <Checkbox
                                    checked={form.data.owed_back}
                                    onCheckedChange={(v) =>
                                        form.setData('owed_back', v === true)
                                    }
                                />
                                <span>
                                    {t(
                                        'Book the extra :amount as owed back by :name',
                                        {
                                            amount: formatAmount(
                                                excess,
                                                tx.currency,
                                                locale,
                                            ),
                                            name: overpaidPerson,
                                        },
                                    )}
                                    <span className="block text-xs text-muted-foreground">
                                        {t(
                                            'The transfer was more than this payment. Record their refund on the payment later.',
                                        )}
                                    </span>
                                </span>
                            </label>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'The transfer is :amount more than this payment. Pay one person to book the rest as owed back.',
                                    {
                                        amount: formatAmount(
                                            excess,
                                            tx.currency,
                                            locale,
                                        ),
                                    },
                                )}
                            </p>
                        ))}

                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={form.processing || items.length === 0}
                        >
                            {t('Record payment')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RefundDialog({
    payment,
    runId,
    entityCurrency,
    accounts,
}: {
    payment: Payment;
    runId: number;
    entityCurrency: string;
    accounts: MoneyAccountOption[];
}) {
    const { t, locale } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        money_account_id: String(accounts[0]?.id ?? ''),
        date: todayLocal(),
        amount: payment.owedBack ?? '',
        rate: '',
        wallet_transaction_id: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const account = accounts.find(
        (a) => String(a.id) === form.data.money_account_id,
    );
    const [candidates, setCandidates] = useState<Candidate[]>([]);

    useEffect(() => {
        if (!open || !account?.crypto) {
            setCandidates([]);
            return;
        }
        fetch(
            payroll.candidates.url(runId, {
                query: { money_account_id: account.id, direction: 'in' },
            }),
            { headers: { Accept: 'application/json' } },
        )
            .then((r) => (r.ok ? r.json() : []))
            .then(setCandidates)
            .catch(() => setCandidates([]));
    }, [open, account?.id, account?.crypto, runId]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            rate: d.rate || null,
            amount: d.amount || null,
            wallet_transaction_id: d.wallet_transaction_id || null,
        }));
        form.post(payroll.payments.refund.url(payment.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    {t('Record refund')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Record refund')}</DialogTitle>
                        <DialogDescription>
                            {t(':name owes back :amount.', {
                                name: payment.overpaidPerson ?? '',
                                amount: formatAmount(
                                    payment.owedBack ?? '0',
                                    payment.currency,
                                    locale,
                                ),
                            })}
                        </DialogDescription>
                    </DialogHeader>
                    {accounts.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'Add a :currency account to receive the refund.',
                                {
                                    currency: payment.currency,
                                },
                            )}
                        </p>
                    ) : (
                        <Field
                            id="refund-account"
                            label={t('Received in')}
                            error={errors.money_account_id}
                        >
                            <Combobox
                                id="refund-account"
                                value={form.data.money_account_id}
                                onChange={(v) =>
                                    form.setData((d) => ({
                                        ...d,
                                        money_account_id: v,
                                        wallet_transaction_id: '',
                                    }))
                                }
                                options={accounts.map((a) => ({
                                    value: String(a.id),
                                    label: a.name,
                                    hint: a.currency,
                                }))}
                            />
                        </Field>
                    )}
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            id="refund-date"
                            label={t('Date')}
                            error={errors.date}
                        >
                            <Input
                                id="refund-date"
                                type="date"
                                value={form.data.date}
                                onChange={(e) =>
                                    form.setData('date', e.target.value)
                                }
                                // A matched transfer sets the date: the day it happened.
                                readOnly={!!form.data.wallet_transaction_id}
                                required
                            />
                            {!!form.data.wallet_transaction_id && (
                                <p className="text-xs text-muted-foreground">
                                    {t('The date of the matched transfer.')}
                                </p>
                            )}
                        </Field>
                        <Amount
                            id="refund-amount"
                            label={t('Amount (:currency)', {
                                currency: payment.currency,
                            })}
                            value={form.data.amount}
                            onChange={(v) => form.setData('amount', v)}
                            error={errors.amount ?? errors.payment}
                        />
                    </div>
                    {account?.crypto && (
                        <Field
                            id="refund-tx"
                            label={t('Match an on-chain transfer (optional)')}
                            error={errors.wallet_transaction_id}
                        >
                            <NativeSelect
                                id="refund-tx"
                                value={form.data.wallet_transaction_id}
                                onChange={(e) => {
                                    const tx = candidates.find(
                                        (c) => String(c.id) === e.target.value,
                                    );
                                    form.setData((d) => ({
                                        ...d,
                                        wallet_transaction_id: e.target.value,
                                        amount: tx ? tx.amount : d.amount,
                                        date: tx ? tx.day : d.date,
                                    }));
                                }}
                            >
                                <option value="">{t('Do not match')}</option>
                                {candidates.map((c) => (
                                    // <option> may only hold text: a component here crashes the page.
                                    <option key={c.id} value={c.id}>
                                        {`${formatDate(c.date, locale)} · ${formatAmount(c.amount, c.currency, locale)} ← ${c.from.slice(0, 8)}…${c.knownPayee ? ` ✓ ${t('payee')}` : ''}`}
                                    </option>
                                ))}
                            </NativeSelect>
                        </Field>
                    )}
                    {form.data.wallet_transaction_id &&
                        signOf(
                            sumDecimals([
                                form.data.amount,
                                `-${payment.owedBack ?? '0'}`,
                            ]),
                        ) > 0 && (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'The transfer is :extra more than owed; the extra is booked as other income.',
                                    {
                                        extra: formatAmount(
                                            sumDecimals([
                                                form.data.amount,
                                                `-${payment.owedBack ?? '0'}`,
                                            ]),
                                            payment.currency,
                                            locale,
                                        ),
                                    },
                                )}
                            </p>
                        )}
                    {account && account.currency !== entityCurrency && (
                        <Field
                            id="refund-rate"
                            label={t('Rate: 1 :from in :to (optional)', {
                                from: account.currency,
                                to: entityCurrency,
                            })}
                            error={errors.rate}
                        >
                            <Input
                                id="refund-rate"
                                inputMode="decimal"
                                value={form.data.rate}
                                onChange={(e) =>
                                    form.setData('rate', e.target.value)
                                }
                                placeholder={t('Stored rate of the day')}
                            />
                        </Field>
                    )}
                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={form.processing || accounts.length === 0}
                        >
                            {t('Record refund')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function Amount({
    id,
    label,
    value,
    onChange,
    error,
    placeholder,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (v: string) => void;
    error?: string;
    placeholder?: string;
}) {
    return (
        <Field id={id} label={label} error={error}>
            <Input
                id={id}
                inputMode="decimal"
                value={value}
                placeholder={placeholder ?? '0'}
                onChange={(e) => onChange(e.target.value)}
            />
        </Field>
    );
}

function Field({
    id,
    label,
    error,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}

PayrollShow.layout = {
    breadcrumbs: [{ title: 'Payroll', href: payroll.index() }],
};
