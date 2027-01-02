import { useForm } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import InputError from '@/components/input-error';
import { trim } from '@/components/people/time-off';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDate } from '@/lib/intl';
import entities from '@/routes/holding/entities';

export type PeoplePolicy = {
    annualLeaveDays: string | null;
    carryOverDays: string;
    noticePeriodDays: number | null;
    workWeek: number[];
    /** Consecutive days with the same name come as one row. */
    holidays: {
        ids: number[];
        from: string;
        to: string;
        name: string;
        recurring: boolean;
    }[];
    canEdit: boolean;
};

/** Monday-first weekday names in the user's language. */
function weekdayName(iso: number, locale: string): string {
    // 2024-01-01 was a Monday.
    return new Intl.DateTimeFormat(locale, {
        weekday: 'short',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(2024, 0, iso)));
}

/** "24 December" (a yearly holiday has no year). */
function dayMonth(iso: string, locale: string): string {
    return new Intl.DateTimeFormat(locale, {
        day: 'numeric',
        month: 'long',
        timeZone: 'UTC',
    }).format(new Date(`${iso}T00:00:00Z`));
}

/** Leave allowance, notice period, work week and holidays of a company. */
export function PeoplePolicyCard({
    entityId,
    policy,
}: {
    entityId: number;
    policy: PeoplePolicy;
}) {
    const { t, locale } = useTrans();
    const [editing, setEditing] = useState(false);

    return (
        <Card>
            <CardHeader className="flex flex-row items-start justify-between gap-4 max-sm:flex-wrap">
                <div>
                    <CardTitle>{t('People policy')}</CardTitle>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Vacation allowance, notice period, working days and holidays. A person’s engagement can set their own allowance and notice.',
                        )}
                    </p>
                </div>
                {policy.canEdit && !editing && (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setEditing(true)}
                    >
                        <Pencil />
                        {t('Edit')}
                    </Button>
                )}
            </CardHeader>
            <CardContent className="grid gap-6">
                {editing ? (
                    <PolicyForm
                        entityId={entityId}
                        policy={policy}
                        onDone={() => setEditing(false)}
                    />
                ) : (
                    <dl className="grid gap-3 text-sm sm:grid-cols-2">
                        <div>
                            <dt className="text-muted-foreground">
                                {t('Vacation days a year')}
                            </dt>
                            <dd>
                                {policy.annualLeaveDays === null
                                    ? t('Not tracked')
                                    : trim(policy.annualLeaveDays)}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                {t('Carried over to next year (at most)')}
                            </dt>
                            <dd>{trim(policy.carryOverDays)}</dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                {t('Notice period')}
                            </dt>
                            <dd>
                                {policy.noticePeriodDays === null
                                    ? '—'
                                    : t(':n days', {
                                          n: String(policy.noticePeriodDays),
                                      })}
                            </dd>
                        </div>
                        <div>
                            <dt className="text-muted-foreground">
                                {t('Working days')}
                            </dt>
                            <dd className="capitalize">
                                {policy.workWeek
                                    .map((d) => weekdayName(d, locale))
                                    .join(', ')}
                            </dd>
                        </div>
                    </dl>
                )}

                <div className="grid gap-2">
                    <h3 className="text-sm font-medium">{t('Holidays')}</h3>
                    {policy.holidays.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t(
                                'No holidays yet. Add the public holidays and company days off: leave is not counted on them.',
                            )}
                        </p>
                    ) : (
                        <ul className="divide-y text-sm">
                            {policy.holidays.map((h) => (
                                <li
                                    key={h.ids[0]}
                                    className="flex items-center justify-between gap-2 py-1.5"
                                >
                                    <span>
                                        <span className="tabular-nums">
                                            {[h.from, h.to]
                                                .filter(
                                                    (d, i) =>
                                                        i === 0 || d !== h.from,
                                                )
                                                .map((d) =>
                                                    h.recurring
                                                        ? dayMonth(d, locale)
                                                        : formatDate(d, locale),
                                                )
                                                .join(' – ')}
                                        </span>{' '}
                                        · {h.name}{' '}
                                        {h.recurring && (
                                            <Badge variant="outline">
                                                {t('Every year')}
                                            </Badge>
                                        )}
                                    </span>
                                    {policy.canEdit && (
                                        <ConfirmButton
                                            size="icon"
                                            variant="ghost"
                                            aria-label={t('Delete')}
                                            title={t('Delete this holiday?')}
                                            description={t(
                                                'Leave already approved keeps its day count.',
                                            )}
                                            confirmLabel={t('Delete')}
                                            onConfirm={() =>
                                                action.delete(
                                                    entities.holidays.destroy.url(
                                                        {
                                                            entity: entityId,
                                                            holiday: h.ids[0],
                                                        },
                                                    ),
                                                )
                                            }
                                        >
                                            <Trash2 />
                                        </ConfirmButton>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                    {policy.canEdit && <HolidayForm entityId={entityId} />}
                </div>
            </CardContent>
        </Card>
    );
}

function PolicyForm({
    entityId,
    policy,
    onDone,
}: {
    entityId: number;
    policy: PeoplePolicy;
    onDone: () => void;
}) {
    const { t, locale } = useTrans();
    const form = useForm({
        annual_leave_days:
            policy.annualLeaveDays === null ? '' : trim(policy.annualLeaveDays),
        leave_carry_over_days: trim(policy.carryOverDays),
        notice_period_days:
            policy.noticePeriodDays === null
                ? ''
                : String(policy.noticePeriodDays),
        work_week: policy.workWeek,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((d) => ({
            ...d,
            annual_leave_days: d.annual_leave_days || null,
            leave_carry_over_days: d.leave_carry_over_days || 0,
            notice_period_days: d.notice_period_days || null,
        }));
        form.put(entities.peoplePolicy.update.url(entityId), {
            preserveScroll: true,
            onSuccess: onDone,
        });
    };

    return (
        <form onSubmit={submit} className="grid gap-4">
            <div className="grid gap-4 sm:grid-cols-3">
                <div className="grid gap-2">
                    <Label htmlFor="pp-leave">
                        {t('Vacation days a year')}
                    </Label>
                    <Input
                        id="pp-leave"
                        inputMode="decimal"
                        placeholder={t('Not tracked')}
                        value={form.data.annual_leave_days}
                        onChange={(e) =>
                            form.setData('annual_leave_days', e.target.value)
                        }
                    />
                    <InputError message={errors.annual_leave_days} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="pp-carry">
                        {t('Carried over to next year (at most)')}
                    </Label>
                    <Input
                        id="pp-carry"
                        inputMode="decimal"
                        value={form.data.leave_carry_over_days}
                        onChange={(e) =>
                            form.setData(
                                'leave_carry_over_days',
                                e.target.value,
                            )
                        }
                    />
                    <InputError message={errors.leave_carry_over_days} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="pp-notice">
                        {t('Notice period (days)')}
                    </Label>
                    <Input
                        id="pp-notice"
                        inputMode="numeric"
                        value={form.data.notice_period_days}
                        onChange={(e) =>
                            form.setData('notice_period_days', e.target.value)
                        }
                    />
                    <InputError message={errors.notice_period_days} />
                </div>
            </div>
            <fieldset className="grid gap-2">
                <legend className="mb-2 text-sm font-medium">
                    {t('Working days')}
                </legend>
                <div className="flex flex-wrap gap-4">
                    {[1, 2, 3, 4, 5, 6, 7].map((d) => (
                        <label
                            key={d}
                            className="flex items-center gap-2 text-sm capitalize"
                        >
                            <Checkbox
                                checked={form.data.work_week.includes(d)}
                                onCheckedChange={(v) =>
                                    form.setData(
                                        'work_week',
                                        v === true
                                            ? [...form.data.work_week, d].sort(
                                                  (a, b) => a - b,
                                              )
                                            : form.data.work_week.filter(
                                                  (x) => x !== d,
                                              ),
                                    )
                                }
                            />
                            {weekdayName(d, locale)}
                        </label>
                    ))}
                </div>
                <InputError message={errors.work_week} />
            </fieldset>
            <div className="flex gap-2">
                <Button type="submit" disabled={form.processing}>
                    {t('Save')}
                </Button>
                <Button type="button" variant="ghost" onClick={onDone}>
                    {t('Cancel')}
                </Button>
            </div>
        </form>
    );
}

function HolidayForm({ entityId }: { entityId: number }) {
    const { t } = useTrans();
    const form = useForm({
        date: '',
        end_date: '',
        name: '',
        recurring: true,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((d) => ({ ...d, end_date: d.end_date || null }));
        form.post(entities.holidays.store.url(entityId), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <form
            onSubmit={submit}
            className="flex flex-wrap items-end gap-3 rounded-md border p-3"
        >
            <div className="grid gap-1">
                <Label htmlFor="hol-date">{t('Date')}</Label>
                <Input
                    id="hol-date"
                    type="date"
                    className="w-40"
                    value={form.data.date}
                    onChange={(e) => form.setData('date', e.target.value)}
                />
            </div>
            <div className="grid gap-1">
                <Label htmlFor="hol-end">{t('To (optional)')}</Label>
                <Input
                    id="hol-end"
                    type="date"
                    className="w-40"
                    min={form.data.date || undefined}
                    value={form.data.end_date}
                    onChange={(e) => form.setData('end_date', e.target.value)}
                />
            </div>
            <div className="grid min-w-48 flex-1 gap-1">
                <Label htmlFor="hol-name">{t('Name')}</Label>
                <Input
                    id="hol-name"
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                />
            </div>
            <label className="flex items-center gap-2 pb-2 text-sm">
                <Checkbox
                    checked={form.data.recurring}
                    onCheckedChange={(v) =>
                        form.setData('recurring', v === true)
                    }
                />
                {t('Every year')}
            </label>
            <Button type="submit" size="sm" disabled={form.processing}>
                <Plus />
                {t('Add holiday')}
            </Button>
            <InputError
                className="basis-full"
                message={errors.date ?? errors.end_date ?? errors.name}
            />
        </form>
    );
}
