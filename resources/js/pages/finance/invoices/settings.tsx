import { Head, Link, router, useForm } from '@inertiajs/react';
import { Plus, Sparkles } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { EntityPicker } from '@/components/finance/pickers';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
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
import { action } from '@/lib/action';
import { countryName } from '@/lib/intl';
import invoices from '@/routes/finance/invoices';
import entitiesRoutes from '@/routes/holding/entities';

type Rate = {
    id: number;
    name: string;
    rate: string;
    kind: string;
    note: string | null;
    active: boolean;
};

type Props = {
    entities: { id: number; code: string; name: string }[];
    entity: {
        id: number;
        code: string;
        country: string | null;
        prefix: string | null;
        defaultPrefix: string;
        dueDays: number;
        footer: string | null;
        next: { sales: string; creditNote: string; purchase: string };
        missing: string[];
        presets: { name: string; rate: string; kind: string }[];
    } | null;
    taxRates: Rate[];
    kinds: { value: string; label: string }[];
};

export default function InvoiceSettings({
    entities,
    entity,
    taxRates,
    kinds,
}: Props) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={t('Invoice settings')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Invoice settings')}
                    description={t(
                        'Numbering, payment terms and tax rates, per company.',
                    )}
                />
                <div className="grid max-w-sm gap-2">
                    <Label htmlFor="settings-entity">{t('Company')}</Label>
                    <EntityPicker
                        id="settings-entity"
                        entities={entities}
                        value={entity ? String(entity.id) : ''}
                        onChange={(v) =>
                            router.get(
                                invoices.settings().url,
                                { entity: v },
                                { preserveScroll: true, replace: true },
                            )
                        }
                    />
                </div>

                {entity && (
                    <>
                        {entity.missing.length > 0 && (
                            <Alert>
                                <AlertDescription className="text-pretty">
                                    {t(
                                        'Invoices print the company’s legal details. Missing: :fields.',
                                        { fields: entity.missing.join(', ') },
                                    )}{' '}
                                    <Link
                                        href={entitiesRoutes.edit(entity.id)}
                                        className="underline underline-offset-4"
                                    >
                                        {t('Edit the company')}
                                    </Link>
                                </AlertDescription>
                            </Alert>
                        )}
                        <NumberingCard entity={entity} key={entity.id} />
                        <TaxRatesCard
                            key={`rates-${entity.id}`}
                            entity={entity}
                            rates={taxRates}
                            kinds={kinds}
                            countryLabel={
                                entity.country
                                    ? countryName(entity.country, locale)
                                    : null
                            }
                        />
                    </>
                )}
            </div>
        </>
    );
}

function NumberingCard({ entity }: { entity: NonNullable<Props['entity']> }) {
    const { t } = useTrans();
    const form = useForm({
        prefix: entity.prefix ?? '',
        due_days: String(entity.dueDays),
        footer: entity.footer ?? '',
    });

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Numbering and terms')}</CardTitle>
                <CardDescription className="text-pretty">
                    {t(
                        'Numbers have no gaps and restart every year. Next: :sales (invoice), :credit (credit note), :bill (bill).',
                        {
                            sales: entity.next.sales,
                            credit: entity.next.creditNote,
                            bill: entity.next.purchase,
                        },
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form
                    className="grid gap-4 sm:grid-cols-2"
                    onSubmit={(e: FormEvent) => {
                        e.preventDefault();
                        form.put(invoices.settings.update.url(entity.id), {
                            preserveScroll: true,
                        });
                    }}
                >
                    <div className="grid gap-2">
                        <Label htmlFor="prefix">{t('Number prefix')}</Label>
                        <Input
                            id="prefix"
                            value={form.data.prefix}
                            placeholder={entity.defaultPrefix}
                            onChange={(e) =>
                                form.setData('prefix', e.target.value)
                            }
                        />
                        <InputError message={form.errors.prefix} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="due_days">
                            {t('Payment terms (days)')}
                        </Label>
                        <Input
                            id="due_days"
                            inputMode="numeric"
                            value={form.data.due_days}
                            onChange={(e) =>
                                form.setData('due_days', e.target.value)
                            }
                        />
                        <InputError message={form.errors.due_days} />
                    </div>
                    <div className="grid gap-2 sm:col-span-2">
                        <Label htmlFor="footer">
                            {t('Footer on invoices')}
                        </Label>
                        <Textarea
                            id="footer"
                            value={form.data.footer}
                            placeholder={t(
                                'e.g. registered office, directors, bank details',
                            )}
                            onChange={(e) =>
                                form.setData('footer', e.target.value)
                            }
                        />
                        <InputError message={form.errors.footer} />
                    </div>
                    <div>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('Save')}
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}

function TaxRatesCard({
    entity,
    rates,
    kinds,
    countryLabel,
}: {
    entity: NonNullable<Props['entity']>;
    rates: Rate[];
    kinds: Props['kinds'];
    countryLabel: string | null;
}) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<number | 'new' | null>(null);
    const kindLabel = Object.fromEntries(kinds.map((k) => [k.value, k.label]));

    return (
        <Card>
            <CardHeader className="flex flex-row items-start justify-between gap-4 max-sm:flex-wrap">
                <div className="space-y-1.5">
                    <CardTitle>{t('Tax rates')}</CardTitle>
                    <CardDescription className="text-pretty">
                        {t(
                            'VAT, GST or sales tax. Reverse charge and “outside the scope” print their note on the invoice. Check the rates with your accountant.',
                        )}
                    </CardDescription>
                </div>
                <div className="flex flex-wrap gap-2 sm:shrink-0 sm:justify-end">
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            action.post(
                                invoices.taxRates.presets.url(entity.id),
                            )
                        }
                    >
                        <Sparkles />
                        {countryLabel
                            ? t('Add the usual rates for :country', {
                                  country: countryLabel,
                              })
                            : t('Add the usual rates')}
                    </Button>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setEditing('new')}
                    >
                        <Plus />
                        {t('Add rate')}
                    </Button>
                </div>
            </CardHeader>
            <CardContent className="flex flex-col gap-3 text-sm">
                {!entity.country && (
                    <p className="text-pretty text-muted-foreground">
                        {t(
                            'Set the company’s country to get the usual rates of its jurisdiction.',
                        )}
                    </p>
                )}
                {editing === 'new' && (
                    <RateForm
                        entityId={entity.id}
                        kinds={kinds}
                        onDone={() => setEditing(null)}
                    />
                )}
                {rates.length === 0 && editing !== 'new' && (
                    <p className="text-muted-foreground">
                        {t(
                            'No tax rates yet. Suggested for this company: :list.',
                            {
                                list: entity.presets
                                    .map((p) => p.name)
                                    .join(', '),
                            },
                        )}
                    </p>
                )}
                {rates.map((r) =>
                    editing === r.id ? (
                        <RateForm
                            key={r.id}
                            entityId={entity.id}
                            rate={r}
                            kinds={kinds}
                            onDone={() => setEditing(null)}
                        />
                    ) : (
                        <div
                            key={r.id}
                            className="flex items-start justify-between gap-4 border-b pb-3 last:border-b-0"
                        >
                            <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-medium">
                                        {r.name}
                                    </span>
                                    <Badge variant="outline">
                                        {kindLabel[r.kind] ?? r.kind}
                                    </Badge>
                                    {!r.active && (
                                        <Badge variant="muted">
                                            {t('Not used')}
                                        </Badge>
                                    )}
                                </div>
                                {r.note && (
                                    <div className="text-xs text-pretty text-muted-foreground">
                                        {r.note}
                                    </div>
                                )}
                            </div>
                            <div className="flex shrink-0 items-center gap-2">
                                <span className="tabular-nums">{r.rate}%</span>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => setEditing(r.id)}
                                >
                                    {t('Edit')}
                                </Button>
                            </div>
                        </div>
                    ),
                )}
            </CardContent>
        </Card>
    );
}

