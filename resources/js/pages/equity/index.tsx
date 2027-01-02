import { Head, Link, router, useForm } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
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
import { useModules } from '@/hooks/use-modules';
import { useTrans } from '@/hooks/use-trans';
import { todayLocal } from '@/lib/intl';
import { formatNumber } from '@/lib/money';
import equity from '@/routes/equity';
import { Combobox } from '@/components/ui/combobox';

type Grant = {
    id: number;
    person: string;
    type: string;
    quantity: number;
    grantDate: string;
    cancelled: boolean;
    vested: number;
    unvested: number;
    exercised: number;
    exercisable: number;
    forfeited: number;
};
type Plan = {
    id: number;
    name: string;
    shareClass: string | null;
    poolSize: number;
    notes: string | null;
    granted: number;
    vested: number;
    exercised: number;
    available: number;
    grants: Grant[];
};

type Props = {
    entities: { id: number; code: string; name: string }[];
    entity: { id: number; code: string; name: string } | null;
    capTable: {
        holders: {
            name: string;
            shareClass: string | null;
            shares: number | null;
            percentage: string;
            diluted: string | null;
        }[];
        pool: number;
        poolDiluted: string | null;
        issued: number | null;
    };
    plans: Plan[];
    people: { id: number; name: string }[];
    agreements: { id: number; title: string; person_id: number }[];
    canManage: boolean;
};

export function grantTypeLabel(t: (k: string) => string, type: string): string {
    return (
        {
            options: t('Options'),
            rsu: t('RSU'),
            shares: t('Shares'),
            phantom: t('Phantom'),
        }[type] ?? type
    );
}

