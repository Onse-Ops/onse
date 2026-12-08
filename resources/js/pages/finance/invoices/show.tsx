import { Head, Link, useForm } from '@inertiajs/react';
import {
    Ban,
    CreditCard,
    Download,
    FileCheck2,
    Mail,
    Pencil,
    Trash2,
} from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { MoneyAccountPicker } from '@/components/finance/pickers';
import InputError from '@/components/input-error';
import { InvoiceStatus } from '@/components/invoices/invoice-status';
import { Money } from '@/components/money';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { countryName, formatDate } from '@/lib/intl';
import { isZero } from '@/lib/money';
import invoices from '@/routes/finance/invoices';
import transactions from '@/routes/finance/transactions';

type Party = Record<string, string | null | undefined>;
type Doc = {
    title: string;
    number: string | null;
    draft: boolean;
    reference: string | null;
    creditOf: string | null;
    issueDate: string;
    dueDate: string | null;
    supplyDate: string | null;
    currency: string;
    seller: Party;
    buyer: Party;
    lines: {
        description: string;
        quantity: string;
        unitPrice: string;
        tax: string | null;
        net: string;
    }[];
    subtotal: string;
    taxes: { name: string; amount: string }[];
    total: string;
    paid: string | null;
    due: string;
    taxNotes: string[];
    notes: string | null;
    accounts: {
        name: string;
        institution: string | null;
        identifier: string | null;
        currency: string;
    }[];
    wallets: { network: string; address: string; tokens: string[] }[];
    footer: string | null;
};

type Account = { id: number; name: string; currency: string; type: string };

type Props = {
    invoice: {
        id: number;
        kind: 'sales' | 'purchase';
        type: string;
        status: string;
        overdue: boolean;
        number: string | null;
        entity: { id: number; code: string; currency: string };
        partner: string;
        partnerEmail: string | null;
        intercompany: boolean;
        currency: string;
        total: string;
        paid: string;
        due: string;
        journalEntryId: number | null;
        sentAt: string | null;
        creditNotes: { id: number; number: string }[];
        creditOf: { id: number; number: string } | null;
        mirror: { id: number; number: string; entity: string } | null;
        payments: {
            id: number;
            date: string;
            amount: string;
            received: string;
            account: string;
            accountCurrency: string;
            journalEntryId: number | null;
        }[];
    };
    document: Doc;
    can: {
        edit: boolean;
        issue: boolean;
        delete: boolean;
        pay: boolean;
        cancel: boolean;
        send: boolean;
    };
    payment: {
        accounts: Account[];
        partnerAccounts: Account[];
        bankLines: {
            id: number;
            accountId: number;
            date: string;
            amount: string;
            currency: string;
            description: string | null;
        }[];
        today: string;
    } | null;
};

