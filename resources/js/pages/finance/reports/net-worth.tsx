import { Head, router, useForm } from '@inertiajs/react';
import { Pencil, Scale } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import {
    MissingRates,
    OverviewFilters,
    type OverviewEntityProps,
} from '@/components/finance/overview-filters';
import {
    AmountInput,
    CurrencyPicker,
    EntityPicker,
} from '@/components/finance/pickers';
import { RateField } from '@/components/finance/rate-field';
import InputError from '@/components/input-error';
import { Money } from '@/components/money';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatDate, formatMonth } from '@/lib/intl';
import { signOf } from '@/lib/money';
import reports from '@/routes/finance/reports';

type Side = 'owned' | 'owed';

type Item = {
    accountId: number;
    entityId: number;
    name: string;
    kind: string | null;
    entity: string;
    side: Side;
    value: string | null;
    native: string | null;
    currency: string;
    updatedOn: string | null;
    changedSince: boolean;
};

type Form = {
    entities: { id: number; code: string; name: string; currency: string }[];
    things: {
        id: number;
        entityId: number;
        name: string;
        kind: string | null;
        side: Side;
        value: string;
        askStart: boolean;
    }[];
    kinds: { id: number; entityId: number; name: string; side: Side }[];
    currencies: string[];
};

type Props = OverviewEntityProps & {
    report: {
        currency: string;
        asOf: string;
        months: {
            month: string;
            owned: string;
            owed: string;
            net: string;
            change: string | null;
            books: string;
            rates: string | null;
            complete: boolean;
        }[];
        items: Item[];
        missingRates: string[];
    };
    filters: { entity: number | 'all'; months: number };
    form: Form | null;
};

const PERIODS = [12, 24, 60];
const NEW = 'new';

