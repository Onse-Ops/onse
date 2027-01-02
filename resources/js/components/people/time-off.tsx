import { useForm } from '@inertiajs/react';
import { CalendarPlus, Check, X } from 'lucide-react';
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
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDate, todayLocal } from '@/lib/intl';
import timeOffRoutes from '@/routes/time-off';

export type Option = { value: string; label: string };
export type EntityRef = { id: number; code: string; name: string };

/** One time-off request as the viewer may see it (type null = "Away"). */
export type LeaveItem = {
    kind: 'leave';
    id: number;
    person: { id: number; name: string };
    entity: string | null;
    start: string;
    end: string;
    startHalf: boolean;
    endHalf: boolean;
    days: string;
    status: 'requested' | 'approved' | 'rejected' | 'cancelled';
    type: string | null;
    typeLabel: string | null;
    note: string | null;
    decisionNote: string | null;
    canDecide: boolean;
    canCancel: boolean;
};

export type Balance = {
    entity: EntityRef;
    year: number;
    allowance: string;
    carriedOver: string;
    taken: string;
    requested: string;
    remaining: string;
};

export type PersonTimeOff = {
    balances: Balance[];
    requests: LeaveItem[];
    entities: EntityRef[];
    self: boolean;
};

export function dateRange(start: string, end: string, locale: string): string {
    return start === end
        ? formatDate(start, locale)
        : `${formatDate(start, locale)} – ${formatDate(end, locale)}`;
}

export function StatusBadge({ status }: { status: LeaveItem['status'] }) {
    const { t } = useTrans();
    const label = {
        requested: t('Waiting for approval'),
        approved: t('Approved'),
        rejected: t('Rejected'),
        cancelled: t('Cancelled'),
    }[status];

    return (
        <Badge
            variant={
                status === 'approved'
                    ? 'secondary'
                    : status === 'requested'
                      ? 'default'
                      : 'outline'
            }
        >
            {label}
        </Badge>
    );
}