export default function InvoiceShow({
    invoice,
    document: doc,
    can,
    payment,
}: Props) {
    const { t, locale } = useTrans();
    const sales = invoice.kind === 'sales';
    const name =
        invoice.number ?? (sales ? t('Invoice draft') : t('Bill draft'));

    return (
        <>
            <Head title={name} />
            <div className="flex max-w-6xl flex-col gap-6 p-4">
                <PageHeader
                    title={name}
                    description={invoice.partner}
                    actions={
                        <div className="flex flex-wrap gap-2">
                            {can.edit && (
                                <Button variant="outline" asChild>
                                    <Link href={invoices.edit(invoice.id)}>
                                        <Pencil />
                                        {t('Edit')}
                                    </Link>
                                </Button>
                            )}
                            {can.issue && (
                                <ConfirmButton
                                    tone="positive"
                                    title={
                                        sales
                                            ? t('Issue this invoice?')
                                            : t('Record this bill?')
                                    }
                                    description={
                                        sales
                                            ? t(
                                                  'It gets its number and is booked. After that it cannot be changed, only cancelled with a credit note.',
                                              )
                                            : t(
                                                  'The cost and what we owe are booked. After that it cannot be changed, only cancelled.',
                                              )
                                    }
                                    confirmLabel={
                                        sales
                                            ? t('Issue invoice')
                                            : t('Record bill')
                                    }
                                    onConfirm={() =>
                                        action.post(
                                            invoices.issue.url(invoice.id),
                                        )
                                    }
                                >
                                    <FileCheck2 />
                                    {sales ? t('Issue') : t('Record')}
                                </ConfirmButton>
                            )}
                            {can.pay && payment && (
                                <PaymentDialog
                                    invoice={invoice}
                                    options={payment}
                                />
                            )}
                            {can.send && (
                                <SendDialog
                                    invoiceId={invoice.id}
                                    email={invoice.partnerEmail}
                                    sentAt={invoice.sentAt}
                                />
                            )}
                            <Button variant="outline" asChild>
                                <a
                                    href={invoices.pdf.url(invoice.id, {
                                        query: { download: 1 },
                                    })}
                                >
                                    <Download />
                                    {t('PDF')}
                                </a>
                            </Button>
                            {can.cancel && (
                                <CancelDialog
                                    invoiceId={invoice.id}
                                    sales={sales}
                                />
                            )}
                            {can.delete && (
                                <ConfirmButton
                                    title={t('Delete this draft?')}
                                    confirmLabel={t('Delete draft')}
                                    onConfirm={() =>
                                        action.delete(
                                            invoices.destroy.url(invoice.id),
                                        )
                                    }
                                    variant="ghost"
                                    aria-label={t('Delete draft')}
                                >
                                    <Trash2 />
                                </ConfirmButton>
                            )}
                        </div>
                    }
                />

                <div className="grid gap-6 lg:grid-cols-[1fr_18rem]">
                    <DocumentPreview doc={doc} />

                    <aside className="flex flex-col gap-4 text-sm">
                        <div className="flex flex-col gap-2 surface p-4">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-muted-foreground">
                                    {t('Status')}
                                </span>
                                <InvoiceStatus
                                    status={invoice.status}
                                    overdue={invoice.overdue}
                                    type={invoice.type}
                                    partlyPaid={!isZero(invoice.paid)}
                                />
                            </div>
                            <Fact label={t('Total')}>
                                <Money
                                    value={invoice.total}
                                    currency={invoice.currency}
                                    tone="none"
                                />
                            </Fact>
                            <Fact label={t('Paid')}>
                                <Money
                                    value={invoice.paid}
                                    currency={invoice.currency}
                                    tone="none"
                                />
                            </Fact>
                            <Fact label={t('Still due')}>
                                <span className="font-semibold">
                                    <Money
                                        value={invoice.due}
                                        currency={invoice.currency}
                                        tone="none"
                                    />
                                </span>
                            </Fact>
                            {invoice.sentAt && (
                                <Fact label={t('Sent')}>
                                    {formatDate(invoice.sentAt, locale)}
                                </Fact>
                            )}
                        </div>

                        <div className="flex flex-col gap-2 surface p-4">
                            <span className="font-medium">
                                {t('In the books')}
                            </span>
                            {invoice.journalEntryId ? (
                                <Link
                                    href={transactions.show(
                                        invoice.journalEntryId,
                                    )}
                                    className="underline underline-offset-4"
                                >
                                    {sales
                                        ? t('Invoice entry')
                                        : t('Bill entry')}
                                </Link>
                            ) : (
                                <span className="text-muted-foreground">
                                    {t('Booked when issued.')}
                                </span>
                            )}
                            {invoice.mirror && (
                                <Link
                                    href={invoices.show(invoice.mirror.id)}
                                    className="underline underline-offset-4"
                                >
                                    {sales
                                        ? t(':number at :entity (their bill)', {
                                              number: invoice.mirror.number,
                                              entity: invoice.mirror.entity,
                                          })
                                        : t(
                                              ':number at :entity (the invoice)',
                                              {
                                                  number: invoice.mirror.number,
                                                  entity: invoice.mirror.entity,
                                              },
                                          )}
                                </Link>
                            )}
                            {invoice.creditOf && (
                                <Link
                                    href={invoices.show(invoice.creditOf.id)}
                                    className="underline underline-offset-4"
                                >
                                    {t('Cancels :number', {
                                        number: invoice.creditOf.number,
                                    })}
                                </Link>
                            )}
                            {invoice.creditNotes.map((c) => (
                                <Link
                                    key={c.id}
                                    href={invoices.show(c.id)}
                                    className="underline underline-offset-4"
                                >
                                    {t('Credit note :number', {
                                        number: c.number,
                                    })}
                                </Link>
                            ))}
                            {invoice.intercompany && !sales && (
                                <p className="text-xs text-pretty text-muted-foreground">
                                    {t(
                                        'Paid and cancelled from the seller’s invoice: one step settles both companies.',
                                    )}
                                </p>
                            )}
                        </div>

                        {invoice.payments.length > 0 && (
                            <div className="flex flex-col gap-2 surface p-4">
                                <span className="font-medium">
                                    {t('Payments')}
                                </span>
                                {invoice.payments.map((p) => (
                                    <div
                                        key={p.id}
                                        className="flex items-start justify-between gap-2"
                                    >
                                        <div>
                                            <div>
                                                {formatDate(p.date, locale)}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {p.account}
                                                {p.accountCurrency !==
                                                    invoice.currency && (
                                                    <>
                                                        {' · '}
                                                        <Money
                                                            value={p.received}
                                                            currency={
                                                                p.accountCurrency
                                                            }
                                                            tone="none"
                                                        />
                                                    </>
                                                )}
                                            </div>
                                        </div>
                                        {p.journalEntryId ? (
                                            <Link
                                                href={transactions.show(
                                                    p.journalEntryId,
                                                )}
                                                className="hover:underline"
                                            >
                                                <Money
                                                    value={p.amount}
                                                    currency={invoice.currency}
                                                    tone="none"
                                                />
                                            </Link>
                                        ) : (
                                            <Money
                                                value={p.amount}
                                                currency={invoice.currency}
                                                tone="none"
                                            />
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </aside>
                </div>
            </div>
        </>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-center justify-between gap-2">
            <span className="text-muted-foreground">{label}</span>
            <span>{children}</span>
        </div>
    );
}

/** The document as it will print (the PDF is made from the same data). */
function DocumentPreview({ doc }: { doc: Doc }) {
    const { t, locale } = useTrans();
    const partyRows = (p: Party) =>
        [
            p.address,
            p.country ? countryName(p.country, 'en') : null,
            p.registration_number ? `Reg. No. ${p.registration_number}` : null,
            p.tax_id ? `Tax ID ${p.tax_id}` : null,
            p.vat_id ? `VAT ID ${p.vat_id}` : null,
            p.email,
        ].filter(Boolean) as string[];

    return (
        <article
            lang="en"
            className="flex min-w-0 flex-col gap-6 surface p-6 text-sm"
            aria-label={t('Document preview')}
        >
            <header className="flex flex-wrap justify-between gap-4">
                <div>
                    <div className="font-semibold">{doc.seller.name}</div>
                    {partyRows(doc.seller).map((r, i) => (
                        <div key={i} className="text-muted-foreground">
                            {r}
                        </div>
                    ))}
                </div>
                <div className="text-right">
                    <div className="text-xl font-semibold">{doc.title}</div>
                    {doc.draft ? (
                        <div className="font-medium text-warning">
                            {t('Draft — not issued')}
                        </div>
                    ) : (
                        <div className="font-medium">{doc.number}</div>
                    )}
                    <div className="text-muted-foreground">
                        {formatDate(doc.issueDate, locale)}
                        {doc.dueDate &&
                            ` · ${t('due :date', { date: formatDate(doc.dueDate, locale) })}`}
                    </div>
                    {doc.reference && (
                        <div className="text-muted-foreground">
                            {t('Reference')}: {doc.reference}
                        </div>
                    )}
                </div>
            </header>

            <section>
                <div className="text-xs tracking-wide text-muted-foreground uppercase">
                    {t('Bill to')}
                </div>
                <div className="font-semibold">{doc.buyer.name}</div>
                {partyRows(doc.buyer).map((r, i) => (
                    <div key={i} className="text-muted-foreground">
                        {r}
                    </div>
                ))}
            </section>

            <div className="overflow-x-auto">
                <table className="w-full text-left">
                    <thead className="border-b text-xs text-muted-foreground">
                        <tr>
                            <th className="py-2 font-medium">
                                {t('Description')}
                            </th>
                            <th className="py-2 text-right font-medium">
                                {t('Qty')}
                            </th>
                            <th className="py-2 text-right font-medium">
                                {t('Unit price')}
                            </th>
                            <th className="py-2 ps-3 font-medium">
                                {t('Tax')}
                            </th>
                            <th className="py-2 text-right font-medium">
                                {doc.currency}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {doc.lines.map((l, i) => (
                            <tr key={i} className="border-b last:border-b-0">
                                <td className="py-2 whitespace-pre-line">
                                    {l.description}
                                </td>
                                <td className="py-2 text-right tabular-nums">
                                    {l.quantity}
                                </td>
                                <td className="py-2 text-right tabular-nums">
                                    {l.unitPrice}
                                </td>
                                <td className="py-2 ps-3 text-muted-foreground">
                                    {l.tax ?? '—'}
                                </td>
                                <td className="py-2 text-right tabular-nums">
                                    {l.net}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <dl className="ms-auto grid w-full max-w-72 grid-cols-2 gap-x-6 gap-y-1">
                <dt className="text-muted-foreground">{t('Subtotal')}</dt>
                <dd className="text-right tabular-nums">{doc.subtotal}</dd>
                {doc.taxes.map((x) => (
                    <FragmentRow key={x.name} label={x.name} value={x.amount} />
                ))}
                <dt className="border-t pt-1 font-semibold">
                    {t('Total')} {doc.currency}
                </dt>
                <dd className="border-t pt-1 text-right font-semibold tabular-nums">
                    <span className="double-rule">{doc.total}</span>
                </dd>
                {doc.paid && (
                    <>
                        <FragmentRow label={t('Paid')} value={doc.paid} />
                        <dt className="font-medium">{t('Amount due')}</dt>
                        <dd className="text-right font-medium tabular-nums">
                            {doc.due}
                        </dd>
                    </>
                )}
            </dl>

            {doc.taxNotes.map((n) => (
                <p
                    key={n}
                    className="text-xs text-pretty text-muted-foreground"
                >
                    {n}
                </p>
            ))}
            {doc.notes && <p className="whitespace-pre-line">{doc.notes}</p>}

            {(doc.accounts.length > 0 || doc.wallets.length > 0) && (
                <section className="flex flex-col gap-1">
                    <div className="text-xs tracking-wide text-muted-foreground uppercase">
                        {t('How to pay')}
                    </div>
                    {doc.accounts.map((a, i) => (
                        <div key={i}>
                            <span className="font-medium">{a.currency}</span> —{' '}
                            {a.institution || a.name}{' '}
                            {a.identifier && (
                                <span className="font-mono text-xs">
                                    {a.identifier}
                                </span>
                            )}
                        </div>
                    ))}
                    {doc.wallets.map((w, i) => (
                        <div key={i} className="min-w-0">
                            <span className="font-medium">{w.network}</span>
                            {w.tokens.length > 0 && ` (${w.tokens.join(', ')})`}
                            :{' '}
                            <span className="font-mono text-xs break-all">
                                {w.address}
                            </span>
                        </div>
                    ))}
                </section>
            )}
            {doc.footer && (
                <footer className="border-t pt-2 text-xs whitespace-pre-line text-muted-foreground">
                    {doc.footer}
                </footer>
            )}
        </article>
    );
}

function FragmentRow({ label, value }: { label: string; value: string }) {
    return (
        <>
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="text-right tabular-nums">{value}</dd>
        </>
    );
}

function PaymentDialog({
    invoice,
    options,
}: {
    invoice: Props['invoice'];
    options: NonNullable<Props['payment']>;
}) {
    const { t, locale } = useTrans();
    const [open, setOpen] = useState(false);
    const sales = invoice.kind === 'sales';
    const initial = options.accounts.find(
        (a) => a.currency === invoice.currency,
    );
    const form = useForm({
        money_account_id: initial ? String(initial.id) : '',
        date: options.today,
        received: invoice.due,
        amount: '',
        bank_import_row_id: '',
        partner_money_account_id: '',
        partner_paid: '',
    });
    const d = form.data;
    const account = options.accounts.find(
        (a) => String(a.id) === d.money_account_id,
    );
    const otherCurrency = !!account && account.currency !== invoice.currency;
    const lines = options.bankLines.filter(
        (l) => String(l.accountId) === d.money_account_id,
    );
    const partnerAccount = options.partnerAccounts.find(
        (a) => String(a.id) === d.partner_money_account_id,
    );
    const err = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(invoices.pay.url(invoice.id), {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button onClick={() => setOpen(true)}>
                <CreditCard />
                {sales ? t('Record payment') : t('Record payment made')}
            </Button>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {sales ? t('Money received') : t('Money paid')}
                        </DialogTitle>
                        <DialogDescription className="text-pretty">
                            {t(':amount :currency is still due.', {
                                amount: invoice.due,
                                currency: invoice.currency,
                            })}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="pay-account">
                            {invoice.intercompany
                                ? t(':entity receives into', {
                                      entity: invoice.entity.code,
                                  })
                                : sales
                                  ? t('Received into')
                                  : t('Paid from')}
                        </Label>
                        <MoneyAccountPicker
                            id="pay-account"
                            accounts={options.accounts}
                            value={d.money_account_id}
                            onChange={(v) =>
                                form.setData((prev) => ({
                                    ...prev,
                                    money_account_id: v,
                                    bank_import_row_id: '',
                                }))
                            }
                        />
                        <InputError message={err.money_account_id} />
                    </div>
                    {lines.length > 0 && (
                        <div className="grid gap-2">
                            <Label htmlFor="pay-line">
                                {t('Statement line (optional)')}
                            </Label>
                            <NativeSelect
                                id="pay-line"
                                value={d.bank_import_row_id}
                                onChange={(e) => {
                                    const line = lines.find(
                                        (l) => String(l.id) === e.target.value,
                                    );
                                    form.setData((prev) => ({
                                        ...prev,
                                        bank_import_row_id: e.target.value,
                                        date: line?.date ?? prev.date,
                                        received: line?.amount ?? prev.received,
                                    }));
                                }}
                            >
                                <option value="">
                                    {t('Not from a statement')}
                                </option>
                                {lines.map((l) => (
                                    <option key={l.id} value={l.id}>
                                        {formatDate(l.date, locale)} ·{' '}
                                        {l.amount} {l.currency}
                                        {l.description
                                            ? ` · ${l.description}`
                                            : ''}
                                    </option>
                                ))}
                            </NativeSelect>
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'The line is matched in the bank inbox in the same step.',
                                )}
                            </p>
                            <InputError message={err.bank_import_row_id} />
                        </div>
                    )}
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="pay-date">{t('Date')}</Label>
                            <Input
                                id="pay-date"
                                type="date"
                                value={d.date}
                                onChange={(e) =>
                                    form.setData('date', e.target.value)
                                }
                            />
                            <InputError message={err.date} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="pay-received">
                                {t('Amount in :currency', {
                                    currency:
                                        account?.currency ?? invoice.currency,
                                })}
                            </Label>
                            <Input
                                id="pay-received"
                                inputMode="decimal"
                                value={d.received}
                                onChange={(e) =>
                                    form.setData('received', e.target.value)
                                }
                            />
                            <InputError message={err.received ?? err.rate} />
                        </div>
                    </div>
                    {otherCurrency && (
                        <div className="grid gap-2">
                            <Label htmlFor="pay-amount">
                                {t(
                                    'Settles how much of the invoice (:currency)',
                                    {
                                        currency: invoice.currency,
                                    },
                                )}
                            </Label>
                            <Input
                                id="pay-amount"
                                inputMode="decimal"
                                value={d.amount}
                                placeholder={invoice.due}
                                onChange={(e) =>
                                    form.setData('amount', e.target.value)
                                }
                            />
                            <p className="text-xs text-pretty text-muted-foreground">
                                {t(
                                    'The difference against the invoice’s rate is booked as an exchange gain or loss.',
                                )}
                            </p>
                            <InputError message={err.amount} />
                        </div>
                    )}
                    {!otherCurrency && <InputError message={err.amount} />}
                    {invoice.intercompany && (
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="pay-partner">
                                    {t('Paid from (buyer)')}
                                </Label>
                                <MoneyAccountPicker
                                    id="pay-partner"
                                    accounts={options.partnerAccounts}
                                    value={d.partner_money_account_id}
                                    onChange={(v) =>
                                        form.setData(
                                            'partner_money_account_id',
                                            v,
                                        )
                                    }
                                />
                                <InputError
                                    message={err.partner_money_account_id}
                                />
                            </div>
                            {partnerAccount &&
                                partnerAccount.currency !==
                                    account?.currency && (
                                    <div className="grid gap-2">
                                        <Label htmlFor="pay-partner-paid">
                                            {t('Amount in :currency', {
                                                currency:
                                                    partnerAccount.currency,
                                            })}
                                        </Label>
                                        <Input
                                            id="pay-partner-paid"
                                            inputMode="decimal"
                                            value={d.partner_paid}
                                            onChange={(e) =>
                                                form.setData(
                                                    'partner_paid',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={err.partner_paid}
                                        />
                                    </div>
                                )}
                        </div>
                    )}
                    <InputError message={err.entry} />
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => setOpen(false)}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('Record payment')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function CancelDialog({
    invoiceId,
    sales,
}: {
    invoiceId: number;
    sales: boolean;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '' });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button variant="outline" onClick={() => setOpen(true)}>
                <Ban />
                {t('Cancel…')}
            </Button>
            <DialogContent>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(invoices.cancel.url(invoiceId), {
                            preserveScroll: true,
                            onSuccess: () => setOpen(false),
                        });
                    }}
                    className="flex flex-col gap-4"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {sales
                                ? t('Cancel this invoice?')
                                : t('Cancel this bill?')}
                        </DialogTitle>
                        <DialogDescription className="text-pretty">
                            {sales
                                ? t(
                                      'A credit note with its own number is issued for the full amount and booked. The invoice stays on record as cancelled.',
                                  )
                                : t(
                                      'The bill’s booking is reversed. It stays on record as cancelled.',
                                  )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="cancel-reason">
                            {t('Reason (optional)')}
                        </Label>
                        <Textarea
                            id="cancel-reason"
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                        />
                        <InputError
                            message={
                                form.errors.reason ??
                                (form.errors as Record<string, string>).entry
                            }
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => setOpen(false)}
                        >
                            {t('Keep it')}
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing}
                        >
                            {form.processing && <Spinner />}
                            {sales ? t('Issue credit note') : t('Cancel bill')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function SendDialog({
    invoiceId,
    email,
    sentAt,
}: {
    invoiceId: number;
    email: string | null;
    sentAt: string | null;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({ email: email ?? '', message: '' });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <Button variant="outline" onClick={() => setOpen(true)}>
                <Mail />
                {sentAt ? t('Send again') : t('Send')}
            </Button>
            <DialogContent>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(invoices.send.url(invoiceId), {
                            preserveScroll: true,
                            onSuccess: () => setOpen(false),
                        });
                    }}
                    className="flex flex-col gap-4"
                >
                    <DialogHeader>
                        <DialogTitle>{t('Send by email')}</DialogTitle>
                        <DialogDescription>
                            {t(
                                'The PDF is attached. The email is in English, like the invoice.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="send-email">{t('To')}</Label>
                        <Input
                            id="send-email"
                            type="email"
                            autoComplete="email"
                            value={form.data.email}
                            onChange={(e) =>
                                form.setData('email', e.target.value)
                            }
                        />
                        <InputError message={form.errors.email} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="send-message">
                            {t('Message (optional)')}
                        </Label>
                        <Textarea
                            id="send-message"
                            value={form.data.message}
                            onChange={(e) =>
                                form.setData('message', e.target.value)
                            }
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={() => setOpen(false)}
                        >
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('Send')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

InvoiceShow.layout = {
    breadcrumbs: [{ title: 'Invoices', href: invoices.index() }],
};
