import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useMemo, type FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import {
    CategoryPicker,
    CounterpartyPicker,
    CurrencyPicker,
    EntityPicker,
} from '@/components/finance/pickers';
import InputError from '@/components/input-error';
import { Money } from '@/components/money';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import bills from '@/routes/finance/bills';
import invoices from '@/routes/finance/invoices';

type EntityOption = {
    id: number;
    code: string;
    name: string;
    currency: string;
    country: string | null;
    dueDays: number;
};
type TaxRateOption = {
    id: number;
    entityId: number;
    name: string;
    rate: string;
    kind: string;
};
type CounterpartyOption = {
    id: number;
    name: string;
    country: string | null;
    hasTaxId: boolean;
    email: string | null;
};

type Line = {
    description: string;
    quantity: string;
    unit_price: string;
    gl_account_id: string;
    tax_rate_id: string;
};

type Props = {
    kind: 'sales' | 'purchase';
    invoice: {
        id: number;
        entityId: number;
        counterpartyId: number | null;
        partnerEntityId: number | null;
        currency: string;
        issueDate: string;
        dueDate: string | null;
        supplyDate: string | null;
        reference: string | null;
        notes: string | null;
        paymentOptions: { accounts?: number[]; wallets?: number[] };
        lines: Line[];
    } | null;
    defaults: { entityId: number | null; date: string };
    entities: EntityOption[];
    groupEntities: { id: number; code: string; name: string }[];
    accounts: {
        id: number;
        entityId: number;
        label: string;
        type: string;
        intercompany: boolean;
    }[];
    taxRates: TaxRateOption[];
    counterparties: CounterpartyOption[];
    moneyAccounts: {
        id: number;
        entityId: number;
        name: string;
        currency: string;
        type: string;
        identifier: string | null;
    }[];
    wallets: {
        id: number;
        entityId: number;
        label: string;
        address: string;
        network: string;
        tokens: string[];
    }[];
    currencies: string[];
    euCountries: string[];
};

type InvoiceForm = {
    entity_id: string;
    kind: string;
    bill_to: 'customer' | 'group';
    counterparty_id: string;
    partner_entity_id: string;
    currency_code: string;
    issue_date: string;
    due_date: string;
    supply_date: string;
    reference: string;
    notes: string;
    payment_options: { accounts: number[]; wallets: number[] };
    lines: Line[];
    issue: boolean;
};

/** Decimal strings → scaled integers, so totals never go through floats. */
const SCALE = 6n;
function scaled(value: string): bigint | null {
    const text = value.trim().replace(',', '.');
    if (!/^-?\d+(\.\d+)?$/.test(text)) {
        return null;
    }
    const negative = text.startsWith('-');
    const [int, frac = ''] = text.replace('-', '').split('.');
    const digits = BigInt(int + frac.padEnd(Number(SCALE), '0').slice(0, 6));

    return negative ? -digits : digits;
}
function unscaled(value: bigint, decimals = 2): string {
    const unit = 10n ** SCALE;
    const step = 10n ** (SCALE - BigInt(decimals));
    // Half away from zero at the currency's precision.
    const abs = value < 0n ? -value : value;
    const rounded = ((abs + step / 2n) / step) * step;
    const int = rounded / unit;
    const frac = (rounded % unit).toString().padStart(Number(SCALE), '0');
    const text = `${int}.${frac.slice(0, decimals)}`;

    return value < 0n && rounded !== 0n ? `-${text}` : text;
}
function lineNet(l: Line): bigint | null {
    const q = scaled(l.quantity || '1');
    const p = scaled(l.unit_price);

    return q === null || p === null ? null : (q * p) / 10n ** SCALE;
}

/**
 * What tax the line most likely needs, from where seller and buyer are:
 * same EU country → standard; another EU country with a VAT ID → reverse
 * charge; outside the EU → outside the scope; elsewhere the standard rate.
 */
function suggestTax(
    rates: TaxRateOption[],
    eu: string[],
    seller: string | null,
    buyer: { country: string | null; hasTaxId: boolean } | null,
): { id: string; why: string | null } {
    const of = (kind: string) => rates.find((r) => r.kind === kind);
    const standard = of('standard') ?? of('reduced');
    const sellerEu = !!seller && eu.includes(seller);
    if (sellerEu && buyer?.country && buyer.country !== seller) {
        if (
            eu.includes(buyer.country) &&
            buyer.hasTaxId &&
            of('reverse_charge')
        ) {
            return { id: String(of('reverse_charge')!.id), why: 'eu_b2b' };
        }
        if (!eu.includes(buyer.country) && of('out_of_scope')) {
            return { id: String(of('out_of_scope')!.id), why: 'outside_eu' };
        }
    }
    if (standard) {
        return { id: String(standard.id), why: null };
    }
    const none = of('out_of_scope') ?? of('zero') ?? rates[0];

    return { id: none ? String(none.id) : '', why: null };
}

