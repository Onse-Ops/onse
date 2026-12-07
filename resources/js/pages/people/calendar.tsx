import { Head, router, useForm } from '@inertiajs/react';
import {
    CalendarDays,
    Cake,
    ChevronLeft,
    ChevronRight,
    Flag,
    Palmtree,
    Plus,
    Trash2,
} from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import {
    LeaveRow,
    RequestTimeOffDialog,
    TimeOffCard,
    type EntityRef,
    type LeaveItem,
    type Option,
    type PersonTimeOff,
} from '@/components/people/time-off';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDate, formatMonth, todayLocal } from '@/lib/intl';
import { cn } from '@/lib/utils';
import { calendar } from '@/routes/people';
import calendarRoutes from '@/routes/people/calendar';

type BirthdayItem = {
    kind: 'birthday';
    person: { id: number; name: string };
    start: string;
    end: string;
};
type HolidayItem = {
    kind: 'holiday';
    name: string;
    start: string;
    end: string;
    entities: string[];
};
type EventItem = {
    kind: 'event';
    id: number;
    title: string;
    description: string | null;
    eventKind: 'event' | 'deadline';
    start: string;
    end: string;
    time: string | null;
    recurring: boolean;
    entityId: number | null;
    entity: string | null;
    canEdit: boolean;
    startDate: string;
    endDate: string | null;
};
type Item = LeaveItem | BirthdayItem | HolidayItem | EventItem;

type Props = {
    month: string;
    from: string;
    to: string;
    entity: number | null;
    entities: EntityRef[];
    items: Item[];
    toDecide: LeaveItem[];
    mine: PersonTimeOff | null;
    types: Option[];
    recordFor: { id: number; name: string; entityIds: number[] }[];
    eventEntities: EntityRef[];
    canAddGroupEvent: boolean;
};

/** Dates as YYYY-MM-DD, computed in UTC so they never shift a day. */
function addDays(iso: string, n: number): string {
    const d = new Date(`${iso}T00:00:00Z`);
    d.setUTCDate(d.getUTCDate() + n);

    return d.toISOString().slice(0, 10);
}

function shiftMonth(month: string, n: number): string {
    const [y, m] = month.split('-').map(Number);
    const d = new Date(Date.UTC(y, m - 1 + n, 1));

    return d.toISOString().slice(0, 7);
}

/** Holidays first, then events, birthdays, time off. */
const ORDER: Record<Item['kind'], number> = {
    holiday: 0,
    event: 1,
    birthday: 2,
    leave: 3,
};

