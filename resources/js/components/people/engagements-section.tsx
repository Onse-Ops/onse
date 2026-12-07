import { Link, useForm, router, usePage } from '@inertiajs/react';
import { Money } from '@/components/money';
import { AlertTriangle, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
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
import { useTrans } from '@/hooks/use-trans';
import { formatDate, todayLocal } from '@/lib/intl';
import compensationsRoutes from '@/routes/compensations';
import engagementsRoutes from '@/routes/engagements';
import agreements from '@/routes/people/agreements';
import personsRoutes from '@/routes/persons';
import { Combobox } from '@/components/ui/combobox';
import { CurrencyPicker } from '@/components/finance/pickers';
import { payoutNetwork } from '@/components/people/payout-form';

export type Compensation = {
    id: number;
    amount: string;
    currency: string;
    period: string;
    periodLabel: string;
    isGross: boolean;
    payoutMethod: string;
    effectiveFrom: string;
    effectiveTo: string | null;
    notes: string | null;
    isActive: boolean;
};

export type Engagement = {
    id: number;
    entity: { id: number; code: string; name: string };
    type: string;
    typeLabel: string;
    title: string;
    department: string | null;
    manager: { id: number; name: string } | null;
    startDate: string;
    endDate: string | null;
    probationEnd: string | null;
    status: string;
    statusLabel: string;
    workLocation: string | null;
    annualLeaveDays: string | null;
    noticePeriodDays: number | null;
    policy: { annualLeaveDays: string | null; noticePeriodDays: number | null };
    fte: string;
    notes: string | null;
    canManage: boolean;
    canManagePay: boolean;
    compensations: Compensation[] | null;
};

export type EngagementOptions = {
    entities: { id: number; code: string; name: string }[];
    types: { value: string; label: string }[];
    statuses: { value: string; label: string }[];
    periods: { value: string; label: string }[];
    currencies: string[];
    agreementTypes: { value: string; label: string }[];
};

export type AgreementRow = {
    id: number;
    title: string;
    type: string;
    status: string;
    statusLabel: string;
    entity: string;
    effectiveDate: string | null;
    expiryDate: string | null;
};

export type Payout = {
    current: Record<string, string | null> | null;
    pending: Record<string, string | null> | null;
    pendingAt: string | null;
    canApprove: boolean;
    selfApproval: boolean;
    /** False: changed outside the app (only sent to HR). */
    currentIntact?: boolean;
    pendingIntact?: boolean;
} | null;

export function EngagementsSection({
    personId,
    engagements,
    options,
    canAdd,
}: {
    personId: number;
    engagements: Engagement[];
    options: EngagementOptions;
    canAdd: boolean;
}) {
    const { t, locale } = useTrans();

    return (
        <Card>
            <CardHeader className="flex flex-row items-start justify-between gap-4">
                <CardTitle>{t('Engagements')}</CardTitle>
                {canAdd && options.entities.length > 0 && (
                    <EngagementDialog
                        personId={personId}
                        options={options}
                        trigger={
                            <Button size="sm">
                                <Plus />
                                {t('Add engagement')}
                            </Button>
                        }
                    />
                )}
            </CardHeader>
            <CardContent className="space-y-6">
                {engagements.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t('No engagements.')}
                    </p>
                )}
                {engagements.map((e) => (
                    <div key={e.id} className="space-y-3 surface p-4">
                        <div className="flex flex-wrap items-start justify-between gap-2">
                            <div>
                                <div className="font-medium">
                                    {e.title}{' '}
                                    <span className="text-muted-foreground">
                                        · {e.entity.code}
                                    </span>
                                </div>
                                <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                    <Badge variant="outline">
                                        {e.typeLabel}
                                    </Badge>
                                    <Badge
                                        variant={
                                            e.status === 'ended'
                                                ? 'outline'
                                                : 'secondary'
                                        }
                                    >
                                        {e.statusLabel}
                                    </Badge>
                                    <span>
                                        {formatDate(e.startDate, locale)} –{' '}
                                        {e.endDate
                                            ? formatDate(e.endDate, locale)
                                            : t('present')}
                                    </span>
                                    {e.probationEnd && (
                                        <span>
                                            {t('probation until :date', {
                                                date: formatDate(
                                                    e.probationEnd,
                                                    locale,
                                                ),
                                            })}
                                        </span>
                                    )}
                                    {e.department && (
                                        <span>{e.department}</span>
                                    )}
                                    {e.manager && (
                                        <span>
                                            {t('reports to :name', {
                                                name: e.manager.name,
                                            })}
                                        </span>
                                    )}
                                </div>
                            </div>
                            {e.canManage && (
                                <div className="flex gap-1">
                                    <EngagementDialog
                                        personId={personId}
                                        options={options}
                                        engagement={e}
                                        trigger={
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                aria-label={t('Edit')}
                                            >
                                                <Pencil />
                                            </Button>
                                        }
                                    />
                                    <ConfirmButton
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t('Delete')}
                                        title={t('Delete this engagement?')}
                                        description={t(
                                            'Only possible without pay or agreements. Otherwise set an end date.',
                                        )}
                                        confirmLabel={t('Delete')}
                                        onConfirm={() =>
                                            router.delete(
                                                engagementsRoutes.destroy.url(
                                                    e.id,
                                                ),
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        <Trash2 />
                                    </ConfirmButton>
                                </div>
                            )}
                        </div>

                        {e.compensations !== null && (
                            <div className="space-y-2">
                                <div className="flex items-center justify-between">
                                    <div className="text-sm font-medium">
                                        {t('Pay')}
                                    </div>
                                    {e.canManagePay && (
                                        <CompensationDialog
                                            engagementId={e.id}
                                            options={options}
                                            trigger={
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                >
                                                    <Plus />
                                                    {t('Add pay')}
                                                </Button>
                                            }
                                        />
                                    )}
                                </div>
                                {e.compensations.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t('No pay recorded.')}
                                    </p>
                                ) : (
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>
                                                    {t('Amount')}
                                                </TableHead>
                                                <TableHead>
                                                    {t('Period')}
                                                </TableHead>
                                                <TableHead>
                                                    {t('Paid by')}
                                                </TableHead>
                                                <TableHead className="w-20" />
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {e.compensations.map((c) => (
                                                <TableRow
                                                    key={c.id}
                                                    className={
                                                        c.isActive
                                                            ? ''
                                                            : 'text-muted-foreground'
                                                    }
                                                >
                                                    <TableCell className="tabular-nums">
                                                        <Money
                                                            value={c.amount}
                                                            currency={
                                                                c.currency
                                                            }
                                                        />{' '}
                                                        {c.periodLabel}
                                                        <span className="ml-1 text-xs text-muted-foreground">
                                                            {c.isGross
                                                                ? t('gross')
                                                                : t('net')}
                                                        </span>
                                                    </TableCell>
                                                    <TableCell className="whitespace-nowrap">
                                                        {formatDate(
                                                            c.effectiveFrom,
                                                            locale,
                                                        )}{' '}
                                                        –{' '}
                                                        {c.effectiveTo
                                                            ? formatDate(
                                                                  c.effectiveTo,
                                                                  locale,
                                                              )
                                                            : t('present')}
                                                    </TableCell>
                                                    <TableCell>
                                                        {c.payoutMethod ===
                                                        'crypto'
                                                            ? t('Crypto')
                                                            : t(
                                                                  'Bank transfer',
                                                              )}
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        {e.canManagePay && (
                                                            <CompensationDialog
                                                                engagementId={
                                                                    e.id
                                                                }
                                                                options={
                                                                    options
                                                                }
                                                                compensation={c}
                                                                trigger={
                                                                    <Button
                                                                        variant="ghost"
                                                                        size="icon"
                                                                        aria-label={t(
                                                                            'Edit',
                                                                        )}
                                                                    >
                                                                        <Pencil />
                                                                    </Button>
                                                                }
                                                            />
                                                        )}
                                                        {e.canManagePay && (
                                                            <ConfirmButton
                                                                variant="ghost"
                                                                size="icon"
                                                                aria-label={t(
                                                                    'Delete',
                                                                )}
                                                                title={t(
                                                                    'Delete this pay record?',
                                                                )}
                                                                description={t(
                                                                    'Only for pay entered by mistake. Pay already used in payroll or an agreement cannot be deleted; set an end date instead.',
                                                                )}
                                                                confirmLabel={t(
                                                                    'Delete',
                                                                )}
                                                                onConfirm={() =>
                                                                    router.delete(
                                                                        compensationsRoutes.destroy.url(
                                                                            c.id,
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
                                            ))}
                                        </TableBody>
                                    </Table>
                                )}
                            </div>
                        )}
                    </div>
                ))}
            </CardContent>
        </Card>
    );
}

function EngagementDialog({
    personId,
    options,
    engagement,
    trigger,
}: {
    personId: number;
    options: EngagementOptions;
    engagement?: Engagement;
    trigger: ReactNode;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        entity_id: String(
            engagement?.entity.id ?? options.entities[0]?.id ?? '',
        ),
        type: engagement?.type ?? 'employment',
        title: engagement?.title ?? '',
        department: engagement?.department ?? '',
        start_date: engagement?.startDate ?? todayLocal(),
        end_date: engagement?.endDate ?? '',
        probation_end: engagement?.probationEnd ?? '',
        status: engagement?.status ?? 'active',
        work_location: engagement?.workLocation ?? '',
        fte: engagement?.fte ?? '1',
        notes: engagement?.notes ?? '',
        annual_leave_days: engagement?.annualLeaveDays ?? '',
        notice_period_days:
            engagement?.noticePeriodDays == null
                ? ''
                : String(engagement.noticePeriodDays),
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((d) => ({
            ...d,
            end_date: d.end_date || null,
            probation_end: d.probation_end || null,
            annual_leave_days: d.annual_leave_days || null,
            notice_period_days: d.notice_period_days || null,
        }));
        const o = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (engagement) {
            form.put(engagementsRoutes.update.url(engagement.id), o);
        } else {
            form.post(engagementsRoutes.store.url(personId), o);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {engagement
                                ? t('Edit engagement')
                                : t('Add engagement')}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            id="eng-entity"
                            label={t('Entity')}
                            error={errors.entity_id}
                        >
                            <Combobox
                                id="eng-entity"
                                value={
                                    form.data.entity_id == null
                                        ? ''
                                        : String(form.data.entity_id)
                                }
                                disabled={!!engagement}
                                onChange={(v) => form.setData('entity_id', v)}
                                options={options.entities.map((e) => ({
                                    value: String(e.id),
                                    label: e.name,
                                    hint: e.code,
                                }))}
                            />
                        </Field>
                        <Field
                            id="eng-type"
                            label={t('Type')}
                            error={errors.type}
                        >
                            <NativeSelect
                                id="eng-type"
                                value={form.data.type}
                                onChange={(e) =>
                                    form.setData('type', e.target.value)
                                }
                            >
                                {options.types.map((ty) => (
                                    <option key={ty.value} value={ty.value}>
                                        {ty.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </Field>
                        <Field
                            id="eng-title"
                            label={t('Title')}
                            error={errors.title}
                        >
                            <Input
                                id="eng-title"
                                value={form.data.title}
                                onChange={(e) =>
                                    form.setData('title', e.target.value)
                                }
                                required
                            />
                        </Field>
                        <Field id="eng-dept" label={t('Department')}>
                            <Input
                                id="eng-dept"
                                value={form.data.department}
                                onChange={(e) =>
                                    form.setData('department', e.target.value)
                                }
                            />
                        </Field>
                        <Field
                            id="eng-start"
                            label={t('Start date')}
                            error={errors.start_date}
                        >
                            <Input
                                id="eng-start"
                                type="date"
                                value={form.data.start_date}
                                onChange={(e) =>
                                    form.setData('start_date', e.target.value)
                                }
                                required
                            />
                        </Field>
                        <Field
                            id="eng-end"
                            label={t('End date')}
                            error={errors.end_date}
                        >
                            <Input
                                id="eng-end"
                                type="date"
                                value={form.data.end_date}
                                onChange={(e) =>
                                    form.setData('end_date', e.target.value)
                                }
                            />
                        </Field>
                        <Field
                            id="eng-prob"
                            label={t('Probation ends')}
                            error={errors.probation_end}
                        >
                            <Input
                                id="eng-prob"
                                type="date"
                                value={form.data.probation_end}
                                onChange={(e) =>
                                    form.setData(
                                        'probation_end',
                                        e.target.value,
                                    )
                                }
                            />
                        </Field>
                        <Field
                            id="eng-status"
                            label={t('Status')}
                            error={errors.status}
                        >
                            <NativeSelect
                                id="eng-status"
                                value={form.data.status}
                                onChange={(e) =>
                                    form.setData('status', e.target.value)
                                }
                            >
                                {options.statuses.map((s) => (
                                    <option key={s.value} value={s.value}>
                                        {s.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </Field>
                        <Field id="eng-loc" label={t('Work location')}>
                            <Input
                                id="eng-loc"
                                value={form.data.work_location}
                                onChange={(e) =>
                                    form.setData(
                                        'work_location',
                                        e.target.value,
                                    )
                                }
                            />
                        </Field>
                        <Field id="eng-fte" label={t('FTE')} error={errors.fte}>
                            <Input
                                id="eng-fte"
                                inputMode="decimal"
                                value={form.data.fte}
                                onChange={(e) =>
                                    form.setData('fte', e.target.value)
                                }
                                aria-describedby="eng-fte-hint"
                            />
                            <p
                                id="eng-fte-hint"
                                className="text-xs text-muted-foreground"
                            >
                                {t(
                                    'For information only: pay is never scaled by FTE.',
                                )}
                            </p>
                        </Field>
                        <Field
                            id="eng-leave"
                            label={t('Vacation days a year')}
                            error={errors.annual_leave_days}
                        >
                            <Input
                                id="eng-leave"
                                inputMode="decimal"
                                value={form.data.annual_leave_days}
                                placeholder={
                                    engagement?.policy.annualLeaveDays ??
                                    undefined
                                }
                                onChange={(e) =>
                                    form.setData(
                                        'annual_leave_days',
                                        e.target.value,
                                    )
                                }
                            />
                        </Field>
                        <Field
                            id="eng-notice"
                            label={t('Notice period (days)')}
                            error={errors.notice_period_days}
                        >
                            <Input
                                id="eng-notice"
                                inputMode="numeric"
                                value={form.data.notice_period_days}
                                placeholder={
                                    engagement?.policy.noticePeriodDays == null
                                        ? undefined
                                        : String(
                                              engagement.policy
                                                  .noticePeriodDays,
                                          )
                                }
                                onChange={(e) =>
                                    form.setData(
                                        'notice_period_days',
                                        e.target.value,
                                    )
                                }
                            />
                        </Field>
                        <p className="text-xs text-muted-foreground sm:col-span-2">
                            {t(
                                "Leave both empty to follow the company's people policy.",
                            )}
                        </p>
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

function CompensationDialog({
    engagementId,
    options,
    compensation,
    trigger,
}: {
    engagementId: number;
    options: EngagementOptions;
    compensation?: Compensation;
    trigger: ReactNode;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        amount: compensation?.amount ?? '',
        currency_code: compensation?.currency ?? options.currencies[0] ?? 'EUR',
        period: compensation?.period ?? 'monthly',
        is_gross: compensation?.isGross ?? true,
        payout_method: compensation?.payoutMethod ?? 'bank',
        effective_from: compensation?.effectiveFrom ?? todayLocal(),
        effective_to: compensation?.effectiveTo ?? '',
        notes: compensation?.notes ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((d) => ({ ...d, effective_to: d.effective_to || null }));
        const o = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (compensation) {
            form.put(compensationsRoutes.update.url(compensation.id), o);
        } else {
            form.post(compensationsRoutes.store.url(engagementId), o);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {compensation ? t('Edit pay') : t('Add pay')}
                        </DialogTitle>
                    </DialogHeader>
                    <InputError message={errors.compensation} />
                    <div className="grid gap-4 sm:grid-cols-3">
                        <Field
                            id="c-amount"
                            label={t('Amount')}
                            error={errors.amount}
                        >
                            <Input
                                id="c-amount"
                                inputMode="decimal"
                                value={form.data.amount}
                                onChange={(e) =>
                                    form.setData('amount', e.target.value)
                                }
                                aria-describedby="c-amount-hint"
                                required
                            />
                        </Field>
                        <Field
                            id="c-currency"
                            label={t('Currency')}
                            error={errors.currency_code}
                        >
                            <CurrencyPicker
                                id="c-currency"
                                currencies={options.currencies}
                                value={form.data.currency_code}
                                onChange={(v) =>
                                    form.setData('currency_code', v)
                                }
                            />
                        </Field>
                        <Field
                            id="c-period"
                            label={t('Per')}
                            error={errors.period}
                        >
                            <NativeSelect
                                id="c-period"
                                value={form.data.period}
                                onChange={(e) =>
                                    form.setData('period', e.target.value)
                                }
                            >
                                {options.periods.map((p) => (
                                    <option key={p.value} value={p.value}>
                                        {p.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </Field>
                        <p
                            id="c-amount-hint"
                            className="-mt-2 text-xs text-muted-foreground sm:col-span-3"
                        >
                            {t('The actual agreed pay; FTE is not applied.')}
                        </p>
                        <Field
                            id="c-from"
                            label={t('From')}
                            error={errors.effective_from}
                        >
                            <Input
                                id="c-from"
                                type="date"
                                value={form.data.effective_from}
                                onChange={(e) =>
                                    form.setData(
                                        'effective_from',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                        </Field>
                        <Field
                            id="c-to"
                            label={t('Until')}
                            error={errors.effective_to}
                        >
                            <Input
                                id="c-to"
                                type="date"
                                value={form.data.effective_to}
                                onChange={(e) =>
                                    form.setData('effective_to', e.target.value)
                                }
                            />
                        </Field>
                        <Field id="c-method" label={t('Paid by')}>
                            <NativeSelect
                                id="c-method"
                                value={form.data.payout_method}
                                onChange={(e) =>
                                    form.setData(
                                        'payout_method',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="bank">
                                    {t('Bank transfer')}
                                </option>
                                <option value="crypto">{t('Crypto')}</option>
                            </NativeSelect>
                        </Field>
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox
                            checked={form.data.is_gross}
                            onCheckedChange={(v) =>
                                form.setData('is_gross', v === true)
                            }
                        />
                        {t('Gross amount (before employee taxes)')}
                    </label>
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

export function AgreementsList({
    personId,
    agreements: rows,
    canCreate,
}: {
    personId: number;
    agreements: AgreementRow[];
    canCreate: boolean;
}) {
    const { t, locale } = useTrans();

    return (
        <Card>
            <CardHeader className="flex flex-row items-start justify-between gap-4">
                <CardTitle>{t('Agreements')}</CardTitle>
                {canCreate && (
                    <Button size="sm" asChild>
                        <Link
                            href={agreements.create({
                                query: { person: personId },
                            })}
                        >
                            <Plus />
                            {t('New agreement')}
                        </Link>
                    </Button>
                )}
            </CardHeader>
            <CardContent>
                {rows.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('No agreements.')}
                    </p>
                ) : (
                    <ul className="divide-y text-sm">
                        {rows.map((a) => (
                            <li
                                key={a.id}
                                className="flex flex-wrap items-center justify-between gap-2 py-2"
                            >
                                <Link
                                    href={agreements.show(a.id)}
                                    className="font-medium hover:underline"
                                >
                                    {a.title}
                                </Link>
                                <span className="flex items-center gap-2 text-xs text-muted-foreground">
                                    {a.type} · {a.entity}
                                    {a.expiryDate &&
                                        ` · ${t('until :date', { date: formatDate(a.expiryDate, locale) })}`}
                                    <Badge
                                        variant={
                                            a.status === 'signed'
                                                ? 'secondary'
                                                : 'outline'
                                        }
                                    >
                                        {a.statusLabel}
                                    </Badge>
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

export function PayoutSection({
    personId,
    payout,
}: {
    personId: number;
    payout: Payout;
}) {
    const { t } = useTrans();
    const { errors } = usePage().props;
    if (!payout) {
        return null;
    }

    const tampered = (message: string) => (
        <p className="flex items-start gap-1.5 text-sm text-destructive">
            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
            {message}
        </p>
    );
    const ends = (value: string) => {
        const v = value.replace(/\s/g, '');
        return v.length <= 12 ? v : `${v.slice(0, 6)}…${v.slice(-4)}`;
    };

    const show = (d: Record<string, string | null> | null) =>
        d && Object.values(d).some(Boolean) ? (
            <dl className="grid grid-cols-[8rem_1fr] gap-1 text-sm">
                {d.iban && (
                    <>
                        <dt className="text-muted-foreground">IBAN</dt>
                        <dd className="font-mono">{d.iban}</dd>
                    </>
                )}
                {d.bank_name && (
                    <>
                        <dt className="text-muted-foreground">{t('Bank')}</dt>
                        <dd>{d.bank_name}</dd>
                    </>
                )}
                {d.crypto_address && (
                    <>
                        <dt className="text-muted-foreground">{t('Wallet')}</dt>
                        <dd className="font-mono break-all">
                            {d.crypto_address}{' '}
                            {d.crypto_network &&
                                `(${payoutNetwork(d.crypto_network)})`}
                        </dd>
                    </>
                )}
            </dl>
        ) : (
            <p className="text-sm text-muted-foreground">{t('Not set')}</p>
        );

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Payout details')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
                {show(payout.current)}
                {payout.currentIntact === false &&
                    tampered(
                        t(
                            'These details failed the integrity check: they were changed outside the app. Payroll will not pay to them. Ask the person to submit their details again.',
                        ),
                    )}
                {payout.pending && (
                    <div className="space-y-2 rounded-md border border-warning/40 p-3">
                        <div className="text-sm font-medium">
                            {t('Requested change')}
                        </div>
                        {show(payout.pending)}
                        {payout.pendingIntact === false &&
                            tampered(
                                t(
                                    'This request failed the integrity check: it was changed outside the app. Reject it and ask the person to submit their details again.',
                                ),
                            )}
                        {payout.canApprove &&
                            payout.pendingIntact !== false &&
                            (payout.pending.crypto_address ||
                                payout.pending.iban) && (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'Before approving, confirm with them by a call or chat (not email) that it is theirs: :value.',
                                        {
                                            value: [
                                                payout.pending.iban,
                                                payout.pending.crypto_address,
                                            ]
                                                .filter((v): v is string => !!v)
                                                .map(ends)
                                                .join(', '),
                                        },
                                    )}
                                </p>
                            )}
                        {payout.selfApproval && (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'These are your own details. As an owner with no one else to approve them, you can approve them yourself; this is recorded in the activity log.',
                                )}
                            </p>
                        )}
                        <InputError message={errors.payout} />
                        {payout.canApprove && (
                            <div className="flex gap-2">
                                <Button
                                    size="sm"
                                    disabled={payout.pendingIntact === false}
                                    onClick={() =>
                                        router.post(
                                            personsRoutes.payout.url(personId),
                                            {
                                                approve: true,
                                                pending_at: payout.pendingAt,
                                            },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {t('Approve')}
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        router.post(
                                            personsRoutes.payout.url(personId),
                                            {
                                                approve: false,
                                                pending_at: payout.pendingAt,
                                            },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {t('Reject')}
                                </Button>
                            </div>
                        )}
                    </div>
                )}
            </CardContent>
        </Card>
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
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}