export default function NetWorth({
    report,
    filters,
    entities,
    canConsolidate,
    currency,
    form,
}: Props) {
    const { t, locale } = useTrans();
    // null = closed; NEW or '' = opened from the header.
    const [editing, setEditing] = useState<string | null>(null);
    const c = report.currency;
    const now = report.months[report.months.length - 1];
    const many = filters.entity === 'all' && entities.length > 1;
    const canUpdate = (i: Item) =>
        form?.things.some((a) => a.id === i.accountId) ?? false;

    return (
        <>
            <Head title={t('Net worth')} />
            <div className="flex max-w-6xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Net worth')}
                    description={t(
                        'What is owned, what is owed, and the difference, month by month.',
                    )}
                    actions={
                        form && (
                            <Button
                                onClick={() =>
                                    setEditing(form.things.length ? '' : NEW)
                                }
                            >
                                <Scale />
                                {t('Update value')}
                            </Button>
                        )
                    }
                />
                <OverviewFilters
                    url={reports.netWorth().url}
                    query={filters}
                    entities={entities}
                    canConsolidate={canConsolidate}
                    currency={currency}
                    dates={false}
                >
                    <div className="flex flex-wrap gap-1">
                        {PERIODS.map((n) => (
                            <Button
                                key={n}
                                size="sm"
                                variant={
                                    filters.months === n ? 'secondary' : 'ghost'
                                }
                                aria-pressed={filters.months === n}
                                onClick={() =>
                                    router.get(
                                        reports.netWorth().url,
                                        { entity: filters.entity, months: n },
                                        {
                                            preserveState: true,
                                            preserveScroll: true,
                                            replace: true,
                                        },
                                    )
                                }
                            >
                                {t(':n months', { n })}
                            </Button>
                        ))}
                    </div>
                </OverviewFilters>

                <div className="grid gap-3 sm:grid-cols-3">
                    <Stat
                        label={t('Net worth')}
                        value={now.net}
                        currency={c}
                        note={
                            now.change !== null &&
                            signOf(now.change) !== 0 && (
                                <>
                                    {t('This month:')}{' '}
                                    <Money
                                        value={now.change}
                                        currency={c}
                                        tone="flow"
                                    />
                                </>
                            )
                        }
                    />
                    <Stat label={t('Owned')} value={now.owned} currency={c} />
                    <Stat label={t('Owed')} value={now.owed} currency={c} />
                </div>

                <MissingRates rates={report.missingRates} />

                <div className="grid items-start gap-4 lg:grid-cols-2">
                    {(['owned', 'owed'] as const).map((side) => (
                        <ItemList
                            key={side}
                            title={
                                side === 'owned'
                                    ? t('What is owned')
                                    : t('What is owed')
                            }
                            empty={
                                side === 'owned'
                                    ? t(
                                          'Nothing yet. Add a home, a car or savings with “Update value”.',
                                      )
                                    : t('Nothing is owed.')
                            }
                            items={report.items.filter((i) => i.side === side)}
                            currency={c}
                            showEntity={many}
                            canUpdate={canUpdate}
                            onUpdate={(i) => setEditing(String(i.accountId))}
                        />
                    ))}
                </div>

                <section className="flex flex-col gap-2">
                    <h2 className="font-semibold">{t('By month')}</h2>
                    <div className="surface overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Month')}</TableHead>
                                    <TableHead className="text-right">
                                        {t('Owned')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Owed')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Net worth')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Change')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {[...report.months].reverse().map((m) => (
                                    <TableRow key={m.month}>
                                        <TableCell className="whitespace-nowrap">
                                            {formatMonth(m.month, locale)}
                                            {!m.complete && (
                                                <span className="ms-2 text-xs text-warning">
                                                    {t('incomplete')}
                                                </span>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Money
                                                value={m.owned}
                                                tone="none"
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Money value={m.owed} tone="none" />
                                        </TableCell>
                                        <TableCell className="text-right font-medium">
                                            <Money value={m.net} />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Money
                                                value={m.change}
                                                tone="flow"
                                            />
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    {now.rates !== null && signOf(now.rates) !== 0 && (
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'Money in other currencies counts at the rate of the day. In the books it keeps the rate it came in at, which makes this difference now:',
                            )}{' '}
                            <Money value={now.rates} currency={c} tone="flow" />
                        </p>
                    )}
                </section>
            </div>

            {form && (
                <Dialog
                    open={editing !== null}
                    onOpenChange={(open) => !open && setEditing(null)}
                >
                    <DialogContent className="max-h-[90vh] overflow-y-auto">
                        {editing !== null && (
                            <ValueForm
                                key={editing}
                                form={form}
                                initial={editing}
                                today={report.asOf}
                                onSaved={() => setEditing(null)}
                            />
                        )}
                    </DialogContent>
                </Dialog>
            )}
        </>
    );
}

