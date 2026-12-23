import { Head, Link } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatAmount, isZero } from '@/lib/money';
import { cn } from '@/lib/utils';
import rulesRoutes from '@/routes/finance/rules';

type Rule = {
    id: number;
    name: string;
    description: string | null;
    entity: string;
    currency: string;
    version: number;
    isActive: boolean;
    approvalLimit: string | null;
    sharedWith: string[];
    entries: number;
    can: { use: boolean; edit: boolean };
};

export default function PostingRules({
    rules,
    canCreate,
}: {
    rules: Rule[];
    canCreate: boolean;
}) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={t('Posting rules')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Posting rules')}
                    description={t(
                        'Set up a difficult recording once: which fields the form asks for and which accounts they go to. Anyone who may use it then fills in the form.',
                    )}
                    actions={
                        canCreate && (
                            <Button asChild>
                                <Link href={rulesRoutes.create()}>
                                    <Plus />
                                    {t('Add rule')}
                                </Link>
                            </Button>
                        )
                    }
                />
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Rule')}</TableHead>
                                <TableHead>{t('Second approval')}</TableHead>
                                <TableHead>{t('Shared with')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Entries')}
                                </TableHead>
                                <TableHead className="w-40" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rules.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {canCreate
                                            ? t(
                                                  'No rules yet. Start with a ready-made one, or open a posted entry and choose “Make a rule”.',
                                              )
                                            : t('No rules yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {rules.map((r) => (
                                <TableRow
                                    key={r.id}
                                    className={cn(
                                        !r.isActive && 'text-muted-foreground',
                                    )}
                                >
                                    <TableCell>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="font-medium">
                                                {r.name}
                                            </span>
                                            <Badge variant="outline">
                                                {r.entity}
                                            </Badge>
                                            {!r.isActive && (
                                                <Badge variant="outline">
                                                    {t('Off')}
                                                </Badge>
                                            )}
                                        </div>
                                        {r.description && (
                                            <div className="text-xs text-muted-foreground">
                                                {r.description}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {r.approvalLimit === null
                                            ? '—'
                                            : isZero(r.approvalLimit)
                                              ? t('Always')
                                              : t('Above :amount', {
                                                    amount: formatAmount(
                                                        r.approvalLimit,
                                                        r.currency,
                                                        locale,
                                                    ),
                                                })}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {r.sharedWith.join(', ') || '—'}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {r.entries}
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex justify-end gap-1">
                                            {r.can.use && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    asChild
                                                >
                                                    <Link
                                                        href={rulesRoutes.entries.create(
                                                            r.id,
                                                        )}
                                                    >
                                                        {t('Record')}
                                                    </Link>
                                                </Button>
                                            )}
                                            {r.can.edit && (
                                                <Button
                                                    size="icon"
                                                    variant="ghost"
                                                    aria-label={t(
                                                        'Edit :name',
                                                        { name: r.name },
                                                    )}
                                                    asChild
                                                >
                                                    <Link
                                                        href={rulesRoutes.edit(
                                                            r.id,
                                                        )}
                                                    >
                                                        <Pencil />
                                                    </Link>
                                                </Button>
                                            )}
                                        </div>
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

PostingRules.layout = {
    breadcrumbs: [{ title: 'Posting rules', href: rulesRoutes.index() }],
};
