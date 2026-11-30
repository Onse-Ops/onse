import { Head, router } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Lock, LockOpen } from 'lucide-react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { EntityPicker } from '@/components/finance/entity-picker';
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
import { monthName } from '@/lib/intl';
import periods from '@/routes/finance/periods';

type Month = {
    month: string;
    locked: boolean;
    lockedAt: string | null;
    lockedBy: string | null;
    posted: number;
    drafts: number;
};

type Props = {
    entity: { id: number; code: string; name: string };
    entities: { id: number; code: string; name: string }[];
    year: number;
    months: Month[];
    canLock: boolean;
    canUnlock: boolean;
};

export default function Periods({
    entity,
    entities,
    year,
    months,
    canLock,
    canUnlock,
}: Props) {
    const { t, locale } = useTrans();
    const thisYear = new Date().getFullYear();

    return (
        <>
            <Head title={t('Accounting periods')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Accounting periods')}
                    description={t(
                        'Close a month once its books are final. Nothing can be posted into a closed month; reopening needs an owner.',
                    )}
                    actions={
                        <>
                            <EntityPicker
                                entities={entities}
                                value={entity.id}
                                url={periods.index().url}
                                query={{ year }}
                            />
                            <NativeSelect
                                aria-label={t('Year')}
                                className="w-28"
                                value={year}
                                onChange={(e) =>
                                    router.get(
                                        periods.index().url,
                                        {
                                            entity: entity.id,
                                            year: e.target.value,
                                        },
                                        { preserveState: true },
                                    )
                                }
                            >
                                {Array.from(
                                    { length: 6 },
                                    (_, i) => thisYear + 1 - i,
                                ).map((y) => (
                                    <option key={y} value={y}>
                                        {y}
                                    </option>
                                ))}
                            </NativeSelect>
                        </>
                    }
                />
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Month')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Posted')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('Drafts')}
                                </TableHead>
                                <TableHead>{t('Status')}</TableHead>
                                <TableHead className="w-32" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {months.map((m, i) => (
                                <TableRow key={m.month}>
                                    <TableCell className="capitalize">
                                        {monthName(i + 1, locale)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {m.posted}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {m.drafts > 0 ? (
                                            <Badge variant="outline">
                                                {m.drafts}
                                            </Badge>
                                        ) : (
                                            0
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {m.locked ? (
                                            <span className="text-sm">
                                                <Badge variant="secondary">
                                                    {t('Closed')}
                                                </Badge>{' '}
                                                <span className="text-xs text-muted-foreground">
                                                    {m.lockedBy} ·{' '}
                                                    {formatDateTime(
                                                        m.lockedAt,
                                                        locale,
                                                    )}
                                                </span>
                                            </span>
                                        ) : (
                                            <Badge variant="outline">
                                                {t('Open')}
                                            </Badge>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {!m.locked && canLock && (
                                            <ConfirmButton
                                                variant="outline"
                                                size="sm"
                                                title={t('Close :month?', {
                                                    month: m.month,
                                                })}
                                                description={
                                                    m.drafts > 0
                                                        ? t(
                                                              'This month still has drafts; they cannot be posted with this date once it is closed.',
                                                          )
                                                        : t(
                                                              'Postings dated in this month will be refused.',
                                                          )
                                                }
                                                confirmLabel={t('Close month')}
                                                onConfirm={() =>
                                                    action.post(
                                                        periods.lock.url(
                                                            entity.id,
                                                        ),
                                                        { month: m.month },
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                <Lock />
                                                {t('Close')}
                                            </ConfirmButton>
                                        )}
                                        {m.locked && canUnlock && (
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    action.post(
                                                        periods.unlock.url(
                                                            entity.id,
                                                        ),
                                                        { month: m.month },
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                <LockOpen />
                                                {t('Reopen')}
                                            </Button>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>
        </>
    );
}

Periods.layout = {
    breadcrumbs: [{ title: 'Accounting periods', href: periods.index() }],
};