export default function EquityIndex({
    entities,
    entity,
    capTable,
    plans,
    people,
    agreements,
    canManage,
}: Props) {
    const { t, locale } = useTrans();
    const on = useModules();
    const n = (v: number) => formatNumber(v, locale, 0);

    return (
        <>
            <Head title={t('Equity')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Equity')}
                    description={t(
                        'Cap table, option pools and grants with vesting.',
                    )}
                    actions={
                        canManage &&
                        entity && <PlanDialog entityId={entity.id} />
                    }
                />
                <Combobox
                    aria-label={t('Entity')}
                    className="w-64"
                    value={String(entity?.id ?? '')}
                    onChange={(v) =>
                        router.get(
                            equity.index().url,
                            { entity: v },
                            { preserveState: true, replace: true },
                        )
                    }
                    options={entities.map((e) => ({
                        value: String(e.id),
                        label: e.name,
                        hint: e.code,
                    }))}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Cap table')}</CardTitle>
                        <CardDescription>
                            {!on('structure')
                                ? t(
                                      'Shareholders are hidden while ownership is turned off.',
                                  )
                                : capTable.issued === null
                                  ? t(
                                        'Add share counts to the shareholdings to see fully diluted ownership.',
                                    )
                                  : t(':n shares issued', {
                                        n: n(capTable.issued),
                                    })}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Holder')}</TableHead>
                                    <TableHead className="text-right">
                                        {t('Shares')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Ownership')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Fully diluted')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {capTable.holders.map((h, i) => (
                                    <TableRow key={i}>
                                        <TableCell>
                                            {h.name}{' '}
                                            {h.shareClass && (
                                                <span className="text-xs text-muted-foreground">
                                                    {h.shareClass}
                                                </span>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {h.shares === null
                                                ? '—'
                                                : n(h.shares)}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {h.percentage}%
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {h.diluted === null
                                                ? '—'
                                                : `${h.diluted}%`}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {capTable.pool > 0 && (
                                    <TableRow className="text-muted-foreground">
                                        <TableCell>
                                            {t('Option pools')}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {n(capTable.pool)}
                                        </TableCell>
                                        <TableCell />
                                        <TableCell className="text-right tabular-nums">
                                            {capTable.poolDiluted === null
                                                ? '—'
                                                : `${capTable.poolDiluted}%`}
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                {plans.map((p) => (
                    <Card key={p.id}>
                        <CardHeader className="flex flex-row items-start justify-between gap-4 max-sm:flex-wrap">
                            <div>
                                <CardTitle>
                                    {p.name}{' '}
                                    {p.shareClass && (
                                        <span className="text-sm font-normal text-muted-foreground">
                                            · {p.shareClass}
                                        </span>
                                    )}
                                </CardTitle>
                                <CardDescription>
                                    {t(
                                        'Pool :pool · granted :granted · vested :vested · exercised :exercised · available :available',
                                        {
                                            pool: n(p.poolSize),
                                            granted: n(p.granted),
                                            vested: n(p.vested),
                                            exercised: n(p.exercised),
                                            available: n(p.available),
                                        },
                                    )}
                                </CardDescription>
                            </div>
                            {canManage && (
                                <div className="flex gap-2 max-sm:flex-wrap">
                                    {entity && (
                                        <PlanDialog
                                            entityId={entity.id}
                                            plan={p}
                                        />
                                    )}
                                    <GrantDialog
                                        plan={p}
                                        people={people}
                                        agreements={agreements}
                                    />
                                </div>
                            )}
                        </CardHeader>
                        <CardContent>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Person')}</TableHead>
                                        <TableHead>{t('Type')}</TableHead>
                                        <TableHead className="text-right">
                                            {t('Granted')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('Vested')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('Exercised')}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {p.grants.length === 0 && (
                                        <TableRow>
                                            <TableCell
                                                colSpan={5}
                                                className="py-6 text-center text-muted-foreground"
                                            >
                                                {t('No grants yet.')}
                                            </TableCell>
                                        </TableRow>
                                    )}
                                    {p.grants.map((g) => (
                                        <TableRow
                                            key={g.id}
                                            className={
                                                g.cancelled
                                                    ? 'text-muted-foreground'
                                                    : ''
                                            }
                                        >
                                            <TableCell>
                                                <Link
                                                    href={equity.grants.show(
                                                        g.id,
                                                    )}
                                                    className="font-medium hover:underline"
                                                >
                                                    {g.person}
                                                </Link>{' '}
                                                {g.cancelled && (
                                                    <Badge variant="outline">
                                                        {t('Cancelled')}
                                                    </Badge>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {grantTypeLabel(t, g.type)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {n(g.quantity)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {n(g.vested)}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {n(g.exercised)}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>
                ))}
            </div>
        </>
    );
}

function PlanDialog({ entityId, plan }: { entityId: number; plan?: Plan }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        entity_id: entityId,
        name: plan?.name ?? '',
        share_class: plan?.shareClass ?? '',
        pool_size: plan ? String(plan.poolSize) : '',
        notes: plan?.notes ?? '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                if (!plan) {
                    form.reset();
                }
            },
        };
        if (plan) {
            form.put(equity.plans.update.url(plan.id), options);
        } else {
            form.post(equity.plans.store.url(), options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                {plan ? (
                    <Button variant="outline">
                        <Pencil />
                        {t('Edit plan')}
                    </Button>
                ) : (
                    <Button>
                        <Plus />
                        {t('New plan')}
                    </Button>
                )}
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {plan
                                ? t('Edit equity plan')
                                : t('New equity plan')}
                        </DialogTitle>
                    </DialogHeader>
                    <F
                        id="plan-name"
                        label={t('Name')}
                        error={form.errors.name}
                    >
                        <Input
                            id="plan-name"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            required
                            placeholder="ESOP 2026"
                        />
                    </F>
                    <F id="plan-class" label={t('Share class')}>
                        <Input
                            id="plan-class"
                            value={form.data.share_class}
                            onChange={(e) =>
                                form.setData('share_class', e.target.value)
                            }
                        />
                    </F>
                    <F
                        id="plan-pool"
                        label={t('Pool size (shares)')}
                        error={form.errors.pool_size}
                    >
                        <Input
                            id="plan-pool"
                            inputMode="numeric"
                            value={form.data.pool_size}
                            onChange={(e) =>
                                form.setData('pool_size', e.target.value)
                            }
                            required
                        />
                    </F>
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

function GrantDialog({
    plan,
    people,
    agreements,
}: {
    plan: Plan;
    people: { id: number; name: string }[];
    agreements: { id: number; title: string; person_id: number }[];
}) {
    const { t } = useTrans();
    const on = useModules();
    const [open, setOpen] = useState(false);
    const today = todayLocal();
    const form = useForm({
        person_id: String(people[0]?.id ?? ''),
        agreement_id: '',
        type: 'options',
        quantity: '',
        strike_price: '',
        strike_currency: 'EUR',
        grant_date: today,
        vesting_start: today,
        cliff_months: '12',
        total_months: '48',
        frequency_months: '1',
        acceleration: '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            agreement_id: d.agreement_id || null,
            strike_price: d.strike_price || null,
            strike_currency: d.strike_price ? d.strike_currency : null,
        }));
        form.post(equity.grants.store.url(plan.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    variant="outline"
                    size="sm"
                    disabled={people.length === 0}
                >
                    <Plus />
                    {t('New grant')}
                </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {t('New grant in :plan', { plan: plan.name })}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <F
                            id="g-person"
                            label={t('Person')}
                            error={errors.person_id}
                        >
                            <Combobox
                                id="g-person"
                                value={
                                    form.data.person_id == null
                                        ? ''
                                        : String(form.data.person_id)
                                }
                                onChange={(v) =>
                                    form.setData((d) => ({
                                        ...d,
                                        person_id: v,
                                        agreement_id: '',
                                    }))
                                }
                                options={people.map((p) => ({
                                    value: String(p.id),
                                    label: p.name,
                                }))}
                            />
                        </F>
                        <F id="g-type" label={t('Type')}>
                            <NativeSelect
                                id="g-type"
                                value={form.data.type}
                                onChange={(e) =>
                                    form.setData('type', e.target.value)
                                }
                            >
                                {['options', 'rsu', 'shares', 'phantom'].map(
                                    (v) => (
                                        <option key={v} value={v}>
                                            {grantTypeLabel(t, v)}
                                        </option>
                                    ),
                                )}
                            </NativeSelect>
                        </F>
                        <F
                            id="g-qty"
                            label={t('Quantity')}
                            error={errors.quantity}
                        >
                            <Input
                                id="g-qty"
                                inputMode="numeric"
                                value={form.data.quantity}
                                onChange={(e) =>
                                    form.setData('quantity', e.target.value)
                                }
                                required
                                placeholder={t(':n available', {
                                    n: plan.available,
                                })}
                            />
                        </F>
                        <F
                            id="g-strike"
                            label={t('Strike price')}
                            error={errors.strike_price}
                        >
                            <div className="flex gap-2">
                                <Input
                                    id="g-strike"
                                    inputMode="decimal"
                                    value={form.data.strike_price}
                                    onChange={(e) =>
                                        form.setData(
                                            'strike_price',
                                            e.target.value,
                                        )
                                    }
                                />
                                <Input
                                    aria-label={t('Currency')}
                                    className="w-20"
                                    value={form.data.strike_currency}
                                    onChange={(e) =>
                                        form.setData(
                                            'strike_currency',
                                            e.target.value.toUpperCase(),
                                        )
                                    }
                                />
                            </div>
                        </F>
                        <F id="g-date" label={t('Grant date')}>
                            <Input
                                id="g-date"
                                type="date"
                                value={form.data.grant_date}
                                onChange={(e) =>
                                    form.setData('grant_date', e.target.value)
                                }
                            />
                        </F>
                        <F id="g-start" label={t('Vesting start')}>
                            <Input
                                id="g-start"
                                type="date"
                                value={form.data.vesting_start}
                                onChange={(e) =>
                                    form.setData(
                                        'vesting_start',
                                        e.target.value,
                                    )
                                }
                            />
                        </F>
                        <F
                            id="g-cliff"
                            label={t('Cliff (months)')}
                            error={errors.cliff_months}
                        >
                            <Input
                                id="g-cliff"
                                inputMode="numeric"
                                value={form.data.cliff_months}
                                onChange={(e) =>
                                    form.setData('cliff_months', e.target.value)
                                }
                            />
                        </F>
                        <F
                            id="g-total"
                            label={t('Vesting (months)')}
                            error={errors.total_months}
                        >
                            <Input
                                id="g-total"
                                inputMode="numeric"
                                value={form.data.total_months}
                                onChange={(e) =>
                                    form.setData('total_months', e.target.value)
                                }
                            />
                        </F>
                        <F id="g-freq" label={t('Vests every')}>
                            <NativeSelect
                                id="g-freq"
                                value={form.data.frequency_months}
                                onChange={(e) =>
                                    form.setData(
                                        'frequency_months',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="1">{t('Month')}</option>
                                <option value="3">{t('Quarter')}</option>
                                <option value="6">{t('Half year')}</option>
                                <option value="12">{t('Year')}</option>
                            </NativeSelect>
                        </F>
                        {on('agreements') && (
                            <F
                                id="g-agr"
                                label={t('Grant agreement')}
                                error={errors.agreement_id}
                            >
                                <NativeSelect
                                    id="g-agr"
                                    value={form.data.agreement_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'agreement_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">{t('None')}</option>
                                    {agreements
                                        .filter(
                                            (a) =>
                                                String(a.person_id) ===
                                                form.data.person_id,
                                        )
                                        .map((a) => (
                                            <option key={a.id} value={a.id}>
                                                {a.title}
                                            </option>
                                        ))}
                                </NativeSelect>
                            </F>
                        )}
                    </div>
                    <F id="g-acc" label={t('Acceleration')}>
                        <Input
                            id="g-acc"
                            value={form.data.acceleration}
                            onChange={(e) =>
                                form.setData('acceleration', e.target.value)
                            }
                            placeholder={t(
                                'e.g. double trigger on change of control',
                            )}
                        />
                    </F>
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

function F({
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
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}

EquityIndex.layout = {
    breadcrumbs: [{ title: 'Equity', href: equity.index() }],
};