export default function PeopleCalendar({
    month,
    from,
    to,
    entity,
    entities,
    items,
    toDecide,
    mine,
    types,
    recordFor,
    eventEntities,
    canAddGroupEvent,
}: Props) {
    const { t, locale } = useTrans();
    const [editing, setEditing] = useState<EventItem | 'new' | null>(null);
    const today = todayLocal();
    const canAddEvent = canAddGroupEvent || eventEntities.length > 0;

    const go = (query: { month?: string; entity?: number | null }) =>
        router.get(
            calendar.url(),
            {
                month: query.month ?? month,
                ...((query.entity === undefined ? entity : query.entity)
                    ? { entity: query.entity ?? entity }
                    : {}),
            },
            { preserveState: true, preserveScroll: true },
        );

    const days: string[] = [];
    for (let d = from; d <= to; d = addDays(d, 1)) {
        days.push(d);
    }
    const on = (day: string) =>
        items
            .filter((i) => i.start <= day && i.end >= day)
            .sort((a, b) => ORDER[a.kind] - ORDER[b.kind]);
    const weekdays = days.slice(0, 7).map((d) =>
        new Intl.DateTimeFormat(locale, {
            weekday: 'short',
            timeZone: 'UTC',
        }).format(new Date(`${d}T00:00:00Z`)),
    );

    return (
        <>
            <Head title={t('Calendar')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Calendar')}
                    description={t(
                        "Who's away, birthdays, holidays and company events.",
                    )}
                    actions={
                        <>
                            {recordFor.length > 0 && (
                                <RequestTimeOffDialog
                                    entities={entities}
                                    types={types}
                                    people={recordFor}
                                    trigger={
                                        <Button size="sm" variant="outline">
                                            <Plus />
                                            {t('Record time off')}
                                        </Button>
                                    }
                                />
                            )}
                            {mine && mine.entities.length > 0 && (
                                <RequestTimeOffDialog
                                    entities={mine.entities}
                                    types={types}
                                />
                            )}
                            {canAddEvent && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setEditing('new')}
                                >
                                    <CalendarDays />
                                    {t('Add event')}
                                </Button>
                            )}
                        </>
                    }
                />

                {toDecide.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('Waiting for your decision')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ul className="divide-y">
                                {toDecide.map((r) => (
                                    <LeaveRow key={r.id} item={r} />
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-1">
                        <Button
                            size="icon"
                            variant="outline"
                            aria-label={t('Previous month')}
                            onClick={() => go({ month: shiftMonth(month, -1) })}
                        >
                            <ChevronLeft />
                        </Button>
                        <Button
                            size="icon"
                            variant="outline"
                            aria-label={t('Next month')}
                            onClick={() => go({ month: shiftMonth(month, 1) })}
                        >
                            <ChevronRight />
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => go({ month: today.slice(0, 7) })}
                        >
                            {t('Today')}
                        </Button>
                        <h2 className="ml-2 text-lg font-semibold capitalize">
                            {formatMonth(month, locale)}
                        </h2>
                    </div>
                    {entities.length > 1 && (
                        <NativeSelect
                            aria-label={t('Company')}
                            className="w-56"
                            value={entity ?? ''}
                            onChange={(e) =>
                                go({
                                    entity:
                                        e.target.value === ''
                                            ? null
                                            : Number(e.target.value),
                                })
                            }
                        >
                            <option value="">{t('All companies')}</option>
                            {entities.map((e) => (
                                <option key={e.id} value={e.id}>
                                    {e.name}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                </div>

                {/* Month grid (wide screens). */}
                <div className="hidden overflow-hidden rounded-md border md:block">
                    <div className="grid grid-cols-7 border-b bg-muted/40 text-xs text-muted-foreground">
                        {weekdays.map((w) => (
                            <div key={w} className="px-2 py-1.5 capitalize">
                                {w}
                            </div>
                        ))}
                    </div>
                    <div className="grid grid-cols-7">
                        {days.map((day, index) => {
                            const list = on(day);
                            const holiday = list.some(
                                (i) => i.kind === 'holiday',
                            );
                            const outside = day.slice(0, 7) !== month;

                            return (
                                <div
                                    key={day}
                                    className={cn(
                                        'min-h-28 border-r border-b p-1.5',
                                        index % 7 === 6 && 'border-r-0',
                                        outside && 'bg-muted/30',
                                        holiday && 'bg-warning-soft/40',
                                    )}
                                >
                                    <div
                                        className={cn(
                                            'mb-1 text-xs tabular-nums',
                                            outside && 'text-muted-foreground',
                                            day === today &&
                                                'inline-flex size-5 items-center justify-center rounded-full bg-primary font-semibold text-primary-foreground',
                                        )}
                                    >
                                        {Number(day.slice(8))}
                                    </div>
                                    <ul className="grid gap-0.5">
                                        {list.map((i, n) => (
                                            <li key={`${i.kind}-${n}`}>
                                                <Chip
                                                    item={i}
                                                    onEdit={setEditing}
                                                />
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            );
                        })}
                    </div>
                </div>

                {/* Agenda (phones): only days with something on. */}
                <ul className="grid gap-3 md:hidden">
                    {days
                        .filter((d) => d.slice(0, 7) === month)
                        .map((day) => ({ day, list: on(day) }))
                        .filter((d) => d.list.length > 0)
                        .map(({ day, list }) => (
                            <li key={day} className="rounded-md border p-3">
                                <div className="mb-1 text-sm font-medium">
                                    {formatDate(day, locale)}
                                </div>
                                <ul className="grid gap-1">
                                    {list.map((i, n) => (
                                        <li key={`${i.kind}-${n}`}>
                                            <Chip
                                                item={i}
                                                onEdit={setEditing}
                                            />
                                        </li>
                                    ))}
                                </ul>
                            </li>
                        ))}
                </ul>

                <Legend />

                {mine &&
                    (mine.balances.length > 0 || mine.requests.length > 0) && (
                        <TimeOffCard data={mine} types={types} />
                    )}
            </div>

            <EventDialog
                event={editing === 'new' ? null : editing}
                open={editing !== null}
                onClose={() => setEditing(null)}
                entities={eventEntities}
                canAddGroupEvent={canAddGroupEvent}
            />
        </>
    );
}

/** One thing on a day, small enough for a grid cell. */
function Chip({
    item,
    onEdit,
}: {
    item: Item;
    onEdit: (e: EventItem) => void;
}) {
    const { t } = useTrans();
    const base =
        'flex w-full items-center gap-1 truncate rounded px-1.5 py-0.5 text-left text-xs';

    switch (item.kind) {
        case 'holiday':
            return (
                <span
                    className={cn(base, 'text-warning')}
                    title={`${item.name} · ${item.entities.join(', ')}`}
                >
                    <Flag className="size-3 shrink-0" />
                    <span className="truncate">{item.name}</span>
                </span>
            );
        case 'birthday':
            return (
                <span
                    className={cn(base, 'bg-muted')}
                    title={t(":name's birthday", { name: item.person.name })}
                >
                    <Cake className="size-3 shrink-0" />
                    <span className="truncate">{item.person.name}</span>
                </span>
            );
        case 'event': {
            const label = [item.time, item.title].filter(Boolean).join(' ');
            const content: ReactNode = (
                <>
                    <CalendarDays className="size-3 shrink-0" />
                    <span className="truncate">{label}</span>
                </>
            );
            const title = [
                item.title,
                item.entity ?? t('All companies'),
                item.description,
            ]
                .filter(Boolean)
                .join(' · ');

            return item.canEdit ? (
                <button
                    type="button"
                    className={cn(
                        base,
                        'bg-primary/15 hover:bg-primary/25',
                        item.eventKind === 'deadline' && 'bg-destructive/15',
                    )}
                    title={title}
                    onClick={() => onEdit(item)}
                >
                    {content}
                </button>
            ) : (
                <span
                    className={cn(
                        base,
                        'bg-primary/15',
                        item.eventKind === 'deadline' && 'bg-destructive/15',
                    )}
                    title={title}
                >
                    {content}
                </span>
            );
        }
        case 'leave':
            return (
                <span
                    className={cn(
                        base,
                        item.status === 'requested'
                            ? 'border border-dashed'
                            : 'bg-secondary',
                    )}
                    title={[
                        item.person.name,
                        item.typeLabel ?? t('Away'),
                        item.status === 'requested'
                            ? t('Waiting for approval')
                            : null,
                        item.entity,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                >
                    <Palmtree className="size-3 shrink-0" />
                    <span className="truncate">{item.person.name}</span>
                </span>
            );
    }
}

function Legend() {
    const { t } = useTrans();
    const entry = (icon: ReactNode, label: string) => (
        <span className="inline-flex items-center gap-1">
            {icon}
            {label}
        </span>
    );

    return (
        <div className="flex flex-wrap gap-4 text-xs text-muted-foreground">
            {entry(<Palmtree className="size-3" />, t('Away'))}
            {entry(
                <span className="inline-block h-3 w-4 rounded border border-dashed" />,
                t('Waiting for approval'),
            )}
            {entry(<Cake className="size-3" />, t('Birthday'))}
            {entry(<Flag className="size-3 text-warning" />, t('Holiday'))}
            {entry(<CalendarDays className="size-3" />, t('Company event'))}
            <span>
                {t('Birthdays appear only for people who chose to share them.')}
            </span>
        </div>
    );
}

function EventDialog({
    event,
    open,
    onClose,
    entities,
    canAddGroupEvent,
}: {
    event: EventItem | null;
    open: boolean;
    onClose: () => void;
    entities: EntityRef[];
    canAddGroupEvent: boolean;
}) {
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="sm:max-w-lg">
                {open && (
                    <EventForm
                        key={event?.id ?? 'new'}
                        event={event}
                        onDone={onClose}
                        entities={entities}
                        canAddGroupEvent={canAddGroupEvent}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}

function EventForm({
    event,
    onDone,
    entities,
    canAddGroupEvent,
}: {
    event: EventItem | null;
    onDone: () => void;
    entities: EntityRef[];
    canAddGroupEvent: boolean;
}) {
    const { t } = useTrans();
    const today = todayLocal();
    const form = useForm({
        entity_id:
            event?.entityId != null
                ? String(event.entityId)
                : canAddGroupEvent
                  ? ''
                  : String(entities[0]?.id ?? ''),
        title: event?.title ?? '',
        description: event?.description ?? '',
        kind: event?.eventKind ?? 'event',
        start_date: event?.startDate ?? today,
        end_date: event?.endDate ?? '',
        time: event?.time ?? '',
        recurring: event?.recurring ?? false,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        form.transform((d) => ({
            ...d,
            entity_id: d.entity_id === '' ? null : Number(d.entity_id),
            end_date: d.end_date || null,
            time: d.time || null,
        }));
        const o = { preserveScroll: true, onSuccess: onDone };
        if (event) {
            form.put(calendarRoutes.events.update.url(event.id), o);
        } else {
            form.post(calendarRoutes.events.store.url(), o);
        }
    };

    return (
        <form onSubmit={submit} className="grid gap-4">
            <DialogHeader>
                <DialogTitle>
                    {event ? t('Edit event') : t('Add event')}
                </DialogTitle>
            </DialogHeader>
            <div className="grid gap-2">
                <Label htmlFor="ev-title">{t('Title')}</Label>
                <Input
                    id="ev-title"
                    value={form.data.title}
                    onChange={(e) => form.setData('title', e.target.value)}
                />
                <InputError message={errors.title} />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div className="grid gap-2">
                    <Label htmlFor="ev-kind">{t('Type')}</Label>
                    <NativeSelect
                        id="ev-kind"
                        value={form.data.kind}
                        onChange={(e) =>
                            form.setData(
                                'kind',
                                e.target.value as 'event' | 'deadline',
                            )
                        }
                    >
                        <option value="event">{t('Event')}</option>
                        <option value="deadline">{t('Deadline')}</option>
                    </NativeSelect>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="ev-entity">{t('For')}</Label>
                    <NativeSelect
                        id="ev-entity"
                        value={form.data.entity_id}
                        onChange={(e) =>
                            form.setData('entity_id', e.target.value)
                        }
                    >
                        {canAddGroupEvent && (
                            <option value="">{t('All companies')}</option>
                        )}
                        {entities.map((e) => (
                            <option key={e.id} value={e.id}>
                                {e.name}
                            </option>
                        ))}
                    </NativeSelect>
                    <InputError message={errors.entity_id} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="ev-start">{t('From')}</Label>
                    <Input
                        id="ev-start"
                        type="date"
                        value={form.data.start_date}
                        onChange={(e) =>
                            form.setData('start_date', e.target.value)
                        }
                    />
                    <InputError message={errors.start_date} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="ev-end">{t('To (optional)')}</Label>
                    <Input
                        id="ev-end"
                        type="date"
                        min={form.data.start_date}
                        value={form.data.end_date}
                        onChange={(e) =>
                            form.setData('end_date', e.target.value)
                        }
                    />
                    <InputError message={errors.end_date} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="ev-time">{t('Time (optional)')}</Label>
                    <Input
                        id="ev-time"
                        type="time"
                        value={form.data.time}
                        onChange={(e) => form.setData('time', e.target.value)}
                    />
                    <InputError message={errors.time} />
                </div>
                <label className="flex items-center gap-2 self-end pb-2 text-sm">
                    <Checkbox
                        checked={form.data.recurring}
                        onCheckedChange={(v) =>
                            form.setData('recurring', v === true)
                        }
                    />
                    {t('Every year')}
                </label>
            </div>
            <div className="grid gap-2">
                <Label htmlFor="ev-desc">{t('Description')}</Label>
                <Textarea
                    id="ev-desc"
                    rows={3}
                    value={form.data.description}
                    onChange={(e) =>
                        form.setData('description', e.target.value)
                    }
                />
            </div>
            <DialogFooter className="gap-2 sm:justify-between">
                {event ? (
                    <ConfirmButton
                        variant="ghost"
                        title={t('Delete this event?')}
                        description={t('It leaves everyone’s calendar.')}
                        confirmLabel={t('Delete')}
                        onConfirm={() =>
                            action.delete(
                                calendarRoutes.events.destroy.url(event.id),
                                { onSuccess: onDone },
                            )
                        }
                    >
                        <Trash2 />
                        {t('Delete')}
                    </ConfirmButton>
                ) : (
                    <span />
                )}
                <Button type="submit" disabled={form.processing}>
                    {t('Save')}
                </Button>
            </DialogFooter>
        </form>
    );
}

PeopleCalendar.layout = {
    breadcrumbs: [{ title: 'Calendar', href: calendar() }],
};