function ValueForm({
    form: options,
    initial,
    today,
    onSaved,
}: {
    form: Form;
    initial: string;
    today: string;
    onSaved: () => void;
}) {
    const { t } = useTrans();
    const startsWith = (id: string) => {
        const thing = options.things.find((a) => String(a.id) === id);

        // Nothing there, or less than nothing: it was never entered.
        return thing && signOf(thing.value) <= 0 ? 'start' : 'change';
    };
    const first = options.things.find((a) => String(a.id) === initial);
    const form = useForm({
        entity_id: first
            ? String(first.entityId)
            : options.entities.length === 1
              ? String(options.entities[0].id)
              : '',
        account_id: initial,
        kind_id: '',
        name: '',
        date: today,
        amount: '',
        currency: '',
        rate: '',
        reason: startsWith(initial),
    });
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const entity = options.entities.find(
        (e) => String(e.id) === data.entity_id,
    );
    const isNew = data.account_id === NEW;
    const thing = options.things.find((a) => String(a.id) === data.account_id);
    const kinds = options.kinds.filter((k) => k.entityId === entity?.id);
    const kind = kinds.find((k) => String(k.id) === data.kind_id);
    const side = isNew ? kind?.side : thing?.side;
    const currency = data.currency || entity?.currency || '';
    const ready = isNew
        ? data.name.trim() !== '' && data.kind_id !== ''
        : thing !== undefined;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            entity_id: d.entity_id,
            account_id: isNew ? null : d.account_id,
            kind_id: isNew ? d.kind_id : null,
            name: isNew ? d.name : null,
            date: d.date,
            amount: d.amount,
            currency: currency || null,
            rate: currency === entity?.currency ? null : d.rate || null,
            start: thing?.askStart ? d.reason === 'start' : null,
        }));
        form.post(reports.netWorth.store().url, {
            preserveScroll: true,
            onSuccess: onSaved,
        });
    };

    return (
        <form onSubmit={submit} className="grid gap-4">
            <DialogHeader>
                <DialogTitle>{t('Update value')}</DialogTitle>
                <DialogDescription>
                    {t(
                        'Say what it is worth, or how much is still owed. No money moves.',
                    )}
                </DialogDescription>
            </DialogHeader>

            {options.entities.length > 1 && (
                <div className="grid gap-2">
                    <Label htmlFor="value-entity">{t('Entity')}</Label>
                    <EntityPicker
                        id="value-entity"
                        entities={options.entities}
                        value={data.entity_id}
                        onChange={(v) =>
                            setData((d) => ({
                                ...d,
                                entity_id: v,
                                account_id: '',
                                kind_id: '',
                                currency: '',
                                rate: '',
                            }))
                        }
                    />
                    <InputError message={errors.entity_id} />
                </div>
            )}

            {entity && (
                <div className="grid gap-2">
                    <Label htmlFor="value-thing">{t('What is it?')}</Label>
                    <Combobox
                        id="value-thing"
                        value={data.account_id}
                        placeholder={t('Choose from the list')}
                        options={[
                            { value: NEW, label: t('Something new') },
                            ...options.things
                                .filter((a) => a.entityId === entity.id)
                                .map((a) => ({
                                    value: String(a.id),
                                    label: a.name,
                                    group:
                                        a.side === 'owned'
                                            ? t('Owned')
                                            : t('Owed'),
                                })),
                        ]}
                        onChange={(v) =>
                            setData((d) => ({
                                ...d,
                                account_id: v,
                                reason: startsWith(v),
                            }))
                        }
                    />
                    <InputError message={errors.account_id} />
                </div>
            )}

            {entity && isNew && (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor="value-name">{t('Name')}</Label>
                        <Input
                            id="value-name"
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            placeholder={t('e.g. Flat, car, mortgage')}
                            maxLength={255}
                            required
                        />
                        <InputError message={errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="value-kind">{t('Kind')}</Label>
                        <Combobox
                            id="value-kind"
                            value={data.kind_id}
                            placeholder={t('Choose from the list')}
                            options={kinds.map((k) => ({
                                value: String(k.id),
                                label: k.name,
                                group:
                                    k.side === 'owned' ? t('Owned') : t('Owed'),
                            }))}
                            onChange={(v) => setData('kind_id', v)}
                        />
                        <InputError message={errors.kind_id} />
                    </div>
                </>
            )}

            {entity && ready && (
                <>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="value-amount">
                                {side === 'owed' ? t('Still owed') : t('Worth')}
                            </Label>
                            <AmountInput
                                id="value-amount"
                                value={data.amount}
                                onChange={(v) => setData('amount', v)}
                                currency={currency}
                                required
                            />
                            {thing && (
                                <p className="text-xs text-muted-foreground">
                                    {t('In the books now:')}{' '}
                                    <Money
                                        value={thing.value}
                                        currency={entity.currency}
                                    />
                                </p>
                            )}
                            <InputError message={errors.amount} />
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="value-currency">
                                {t('Currency')}
                            </Label>
                            <CurrencyPicker
                                id="value-currency"
                                currencies={options.currencies}
                                value={currency}
                                onChange={(v) =>
                                    setData((d) => ({
                                        ...d,
                                        currency: v,
                                        rate: '',
                                    }))
                                }
                            />
                            <InputError message={errors.currency} />
                        </div>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="value-date">{t('On this day')}</Label>
                        <Input
                            id="value-date"
                            type="date"
                            max={today}
                            value={data.date}
                            onChange={(e) => setData('date', e.target.value)}
                            required
                        />
                        <InputError message={errors.date} />
                    </div>
                    <RateField
                        id="value-rate"
                        from={currency}
                        to={entity.currency}
                        date={data.date}
                        value={data.rate}
                        onChange={(v) => setData('rate', v)}
                        error={errors.rate}
                    />
                    {thing?.askStart && (
                        <div className="grid gap-2">
                            <Label htmlFor="value-reason">
                                {t('Why is it different from the books?')}
                            </Label>
                            <NativeSelect
                                id="value-reason"
                                value={data.reason}
                                onChange={(e) =>
                                    setData(
                                        'reason',
                                        e.target.value as 'start' | 'change',
                                    )
                                }
                            >
                                <option value="start">
                                    {t('It was there before these books')}
                                </option>
                                <option value="change">
                                    {t('Its value has changed')}
                                </option>
                            </NativeSelect>
                            <p className="text-xs text-muted-foreground">
                                {data.reason === 'start'
                                    ? t(
                                          'Counts as a starting balance, not as income or spending.',
                                      )
                                    : t(
                                          'Shows in the P&L as a change in value.',
                                      )}
                            </p>
                        </div>
                    )}
                    <InputError
                        message={
                            errors.start ??
                            errors.entry ??
                            errors.lines ??
                            errors.post
                        }
                    />
                </>
            )}

            <DialogFooter>
                <Button type="submit" disabled={form.processing || !ready}>
                    {t('Save')}
                </Button>
            </DialogFooter>
        </form>
    );
}

