import { Link, useForm } from '@inertiajs/react';
import { AlertTriangle, Check, Undo2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { AmountInput } from '@/components/finance/pickers';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import payments from '@/routes/finance/payments';

type Suggestion = {
    kind: 'bank' | 'wallet';
    id: number;
    date: string;
    amount: string;
    currency: string;
    text: string;
};

/** One row of App\Commitments\PaymentCalendar. */
export type Payment = {
    key: string;
    /** Null for an open invoice or bill: it is answered on its own page. */
    id: number | null;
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
    /** Found in the bank or wallet data, not only said by a person. */
    seen: boolean;
    /** No url while invoicing is off. */
    invoice: { number: string | null; url: string | null } | null;
    entryUrl: string | null;
    /** Lines that could be it (for those who may book them). */
    suggestions: Suggestion[];
    canRecord: boolean;
    /** The amount to record, when it is in the account's currency. */
    recordAmount: string | null;
    accountCurrency: string | null;
};

const VARIANT = {
    upcoming: 'muted',
    due: 'info',
    unconfirmed: 'outline',
    overdue: 'warning',
    at_risk: 'negative',
    paid: 'positive',
    skipped: 'muted',
} as const;

export function PaymentTable({
    rows,
    today,
    open = null,
}: {
    rows: Payment[];
    today: string;
    /** The payment whose dialog opens at once. */
    open?: number | null;
}) {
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
                if (p.suggestions.length > 0) {
                    return `${t('Their grace days are over.')} ${t('Is it one of these?')}`;
                }

                return covered
                    ? t('No payment that fits, and their grace days are over.')
                    : `${t('Their grace days are over.')} ${data}`;
            case 'overdue':
                if (p.id === null) {
                    return null;
                }
                if (p.suggestions.length > 0) {
                    return t('Is it one of these?');
                }

                return t(
                    'The data covers this date and has no payment that fits.',
                );
            case 'unconfirmed':
                return covered
                    ? t('Not confirmed yet; still within the days we wait.')
                    : data;
            case 'paid':
                return [
                    p.seen && t('Seen in the data'),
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
            <Table phone="lines">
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
                        <TableRow key={p.key}>
                            <TableCell
                                phone="group"
                                className="align-top whitespace-nowrap"
                            >
                                {/* The day once, for all its payments. */}
                                {rows[i - 1]?.dueOn !== p.dueOn &&
                                    formatDate(p.dueOn, locale)}
                            </TableCell>
                            <TableCell phone="title">
                                <div className="font-medium">
                                    {p.name}
                                    {p.invoice && !p.invoice.url && (
                                        <span className="ms-2 text-xs font-normal text-muted-foreground">
                                            {p.invoice.number ?? t('Draft')}
                                        </span>
                                    )}
                                    {(p.invoice
                                        ? p.invoice.url
                                        : p.entryUrl) && (
                                        <Link
                                            href={p.invoice?.url ?? p.entryUrl!}
                                            className="ms-2 text-xs font-normal text-muted-foreground hover:underline"
                                        >
                                            {p.invoice
                                                ? (p.invoice.number ??
                                                  t('Draft'))
                                                : t('Transaction')}
                                        </Link>
                                    )}
                                </div>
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
                            <TableCell
                                phone="amount"
                                className="text-right whitespace-nowrap tabular-nums"
                            >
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
                            <TableCell phone="detail">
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
                            <TableCell phone="status">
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
                                {p.suggestions.map((s) => (
                                    <div
                                        key={`${s.kind}-${s.id}`}
                                        className="mt-1 flex max-w-80 items-center justify-between gap-2 rounded-md border px-2 py-1 text-xs"
                                    >
                                        <span className="min-w-0">
                                            <span className="whitespace-nowrap">
                                                {formatDate(s.date, locale)}{' '}
                                                {formatAmount(
                                                    s.amount,
                                                    s.currency,
                                                    locale,
                                                    { signed: true },
                                                )}
                                            </span>
                                            <span
                                                className="block truncate text-muted-foreground"
                                                title={s.text}
                                            >
                                                {s.text}
                                            </span>
                                        </span>
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                action.put(
                                                    payments.match.url(p.id!),
                                                    { kind: s.kind, id: s.id },
                                                )
                                            }
                                        >
                                            {t('It’s this one')}
                                        </Button>
                                    </div>
                                ))}
                            </TableCell>
                            <TableCell
                                phone="actions"
                                className="text-right whitespace-nowrap"
                            >
                                {p.canResolve &&
                                    p.id !== null &&
                                    (p.state === 'paid' ||
                                    p.state === 'skipped' ? (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                action.put(
                                                    payments.reopen.url(p.id!),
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
                                                initiallyOpen={p.id === open}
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
                                                        payments.skip.url(
                                                            p.id!,
                                                        ),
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
    initiallyOpen,
}: {
    payment: Payment;
    today: string;
    initiallyOpen: boolean;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(initiallyOpen);
    const income = p.type === 'income';
    const form = useForm({
        paid_on: p.dueOn < today ? p.dueOn : today,
        note: '',
        record: false,
        record_amount: p.recordAmount ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform(({ record, ...d }) => ({
            ...d,
            record_amount: record ? d.record_amount : null,
        }));
        form.put(payments.paid.url(p.id!), {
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
                                'Confirms the payment. When its bank line or transfer arrives, Onse links the two.',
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
                    {p.canRecord && (
                        <div className="grid gap-2">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.record}
                                    onCheckedChange={(v) =>
                                        form.setData('record', v === true)
                                    }
                                />
                                {t(
                                    'Record the transaction too (when no import will bring it)',
                                )}
                            </label>
                            {form.data.record && (
                                <AmountInput
                                    aria-label={t('Amount')}
                                    currency={p.accountCurrency ?? ''}
                                    value={form.data.record_amount}
                                    onChange={(v) =>
                                        form.setData('record_amount', v)
                                    }
                                    required
                                />
                            )}
                            <InputError message={errors.record_amount} />
                        </div>
                    )}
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