/** Ask for time off (yourself), or record it for someone (HR). */
export function RequestTimeOffDialog({
    entities,
    types,
    people,
    personId,
    trigger,
}: {
    entities: EntityRef[];
    types: Option[];
    /** HR: people they may record leave for (empty: the signed-in person). */
    people?: { id: number; name: string; entityIds: number[] }[];
    /** Record for this person (HR on a person page). */
    personId?: number;
    trigger?: ReactNode;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const today = todayLocal();
    const form = useForm({
        person_id: personId ? String(personId) : '',
        entity_id: String(entities[0]?.id ?? ''),
        type: 'vacation',
        start_date: today,
        end_date: today,
        start_half: false,
        end_half: false,
        note: '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const forSomeone = !!personId || (people?.length ?? 0) > 0;
    const chosen = people?.find((p) => String(p.id) === form.data.person_id);
    const companies = chosen
        ? entities.filter((e) => chosen.entityIds.includes(e.id))
        : entities;
    const oneDay = form.data.start_date === form.data.end_date;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((d) => ({
            ...d,
            person_id: d.person_id === '' ? null : Number(d.person_id),
            end_half: oneDay ? false : d.end_half,
        }));
        form.post(timeOffRoutes.store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                {trigger ?? (
                    <Button size="sm">
                        <CalendarPlus />
                        {forSomeone
                            ? t('Record time off')
                            : t('Request time off')}
                    </Button>
                )}
            </DialogTrigger>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {forSomeone
                                ? t('Record time off')
                                : t('Request time off')}
                        </DialogTitle>
                    </DialogHeader>
                    {forSomeone && !personId && people && (
                        <div className="grid gap-2">
                            <Label htmlFor="to-person">{t('Person')}</Label>
                            <NativeSelect
                                id="to-person"
                                value={form.data.person_id}
                                onChange={(e) => {
                                    const p = people.find(
                                        (x) => String(x.id) === e.target.value,
                                    );
                                    form.setData((d) => ({
                                        ...d,
                                        person_id: e.target.value,
                                        entity_id: String(
                                            p?.entityIds[0] ?? d.entity_id,
                                        ),
                                    }));
                                }}
                            >
                                <option value="">{t('Choose…')}</option>
                                {people.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </NativeSelect>
                            <InputError message={errors.person_id} />
                        </div>
                    )}
                    {companies.length > 1 && (
                        <div className="grid gap-2">
                            <Label htmlFor="to-entity">{t('Company')}</Label>
                            <NativeSelect
                                id="to-entity"
                                value={form.data.entity_id}
                                onChange={(e) =>
                                    form.setData('entity_id', e.target.value)
                                }
                            >
                                {companies.map((e) => (
                                    <option key={e.id} value={e.id}>
                                        {e.name}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                    )}
                    <InputError message={errors.entity_id} />
                    <div className="grid gap-2">
                        <Label htmlFor="to-type">{t('Type')}</Label>
                        <NativeSelect
                            id="to-type"
                            value={form.data.type}
                            onChange={(e) =>
                                form.setData('type', e.target.value)
                            }
                        >
                            {types.map((o) => (
                                <option key={o.value} value={o.value}>
                                    {o.label}
                                </option>
                            ))}
                        </NativeSelect>
                        {form.data.type === 'sick' && (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Colleagues and your manager see only that you are away; HR sees that it is sick leave.',
                                )}
                            </p>
                        )}
                    </div>
                    <div className="grid grid-cols-2 gap-4">
                        <div className="grid content-start gap-2">
                            <Label htmlFor="to-start">{t('From')}</Label>
                            <Input
                                id="to-start"
                                type="date"
                                value={form.data.start_date}
                                onChange={(e) =>
                                    form.setData((d) => ({
                                        ...d,
                                        start_date: e.target.value,
                                        end_date:
                                            d.end_date < e.target.value
                                                ? e.target.value
                                                : d.end_date,
                                    }))
                                }
                            />
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.start_half}
                                    onCheckedChange={(v) =>
                                        form.setData('start_half', v === true)
                                    }
                                />
                                {oneDay
                                    ? t('Half day')
                                    : t('From the afternoon')}
                            </label>
                        </div>
                        <div className="grid content-start gap-2">
                            <Label htmlFor="to-end">{t('To')}</Label>
                            <Input
                                id="to-end"
                                type="date"
                                min={form.data.start_date}
                                value={form.data.end_date}
                                onChange={(e) =>
                                    form.setData('end_date', e.target.value)
                                }
                            />
                            {!oneDay && (
                                <label className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        checked={form.data.end_half}
                                        onCheckedChange={(v) =>
                                            form.setData('end_half', v === true)
                                        }
                                    />
                                    {t('Until midday')}
                                </label>
                            )}
                        </div>
                    </div>
                    <InputError
                        message={errors.start_date ?? errors.end_date}
                    />
                    <div className="grid gap-2">
                        <Label htmlFor="to-note">{t('Note')}</Label>
                        <Textarea
                            id="to-note"
                            rows={2}
                            value={form.data.note}
                            onChange={(e) =>
                                form.setData('note', e.target.value)
                            }
                        />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {forSomeone ? t('Record') : t('Send request')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Approve / reject (with an optional note) and cancel. */
export function LeaveActions({ item }: { item: LeaveItem }) {
    const { t } = useTrans();
    const [note, setNote] = useState('');
    const decide = (approve: boolean) =>
        action.post(timeOffRoutes.decide.url(item.id), { approve, note });

    return (
        <div className="flex flex-wrap items-center gap-2">
            {item.canDecide && (
                <>
                    <Input
                        aria-label={t('Note')}
                        placeholder={t('Note (optional)')}
                        className="h-8 w-40"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                    />
                    <Button size="sm" onClick={() => decide(true)}>
                        <Check />
                        {t('Approve')}
                    </Button>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => decide(false)}
                    >
                        <X />
                        {t('Reject')}
                    </Button>
                </>
            )}
            {item.canCancel && !item.canDecide && (
                <ConfirmButton
                    size="sm"
                    variant="ghost"
                    title={t('Cancel this time off?')}
                    description={t(
                        'The days go back to the balance and it leaves the calendar.',
                    )}
                    confirmLabel={t('Cancel time off')}
                    onConfirm={() =>
                        action.post(timeOffRoutes.cancel.url(item.id))
                    }
                >
                    {t('Cancel')}
                </ConfirmButton>
            )}
        </div>
    );
}

/** A request in a list: who, what, when, how many days, status, actions. */
export function LeaveRow({
    item,
    showPerson = true,
}: {
    item: LeaveItem;
    showPerson?: boolean;
}) {
    const { t, locale } = useTrans();

    return (
        <li className="flex flex-wrap items-start justify-between gap-3 py-3">
            <div className="grid gap-0.5 text-sm">
                <div className="font-medium">
                    {showPerson ? `${item.person.name} · ` : ''}
                    {item.typeLabel ?? t('Away')}
                    {item.entity && (
                        <span className="font-normal text-muted-foreground">
                            {' '}
                            · {item.entity}
                        </span>
                    )}
                </div>
                <div className="text-muted-foreground">
                    {dateRange(item.start, item.end, locale)} ·{' '}
                    {t(':days working days', { days: item.days })}
                </div>
                {item.note && (
                    <div className="text-muted-foreground italic">
                        {item.note}
                    </div>
                )}
                {item.decisionNote && (
                    <div className="text-muted-foreground">
                        {t('Note: :note', { note: item.decisionNote })}
                    </div>
                )}
            </div>
            <div className="flex flex-wrap items-center gap-2">
                <StatusBadge status={item.status} />
                <LeaveActions item={item} />
            </div>
        </li>
    );
}

/** Balances and recent requests of one person (portal or person page). */
export function TimeOffCard({
    data,
    types,
    personId,
}: {
    data: PersonTimeOff;
    types: Option[];
    personId?: number;
}) {
    const { t } = useTrans();

    return (
        <Card>
            <CardHeader className="flex flex-row items-start justify-between gap-4 max-sm:flex-wrap">
                <CardTitle>{t('Time off')}</CardTitle>
                {data.entities.length > 0 && (
                    <RequestTimeOffDialog
                        entities={data.entities}
                        types={types}
                        personId={data.self ? undefined : personId}
                    />
                )}
            </CardHeader>
            <CardContent className="grid gap-4">
                {data.balances.length > 0 && (
                    <div className="grid gap-3 sm:grid-cols-2">
                        {data.balances.map((b) => (
                            <div
                                key={b.entity.id}
                                className="rounded-md border p-3 text-sm"
                            >
                                <div className="text-muted-foreground">
                                    {t('Vacation :year · :company', {
                                        year: String(b.year),
                                        company: b.entity.code,
                                    })}
                                </div>
                                <div className="text-2xl font-semibold tabular-nums">
                                    {t(':n days left', {
                                        n: trim(b.remaining),
                                    })}
                                </div>
                                <div className="text-xs text-muted-foreground tabular-nums">
                                    {t(
                                        ':allowance a year + :carried carried over − :taken taken − :requested requested',
                                        {
                                            allowance: trim(b.allowance),
                                            carried: trim(b.carriedOver),
                                            taken: trim(b.taken),
                                            requested: trim(b.requested),
                                        },
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                )}
                {data.requests.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('No time off in the last three months or planned.')}
                    </p>
                ) : (
                    <ul className="divide-y">
                        {data.requests.map((r) => (
                            <LeaveRow key={r.id} item={r} showPerson={false} />
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

/** "22.0" → "22", "11.5" → "11.5" */
export function trim(value: string): string {
    return value.replace(/\.0+$/, '').replace(/(\.\d*?)0+$/, '$1');
}