function RateForm({
    entityId,
    rate,
    kinds,
    onDone,
}: {
    entityId: number;
    rate?: Rate;
    kinds: Props['kinds'];
    onDone: () => void;
}) {
    const { t } = useTrans();
    const form = useForm({
        name: rate?.name ?? '',
        rate: rate?.rate ?? '',
        kind: rate?.kind ?? 'standard',
        note: rate?.note ?? '',
        active: rate?.active ?? true,
    });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: onDone };
        if (rate) {
            form.put(invoices.taxRates.update.url(rate.id), options);
        } else {
            form.post(invoices.taxRates.store.url(entityId), options);
        }
    };

    return (
        <form
            onSubmit={submit}
            className="grid gap-3 rounded-lg border p-3 sm:grid-cols-6"
        >
            <div className="grid gap-1 sm:col-span-3">
                <Label htmlFor={`rate-name-${rate?.id ?? 'new'}`}>
                    {t('Name')}
                </Label>
                <Input
                    id={`rate-name-${rate?.id ?? 'new'}`}
                    value={form.data.name}
                    placeholder={t('e.g. VAT 21%')}
                    onChange={(e) => form.setData('name', e.target.value)}
                />
                <InputError message={form.errors.name} />
            </div>
            <div className="grid gap-1 sm:col-span-1">
                <Label htmlFor={`rate-rate-${rate?.id ?? 'new'}`}>%</Label>
                <Input
                    id={`rate-rate-${rate?.id ?? 'new'}`}
                    inputMode="decimal"
                    value={form.data.rate}
                    onChange={(e) => form.setData('rate', e.target.value)}
                />
                <InputError message={form.errors.rate} />
            </div>
            <div className="grid gap-1 sm:col-span-2">
                <Label htmlFor={`rate-kind-${rate?.id ?? 'new'}`}>
                    {t('Kind')}
                </Label>
                <NativeSelect
                    id={`rate-kind-${rate?.id ?? 'new'}`}
                    value={form.data.kind}
                    onChange={(e) => form.setData('kind', e.target.value)}
                >
                    {kinds.map((k) => (
                        <option key={k.value} value={k.value}>
                            {k.label}
                        </option>
                    ))}
                </NativeSelect>
            </div>
            <div className="grid gap-1 sm:col-span-6">
                <Label htmlFor={`rate-note-${rate?.id ?? 'new'}`}>
                    {t('Note printed on the invoice (optional)')}
                </Label>
                <Textarea
                    id={`rate-note-${rate?.id ?? 'new'}`}
                    rows={2}
                    value={form.data.note}
                    onChange={(e) => form.setData('note', e.target.value)}
                />
                <InputError message={form.errors.note} />
            </div>
            {rate && (
                <label className="flex items-center gap-2 sm:col-span-6">
                    <Checkbox
                        checked={form.data.active}
                        onCheckedChange={(v) =>
                            form.setData('active', v === true)
                        }
                    />
                    {t('Offer this rate on new invoices')}
                </label>
            )}
            <div className="flex gap-2 sm:col-span-6">
                <Button type="submit" size="sm" disabled={form.processing}>
                    {form.processing && <Spinner />}
                    {t('Save')}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="ghost"
                    onClick={onDone}
                >
                    {t('Cancel')}
                </Button>
            </div>
        </form>
    );
}

InvoiceSettings.layout = {
    breadcrumbs: [{ title: 'Invoices', href: invoices.index() }],
};