function ItemList({
    title,
    empty,
    items,
    currency,
    showEntity,
    canUpdate,
    onUpdate,
}: {
    title: string;
    empty: string;
    items: Item[];
    currency: string;
    showEntity: boolean;
    canUpdate: (i: Item) => boolean;
    onUpdate: (i: Item) => void;
}) {
    const { t, locale } = useTrans();

    return (
        <section className="flex flex-col gap-3 surface p-4">
            <h2 className="font-semibold">{title}</h2>
            {items.length === 0 && (
                <p className="text-sm text-muted-foreground">{empty}</p>
            )}
            <ul className="flex flex-col divide-y">
                {items.map((i) => (
                    <li
                        key={i.accountId}
                        className="flex items-center gap-3 py-2"
                    >
                        <div className="min-w-0 flex-1">
                            <a
                                href={
                                    reports.statement({
                                        query: {
                                            entity: i.entityId,
                                            account: i.accountId,
                                        },
                                    }).url
                                }
                                className="text-sm break-words hover:underline"
                            >
                                {i.name}
                            </a>
                            <p className="text-xs text-muted-foreground">
                                {[
                                    showEntity ? i.entity : null,
                                    i.kind,
                                    i.updatedOn
                                        ? t('updated :date', {
                                              date: formatDate(
                                                  i.updatedOn,
                                                  locale,
                                              ),
                                          })
                                        : null,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')}
                            </p>
                            {i.changedSince && (
                                <p className="text-xs text-warning">
                                    {t(
                                        'Entries for that day or earlier were added later: check the value.',
                                    )}
                                </p>
                            )}
                        </div>
                        <div className="text-right text-sm">
                            <Money
                                value={i.value}
                                currency={currency}
                                tone="none"
                            />
                            {i.native !== null && (
                                <div className="text-xs text-muted-foreground">
                                    <Money
                                        value={i.native}
                                        currency={i.currency}
                                        tone="none"
                                    />
                                </div>
                            )}
                        </div>
                        {canUpdate(i) && (
                            <Button
                                variant="ghost"
                                size="icon"
                                aria-label={t('Update the value of :name', {
                                    name: i.name,
                                })}
                                onClick={() => onUpdate(i)}
                            >
                                <Pencil />
                            </Button>
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Stat({
    label,
    value,
    currency,
    note,
}: {
    label: string;
    value: string;
    currency: string;
    note?: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-1 surface p-4">
            <span className="text-sm text-muted-foreground">{label}</span>
            <span className="text-2xl font-medium tracking-tight">
                <Money value={value} currency={currency} />
            </span>
            {note && (
                <span className="text-xs text-muted-foreground">{note}</span>
            )}
        </div>
    );
}