function addDays(date: string, days: number): string {
    const d = new Date(`${date}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + days);

    return d.toISOString().slice(0, 10);
}

export default function InvoiceFormPage(props: Props) {
    const { t } = useTrans();
    const {
        kind,
        invoice,
        defaults,
        entities,
        accounts,
        taxRates,
        euCountries,
    } = props;
    const sales = kind === 'sales';
    const firstEntity =
        invoice?.entityId ??
        defaults.entityId ??
        (entities.length === 1 ? entities[0].id : null);
    const entityOf = (id: string) =>
        entities.find((e) => String(e.id) === id) ?? null;

    const form = useForm<InvoiceForm>({
        entity_id: firstEntity ? String(firstEntity) : '',
        kind,
        bill_to: invoice?.partnerEntityId ? 'group' : 'customer',
        counterparty_id: invoice?.counterpartyId
            ? String(invoice.counterpartyId)
            : '',
        partner_entity_id: invoice?.partnerEntityId
            ? String(invoice.partnerEntityId)
            : '',
        currency_code:
            invoice?.currency ??
            entityOf(String(firstEntity ?? ''))?.currency ??
            'EUR',
        issue_date: invoice?.issueDate ?? defaults.date,
        due_date:
            invoice?.dueDate ??
            (sales
                ? addDays(
                      defaults.date,
                      entityOf(String(firstEntity ?? ''))?.dueDays ?? 14,
                  )
                : ''),
        supply_date: invoice?.supplyDate ?? '',
        reference: invoice?.reference ?? '',
        notes: invoice?.notes ?? '',
        payment_options: {
            accounts: invoice?.paymentOptions.accounts ?? [],
            wallets: invoice?.paymentOptions.wallets ?? [],
        },
        lines: invoice?.lines ?? [],
        issue: false,
    });
    const d = form.data;
    const entity = entityOf(d.entity_id);
    const group = d.bill_to === 'group';
    const rates = taxRates.filter((r) => String(r.entityId) === d.entity_id);
    const lineAccounts = accounts.filter(
        (a) =>
            String(a.entityId) === d.entity_id &&
            (sales
                ? a.type === 'revenue' && (!group || a.intercompany)
                : a.type === 'expense' || a.type === 'asset'),
    );
    const defaultAccount = () => {
        const preferred = sales
            ? lineAccounts.find((a) =>
                  group ? a.intercompany : !a.intercompany,
              )
            : lineAccounts.find((a) => a.type === 'expense' && !a.intercompany);

        return preferred ? String(preferred.id) : '';
    };
    const buyer = sales
        ? group
            ? null
            : (props.counterparties.find(
                  (c) => String(c.id) === d.counterparty_id,
              ) ?? null)
        : null;
    const suggestion = sales
        ? suggestTax(rates, euCountries, entity?.country ?? null, buyer)
        : { id: '', why: null };
    const newLine = (): Line => ({
        description: '',
        quantity: '1',
        unit_price: '',
        gl_account_id: defaultAccount(),
        tax_rate_id: suggestion.id,
    });
    if (entity && d.lines.length === 0 && lineAccounts.length > 0) {
        // First render with a company chosen: start with one empty line.
        form.setData('lines', [newLine()]);
    }

    const chooseEntity = (id: string) => {
        const e = entityOf(id);
        form.setData((prev) => ({
            ...prev,
            entity_id: id,
            currency_code: e?.currency ?? prev.currency_code,
            due_date: sales
                ? addDays(prev.issue_date, e?.dueDays ?? 14)
                : prev.due_date,
            partner_entity_id: '',
            payment_options: { accounts: [], wallets: [] },
            lines: [],
        }));
    };
    const chooseBuyer = (patch: Partial<InvoiceForm>) => {
        form.setData((prev) => {
            const next = { ...prev, ...patch };
            const nextBuyer =
                next.bill_to === 'customer'
                    ? (props.counterparties.find(
                          (c) => String(c.id) === next.counterparty_id,
                      ) ?? null)
                    : null;
            const tax = suggestTax(
                rates,
                euCountries,
                entity?.country ?? null,
                nextBuyer,
            ).id;
            // Group sales go to intercompany revenue; ordinary sales to ordinary revenue.
            const icAccount = accounts.find(
                (a) =>
                    String(a.entityId) === next.entity_id &&
                    a.type === 'revenue' &&
                    a.intercompany,
            );
            const plainAccount = accounts.find(
                (a) =>
                    String(a.entityId) === next.entity_id &&
                    a.type === 'revenue' &&
                    !a.intercompany,
            );
            const account = next.bill_to === 'group' ? icAccount : plainAccount;

            return {
                ...next,
                lines: next.lines.map((l) => ({
                    ...l,
                    tax_rate_id: tax,
                    gl_account_id:
                        patch.bill_to !== undefined && account
                            ? String(account.id)
                            : l.gl_account_id,
                })),
            };
        });
    };
    const setLine = (i: number, patch: Partial<Line>) =>
        form.setData(
            'lines',
            d.lines.map((l, n) => (n === i ? { ...l, ...patch } : l)),
        );

    const totals = useMemo(() => {
        let net = 0n;
        let tax = 0n;
        for (const l of d.lines) {
            const n = lineNet(l);
            if (n === null) {
                continue;
            }
            net += n;
            const rate = rates.find((r) => String(r.id) === l.tax_rate_id);
            if (rate && (rate.kind === 'standard' || rate.kind === 'reduced')) {
                const r = scaled(rate.rate) ?? 0n;
                tax += (n * r) / (100n * 10n ** SCALE);
            }
        }

        return {
            net: unscaled(net),
            tax: unscaled(tax),
            total: unscaled(net + tax),
        };
    }, [d.lines, rates]);

    const payAccounts = props.moneyAccounts.filter(
        (m) => String(m.entityId) === d.entity_id && m.type !== 'personal',
    );
    const payWallets = props.wallets.filter(
        (w) => String(w.entityId) === d.entity_id,
    );
    const toggle = (list: number[], id: number, on: boolean) =>
        on ? [...list, id] : list.filter((x) => x !== id);

    const submit = (issue: boolean) => (e?: FormEvent) => {
        e?.preventDefault();
        form.transform((data) => ({
            ...data,
            counterparty_id:
                data.bill_to === 'customer' ? data.counterparty_id : '',
            partner_entity_id:
                data.bill_to === 'group' ? data.partner_entity_id : '',
            issue,
        }));
        if (invoice) {
            form.put(invoices.update.url(invoice.id), { preserveScroll: true });
        } else {
            form.post(invoices.store.url(), { preserveScroll: true });
        }
    };
    const err = form.errors as Record<string, string | undefined>;

    const title = invoice
        ? sales
            ? t('Edit invoice draft')
            : t('Edit bill draft')
        : sales
          ? t('New invoice')
          : t('New bill');

    return (
        <>
            <Head title={title} />
            <form
                onSubmit={submit(false)}
                className="flex max-w-5xl flex-col gap-6 p-4"
            >
                <PageHeader
                    title={title}
                    description={
                        sales
                            ? t(
                                  'A draft can be changed freely. Issuing gives it its number and books it; after that it can only be cancelled with a credit note.',
                              )
                            : t(
                                  'Enter the supplier’s bill as it is. Recording it books the cost and what we owe.',
                              )
                    }
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {sales
                                ? t('Who and when')
                                : t('Supplier and dates')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="entity">
                                {sales ? t('From company') : t('Company')}
                            </Label>
                            <EntityPicker
                                id="entity"
                                entities={entities}
                                value={d.entity_id}
                                onChange={chooseEntity}
                                disabled={!!invoice}
                            />
                            <InputError message={err.entity_id} />
                        </div>

                        {entity && (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="partner">
                                        {sales ? t('Bill to') : t('Supplier')}
                                    </Label>
                                    {sales &&
                                        props.groupEntities.length > 1 && (
                                            <NativeSelect
                                                aria-label={t('Bill to')}
                                                value={d.bill_to}
                                                onChange={(e) =>
                                                    chooseBuyer({
                                                        bill_to: e.target
                                                            .value as InvoiceForm['bill_to'],
                                                    })
                                                }
                                            >
                                                <option value="customer">
                                                    {t('A customer')}
                                                </option>
                                                <option value="group">
                                                    {t('One of our companies')}
                                                </option>
                                            </NativeSelect>
                                        )}
                                    {group ? (
                                        <EntityPicker
                                            id="partner"
                                            entities={props.groupEntities.filter(
                                                (e) =>
                                                    String(e.id) !==
                                                    d.entity_id,
                                            )}
                                            value={d.partner_entity_id}
                                            onChange={(v) =>
                                                chooseBuyer({
                                                    partner_entity_id: v,
                                                })
                                            }
                                        />
                                    ) : (
                                        <CounterpartyPicker
                                            id="partner"
                                            counterparties={
                                                props.counterparties
                                            }
                                            value={d.counterparty_id}
                                            onChange={(v) =>
                                                chooseBuyer({
                                                    counterparty_id: v,
                                                })
                                            }
                                        />
                                    )}
                                    <InputError
                                        message={
                                            err.counterparty_id ??
                                            err.partner_entity_id
                                        }
                                    />
                                    {group && (
                                        <p className="text-xs text-pretty text-muted-foreground">
                                            {t(
                                                'The other company gets the matching bill automatically, and one payment settles both.',
                                            )}
                                        </p>
                                    )}
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="currency">
                                        {t('Currency')}
                                    </Label>
                                    <CurrencyPicker
                                        id="currency"
                                        currencies={props.currencies}
                                        value={d.currency_code}
                                        onChange={(v) =>
                                            form.setData('currency_code', v)
                                        }
                                    />
                                    <InputError message={err.currency_code} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="reference">
                                        {sales
                                            ? t('Their reference (PO)')
                                            : t('Supplier’s invoice number')}
                                    </Label>
                                    <Input
                                        id="reference"
                                        value={d.reference}
                                        onChange={(e) =>
                                            form.setData(
                                                'reference',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError message={err.reference} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="issue_date">
                                        {t('Date')}
                                    </Label>
                                    <Input
                                        id="issue_date"
                                        type="date"
                                        value={d.issue_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'issue_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError message={err.issue_date} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="due_date">
                                        {t('Due date')}
                                    </Label>
                                    <Input
                                        id="due_date"
                                        type="date"
                                        value={d.due_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'due_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError message={err.due_date} />
                                </div>
                                {sales && (
                                    <div className="grid gap-2">
                                        <Label htmlFor="supply_date">
                                            {t('Date of supply (optional)')}
                                        </Label>
                                        <Input
                                            id="supply_date"
                                            type="date"
                                            value={d.supply_date}
                                            onChange={(e) =>
                                                form.setData(
                                                    'supply_date',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError message={err.supply_date} />
                                    </div>
                                )}
                            </>
                        )}
                    </CardContent>
                </Card>

                {entity && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Lines')}</CardTitle>
                            {sales && suggestion.why && (
                                <CardDescription className="text-pretty">
                                    {suggestion.why === 'eu_b2b'
                                        ? t(
                                              'Reverse charge suggested: the customer is in another EU country and has a VAT ID.',
                                          )
                                        : t(
                                              'Outside the scope of VAT suggested: the customer is outside the EU.',
                                          )}
                                </CardDescription>
                            )}
                            {rates.length === 0 && (
                                <CardDescription className="text-pretty">
                                    {t('This company has no tax rates yet.')}{' '}
                                    <Link
                                        href={invoices.settings({
                                            query: { entity: d.entity_id },
                                        })}
                                        className="underline underline-offset-4"
                                    >
                                        {t('Add the usual rates')}
                                    </Link>
                                </CardDescription>
                            )}
                        </CardHeader>
                        <CardContent className="flex flex-col gap-4">
                            {d.lines.map((l, i) => {
                                const net = lineNet(l);

                                return (
                                    <div
                                        key={i}
                                        className="grid gap-2 border-b pb-4 last:border-b-0 sm:grid-cols-12"
                                    >
                                        <div className="grid gap-1 sm:col-span-12">
                                            <Label
                                                htmlFor={`line-${i}-description`}
                                                className="sr-only"
                                            >
                                                {t('Description')}
                                            </Label>
                                            <Textarea
                                                id={`line-${i}-description`}
                                                rows={1}
                                                placeholder={t(
                                                    'What was delivered',
                                                )}
                                                value={l.description}
                                                onChange={(e) =>
                                                    setLine(i, {
                                                        description:
                                                            e.target.value,
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    err[
                                                        `lines.${i}.description`
                                                    ]
                                                }
                                            />
                                        </div>
                                        <div className="grid gap-1 sm:col-span-2">
                                            <Label
                                                htmlFor={`line-${i}-qty`}
                                                className="text-xs text-muted-foreground"
                                            >
                                                {t('Qty')}
                                            </Label>
                                            <Input
                                                id={`line-${i}-qty`}
                                                inputMode="decimal"
                                                value={l.quantity}
                                                onChange={(e) =>
                                                    setLine(i, {
                                                        quantity:
                                                            e.target.value,
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    err[`lines.${i}.quantity`]
                                                }
                                            />
                                        </div>
                                        <div className="grid gap-1 sm:col-span-2">
                                            <Label
                                                htmlFor={`line-${i}-price`}
                                                className="text-xs text-muted-foreground"
                                            >
                                                {t('Unit price')}
                                            </Label>
                                            <Input
                                                id={`line-${i}-price`}
                                                inputMode="decimal"
                                                value={l.unit_price}
                                                onChange={(e) =>
                                                    setLine(i, {
                                                        unit_price:
                                                            e.target.value,
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    err[`lines.${i}.unit_price`]
                                                }
                                            />
                                        </div>
                                        <div className="grid gap-1 sm:col-span-3">
                                            <Label
                                                htmlFor={`line-${i}-tax`}
                                                className="text-xs text-muted-foreground"
                                            >
                                                {t('Tax')}
                                            </Label>
                                            <NativeSelect
                                                id={`line-${i}-tax`}
                                                value={l.tax_rate_id}
                                                onChange={(e) =>
                                                    setLine(i, {
                                                        tax_rate_id:
                                                            e.target.value,
                                                    })
                                                }
                                            >
                                                <option value="">
                                                    {t('No tax')}
                                                </option>
                                                {rates.map((r) => (
                                                    <option
                                                        key={r.id}
                                                        value={r.id}
                                                    >
                                                        {r.name}
                                                    </option>
                                                ))}
                                            </NativeSelect>
                                            <InputError
                                                message={
                                                    err[
                                                        `lines.${i}.tax_rate_id`
                                                    ]
                                                }
                                            />
                                        </div>
                                        <div className="grid gap-1 sm:col-span-4">
                                            <Label
                                                htmlFor={`line-${i}-account`}
                                                className="text-xs text-muted-foreground"
                                            >
                                                {sales
                                                    ? t('Income account')
                                                    : t('Cost account')}
                                            </Label>
                                            <CategoryPicker
                                                id={`line-${i}-account`}
                                                categories={lineAccounts}
                                                value={l.gl_account_id}
                                                onChange={(v) =>
                                                    setLine(i, {
                                                        gl_account_id: v,
                                                    })
                                                }
                                            />
                                            <InputError
                                                message={
                                                    err[
                                                        `lines.${i}.gl_account_id`
                                                    ]
                                                }
                                            />
                                        </div>
                                        <div className="flex items-end justify-between gap-2 sm:col-span-1 sm:flex-col sm:items-end">
                                            <span className="pb-2 text-sm">
                                                <Money
                                                    value={
                                                        net === null
                                                            ? null
                                                            : unscaled(net)
                                                    }
                                                    tone="none"
                                                />
                                            </span>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label={t('Remove line')}
                                                disabled={d.lines.length === 1}
                                                onClick={() =>
                                                    form.setData(
                                                        'lines',
                                                        d.lines.filter(
                                                            (_, n) => n !== i,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Trash2 />
                                            </Button>
                                        </div>
                                    </div>
                                );
                            })}
                            <InputError message={err.lines} />
                            <div className="flex flex-wrap items-start justify-between gap-4">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() =>
                                        form.setData('lines', [
                                            ...d.lines,
                                            newLine(),
                                        ])
                                    }
                                >
                                    <Plus />
                                    {t('Add line')}
                                </Button>
                                <dl className="grid min-w-56 grid-cols-2 gap-x-6 gap-y-1 text-sm">
                                    <dt className="text-muted-foreground">
                                        {t('Subtotal')}
                                    </dt>
                                    <dd className="text-right">
                                        <Money value={totals.net} tone="none" />
                                    </dd>
                                    <dt className="text-muted-foreground">
                                        {t('Tax')}
                                    </dt>
                                    <dd className="text-right">
                                        <Money value={totals.tax} tone="none" />
                                    </dd>
                                    <dt className="font-semibold">
                                        {t('Total')}
                                    </dt>
                                    <dd className="text-right font-semibold">
                                        <Money
                                            value={totals.total}
                                            currency={d.currency_code}
                                            tone="none"
                                        />
                                    </dd>
                                </dl>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {entity && sales && !group && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('How to pay')}</CardTitle>
                            <CardDescription className="text-pretty">
                                {t(
                                    'The accounts and wallets printed on the invoice.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4 text-sm sm:grid-cols-2">
                            <fieldset className="grid content-start gap-2">
                                <legend className="mb-1 text-xs text-muted-foreground">
                                    {t('Bank transfer')}
                                </legend>
                                {payAccounts.length === 0 && (
                                    <span className="text-muted-foreground">
                                        —
                                    </span>
                                )}
                                {payAccounts.map((a) => (
                                    <label
                                        key={a.id}
                                        className="flex cursor-pointer items-center gap-2"
                                    >
                                        <Checkbox
                                            checked={d.payment_options.accounts.includes(
                                                a.id,
                                            )}
                                            onCheckedChange={(v) =>
                                                form.setData(
                                                    'payment_options',
                                                    {
                                                        ...d.payment_options,
                                                        accounts: toggle(
                                                            d.payment_options
                                                                .accounts,
                                                            a.id,
                                                            v === true,
                                                        ),
                                                    },
                                                )
                                            }
                                        />
                                        <span>
                                            <span className="font-mono">
                                                {a.currency}
                                            </span>{' '}
                                            · {a.name}
                                            {a.identifier ? (
                                                <span className="ms-1 font-mono text-xs text-muted-foreground">
                                                    {a.identifier}
                                                </span>
                                            ) : (
                                                <span className="ms-1 text-xs text-warning">
                                                    {t('no IBAN or number')}
                                                </span>
                                            )}
                                        </span>
                                    </label>
                                ))}
                            </fieldset>
                            <fieldset className="grid content-start gap-2">
                                <legend className="mb-1 text-xs text-muted-foreground">
                                    {t('Crypto')}
                                </legend>
                                {payWallets.length === 0 && (
                                    <span className="text-muted-foreground">
                                        —
                                    </span>
                                )}
                                {payWallets.map((w) => (
                                    <label
                                        key={w.id}
                                        className="flex cursor-pointer items-center gap-2"
                                    >
                                        <Checkbox
                                            checked={d.payment_options.wallets.includes(
                                                w.id,
                                            )}
                                            onCheckedChange={(v) =>
                                                form.setData(
                                                    'payment_options',
                                                    {
                                                        ...d.payment_options,
                                                        wallets: toggle(
                                                            d.payment_options
                                                                .wallets,
                                                            w.id,
                                                            v === true,
                                                        ),
                                                    },
                                                )
                                            }
                                        />
                                        <span className="min-w-0">
                                            {w.network} · {w.label}
                                            {w.tokens.length > 0 &&
                                                ` (${w.tokens.join(', ')})`}
                                            <span className="block truncate font-mono text-xs text-muted-foreground">
                                                {w.address}
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </fieldset>
                        </CardContent>
                    </Card>
                )}

                {entity && (
                    <div className="grid gap-2">
                        <Label htmlFor="notes">
                            {sales ? t('Notes on the invoice') : t('Notes')}
                        </Label>
                        <Textarea
                            id="notes"
                            value={d.notes}
                            onChange={(e) =>
                                form.setData('notes', e.target.value)
                            }
                        />
                        <InputError message={err.notes} />
                    </div>
                )}

                <InputError message={err.entry ?? err.rate ?? err.post} />
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={form.processing}
                    >
                        {form.processing && <Spinner />}
                        {t('Save draft')}
                    </Button>
                    <Button
                        type="button"
                        disabled={form.processing || !entity}
                        onClick={() => submit(true)()}
                    >
                        {form.processing && <Spinner />}
                        {sales ? t('Save and issue') : t('Save and record')}
                    </Button>
                    <Button type="button" variant="ghost" asChild>
                        <Link
                            href={
                                invoice
                                    ? invoices.show(invoice.id)
                                    : sales
                                      ? invoices.index()
                                      : bills.index()
                            }
                        >
                            {t('Cancel')}
                        </Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

InvoiceFormPage.layout = {
    breadcrumbs: [{ title: 'Invoices', href: invoices.index() }],
};
