import { Head, router } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { formatDateTime } from '@/lib/format';
import { auditLog } from '@/routes/admin';
import type { Paginated } from '@/types';

type Json = Record<string, unknown>;

type ActivityRow = {
    id: number;
    at: string | null;
    log: string | null;
    event: string | null;
    description: string;
    causer: { id: number; name: string } | null;
    subject: { type: string; id: number; label: string | null } | null;
    changes: { attributes?: Json; old?: Json } | null;
    properties: Json | null;
};

type Filters = {
    log: string | null;
    causer: number | null;
    event: string | null;
};

type Props = {
    activities: Paginated<ActivityRow>;
    filters: Filters;
    logs: string[];
    users: { id: number; name: string }[];
};

function show(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return typeof value === 'string' ? value : JSON.stringify(value);
}

export default function AuditLog({ activities, filters, logs, users }: Props) {
    const { t, locale } = useTrans();
    const [open, setOpen] = useState<number | null>(null);

    const eventLabels: Record<string, string> = {
        created: t('Created'),
        updated: t('Updated'),
        deleted: t('Deleted'),
        login: t('Signed in'),
        login_failed: t('Sign-in failed'),
        logout: t('Signed out'),
        roles_changed: t('Roles changed'),
        permissions_changed: t('Permissions changed'),
        owner_retained: t('Owner kept'),
        logo_updated: t('Logo updated'),
        logo_removed: t('Logo removed'),
        sensitive_updated: t('Personal identifiers changed'),
        draft_created: t('Draft created'),
        draft_updated: t('Draft updated'),
        draft_deleted: t('Draft deleted'),
        journal_posted: t('Entry posted'),
        journal_reversed: t('Entry reversed'),
        attachment_added: t('File attached'),
        period_locked: t('Month closed'),
        period_unlocked: t('Month reopened'),
        chart_installed: t('Chart of accounts installed'),
        settings_updated: t('Settings changed'),
    };
    const logLabels: Record<string, string> = {
        auth: t('Authentication'),
        admin: t('Administration'),
        rbac: t('Access control'),
        finance: t('Finance'),
    };

    const apply = (next: Partial<Filters>) => {
        router.get(
            auditLog().url,
            { ...filters, ...next },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title={t('Audit log')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Audit log')}
                    description={t('Who changed what, and when.')}
                />

                <div className="flex flex-wrap gap-2">
                    <NativeSelect
                        aria-label={t('Area')}
                        className="w-48"
                        value={filters.log ?? ''}
                        onChange={(e) => apply({ log: e.target.value || null })}
                    >
                        <option value="">{t('All areas')}</option>
                        {logs.map((log) => (
                            <option key={log} value={log}>
                                {logLabels[log] ?? log}
                            </option>
                        ))}
                    </NativeSelect>
                    <NativeSelect
                        aria-label={t('User')}
                        className="w-56"
                        value={filters.causer ?? ''}
                        onChange={(e) =>
                            apply({
                                causer: e.target.value
                                    ? Number(e.target.value)
                                    : null,
                            })
                        }
                    >
                        <option value="">{t('All users')}</option>
                        {users.map((u) => (
                            <option key={u.id} value={u.id}>
                                {u.name}
                            </option>
                        ))}
                    </NativeSelect>
                    <NativeSelect
                        aria-label={t('Event')}
                        className="w-48"
                        value={filters.event ?? ''}
                        onChange={(e) =>
                            apply({ event: e.target.value || null })
                        }
                    >
                        <option value="">{t('All events')}</option>
                        {Object.entries(eventLabels).map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </NativeSelect>
                </div>

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('When')}</TableHead>
                                <TableHead>{t('Event')}</TableHead>
                                <TableHead>{t('By')}</TableHead>
                                <TableHead>{t('Subject')}</TableHead>
                                <TableHead className="w-20" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {activities.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('Nothing recorded yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {activities.data.map((a) => {
                                const event = a.event ?? a.description;
                                const isOpen = open === a.id;

                                return (
                                    <Fragment key={a.id}>
                                        <TableRow>
                                            <TableCell className="whitespace-nowrap text-muted-foreground tabular-nums">
                                                {formatDateTime(a.at, locale)}
                                            </TableCell>
                                            <TableCell>
                                                <Badge
                                                    variant={
                                                        event === 'login_failed'
                                                            ? 'destructive'
                                                            : 'secondary'
                                                    }
                                                >
                                                    {eventLabels[event] ??
                                                        event}
                                                </Badge>
                                            </TableCell>
                                            <TableCell>
                                                {a.causer?.name ?? t('System')}
                                            </TableCell>
                                            <TableCell>
                                                {a.subject ? (
                                                    <>
                                                        {a.subject.label ??
                                                            `#${a.subject.id}`}
                                                        <span className="ml-1 text-xs text-muted-foreground">
                                                            {a.subject.type}
                                                        </span>
                                                    </>
                                                ) : (
                                                    show(a.properties?.email)
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    aria-expanded={isOpen}
                                                    onClick={() =>
                                                        setOpen(
                                                            isOpen
                                                                ? null
                                                                : a.id,
                                                        )
                                                    }
                                                >
                                                    {isOpen
                                                        ? t('Hide')
                                                        : t('Details')}
                                                </Button>
                                            </TableCell>
                                        </TableRow>
                                        {isOpen && (
                                            <TableRow className="bg-muted/30 hover:bg-muted/30">
                                                <TableCell colSpan={5}>
                                                    <ActivityDetails
                                                        activity={a}
                                                    />
                                                </TableCell>
                                            </TableRow>
                                        )}
                                    </Fragment>
                                );
                            })}
                        </TableBody>
                    </Table>
                </div>

                <Pagination page={activities} />
            </div>
        </>
    );
}

function ActivityDetails({ activity }: { activity: ActivityRow }) {
    const { t } = useTrans();
    const attributes = activity.changes?.attributes ?? {};
    const old = activity.changes?.old ?? {};
    const changedKeys = Object.keys(attributes);
    const {
        old: propsOld,
        new: propsNew,
        ...otherProps
    } = activity.properties ?? {};

    return (
        <div className="space-y-3 text-sm">
            {changedKeys.length > 0 && (
                <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                    {changedKeys.map((key) => (
                        <Fragment key={key}>
                            <dt className="font-mono text-muted-foreground">
                                {key}
                            </dt>
                            <dd>
                                {key in old && (
                                    <>
                                        <span className="text-muted-foreground line-through">
                                            {show(old[key])}
                                        </span>{' '}
                                        →{' '}
                                    </>
                                )}
                                {show(attributes[key])}
                            </dd>
                        </Fragment>
                    ))}
                </dl>
            )}
            {(propsOld !== undefined || propsNew !== undefined) && (
                <div className="grid gap-1">
                    <div>
                        <span className="text-muted-foreground">
                            {t('Before')}:{' '}
                        </span>
                        {show(propsOld)}
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            {t('After')}:{' '}
                        </span>
                        {show(propsNew)}
                    </div>
                </div>
            )}
            {Object.keys(otherProps).length > 0 && (
                <pre className="overflow-x-auto rounded bg-muted p-2 text-xs">
                    {JSON.stringify(otherProps, null, 2)}
                </pre>
            )}
        </div>
    );
}

AuditLog.layout = {
    breadcrumbs: [{ title: 'Audit log', href: auditLog() }],
};
