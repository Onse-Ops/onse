import { Head, Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useMemo, useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import {
    MissingRates,
    OverviewFilters,
    type OverviewEntityProps,
} from '@/components/finance/overview-filters';
import { Money } from '@/components/money';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatMonth } from '@/lib/intl';
import { cn } from '@/lib/utils';
import reports from '@/routes/finance/reports';

type Row = {
    key: string;
    code: string;
    name: string;
    root: 'revenue' | 'expense' | 'equity' | 'liability' | 'asset';
    parent: string | null;
    depth: number;
    hasChildren: boolean;
    total: string;
    columns: Record<string, string>;
    entries: number;
    links: { entityId: number; accountId: number; entity: string }[];
};

type Props = OverviewEntityProps & {
    report: {
        columns: { key: string; label: string }[];
        granularity: 'month' | 'year';
        rows: Row[];
        currency: string;
        missingRates: string[];
    };
    filters: { entity: number | 'all'; from: string; to: string };
};

export default function Categories({
    report,
    filters,
    entities,
    canConsolidate,
    currency,
}: Props) {
    const { t, locale } = useTrans();
    // Open by default: each section and its categories; subcategories on demand.
    const [open, setOpen] = useState<Set<string>>(
        () =>
            new Set(report.rows.filter((r) => r.depth === 0).map((r) => r.key)),
    );
    const [byPeriod, setByPeriod] = useState(report.columns.length > 1);

    const visible = useMemo(() => {
        const byKey = new Map(report.rows.map((r) => [r.key, r]));
        const shown = (r: Row): boolean =>
            r.parent === null ||
            (open.has(r.parent) && shown(byKey.get(r.parent)!));

        return report.rows.filter(shown);
    }, [report.rows, open]);

    const toggle = (key: string) =>
        setOpen((s) => {
            const next = new Set(s);
            if (next.has(key)) {
                next.delete(key);
            } else {
                next.add(key);
            }

            return next;
        });

    const section: Record<Row['root'], string> = {
        revenue: t('Income'),
        expense: t('Costs'),
        equity: t("Owners' money"),
        liability: t('Debts and obligations'),
        asset: t('Claims and other assets'),
    };
    const columnLabel = (key: string) =>
        report.granularity === 'month' ? formatMonth(key, locale) : key;
    const query = {
        entity: filters.entity,
        from: filters.from,
        to: filters.to,
    };

    return (
        <>
            <Head title={t('Categories')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Categories')}
                    description={t(
                        'Every category and subcategory that moved in the period, in :currency. Click a row to open or close it.',
                        { currency },
                    )}
                />
                <OverviewFilters
                    url={reports.categories().url}
                    query={query}
                    entities={entities}
                    canConsolidate={canConsolidate}
                    currency={currency}
                />

                <div className="flex flex-wrap items-center gap-4">
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() =>
                            setOpen(
                                new Set(
                                    report.rows
                                        .filter((r) => r.hasChildren)
                                        .map((r) => r.key),
                                ),
                            )
                        }
                    >
                        {t('Expand all')}
                    </Button>
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={() => setOpen(new Set())}
                    >
                        {t('Collapse all')}
                    </Button>
                    {report.columns.length > 1 && (
                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="by-period"
                                checked={byPeriod}
                                onCheckedChange={(v) => setByPeriod(v === true)}
                            />
                            <Label htmlFor="by-period" className="text-sm">
                                {report.granularity === 'month'
                                    ? t('By month')
                                    : t('By year')}
                            </Label>
                        </div>
                    )}
                </div>

                {report.rows.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('Nothing was booked in this period.')}
                    </p>
                ) : (
                    <div className="surface overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="sticky left-0 z-10 min-w-72 bg-card">
                                        {t('Category')}
                                    </TableHead>
                                    {byPeriod &&
                                        report.columns.map((c) => (
                                            <TableHead
                                                key={c.key}
                                                className="text-right whitespace-nowrap"
                                            >
                                                {columnLabel(c.key)}
                                            </TableHead>
                                        ))}
                                    <TableHead className="text-right">
                                        {t('Total')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Entries')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {visible.map((r, i) => {
                                    const newSection =
                                        r.depth === 0 &&
                                        (i === 0 ||
                                            visible[i - 1].root !== r.root);

                                    return (
                                        <CategoryRow
                                            key={r.key}
                                            row={r}
                                            heading={
                                                newSection
                                                    ? section[r.root]
                                                    : null
                                            }
                                            span={
                                                (byPeriod
                                                    ? report.columns.length
                                                    : 0) + 3
                                            }
                                            open={open.has(r.key)}
                                            onToggle={() => toggle(r.key)}
                                            columns={
                                                byPeriod
                                                    ? report.columns.map(
                                                          (c) => c.key,
                                                      )
                                                    : []
                                            }
                                            filters={filters}
                                        />
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                )}
                <p className="text-xs text-pretty text-muted-foreground">
                    {t(
                        "Costs and claims read positive as money out, income, owners' money and debts as money in. Bank, cash and wallet accounts are left out: they hold the money rather than say what it was for. Only posted entries count.",
                    )}
                </p>
                <MissingRates rates={report.missingRates} />
            </div>
        </>
    );
}

function CategoryRow({
    row,
    heading,
    span,
    open,
    onToggle,
    columns,
    filters,
}: {
    row: Row;
    heading: string | null;
    span: number;
    open: boolean;
    onToggle: () => void;
    columns: string[];
    filters: { from: string; to: string };
}) {
    const statement = (l: Row['links'][number]) =>
        reports.statement({
            query: {
                entity: l.entityId,
                account: l.accountId,
                from: filters.from,
                to: filters.to,
            },
        });

    return (
        <>
            {heading && (
                <TableRow className="hover:bg-transparent">
                    <TableCell
                        colSpan={span}
                        className="pt-5 text-xs font-medium tracking-wide text-muted-foreground uppercase"
                    >
                        {heading}
                    </TableCell>
                </TableRow>
            )}
            <TableRow
                className={cn(
                    row.hasChildren && 'cursor-pointer',
                    row.depth === 0 && 'font-semibold',
                )}
                onClick={row.hasChildren ? onToggle : undefined}
            >
                <TableCell className="sticky left-0 z-10 bg-card">
                    <div
                        className="flex items-center gap-1"
                        style={{ paddingInlineStart: `${row.depth * 1.25}rem` }}
                    >
                        {row.hasChildren ? (
                            <button
                                type="button"
                                aria-expanded={open}
                                aria-label={row.name}
                                className="-m-1 rounded p-1 hover:bg-muted pointer-coarse:min-h-11 pointer-coarse:min-w-8"
                                onClick={(e) => {
                                    e.stopPropagation();
                                    onToggle();
                                }}
                            >
                                <ChevronRight
                                    className={cn(
                                        'size-4 transition-transform',
                                        open && 'rotate-90',
                                    )}
                                />
                            </button>
                        ) : (
                            <span className="inline-block size-4" />
                        )}
                        <span className="font-mono text-xs text-muted-foreground">
                            {row.code}
                        </span>
                        {!row.hasChildren && row.links.length === 1 ? (
                            <Link
                                href={statement(row.links[0])}
                                className="hover:underline"
                            >
                                {row.name}
                            </Link>
                        ) : (
                            <span>{row.name}</span>
                        )}
                        {!row.hasChildren && row.links.length > 1 && (
                            <span className="flex gap-1 text-xs">
                                {row.links.map((l) => (
                                    <Link
                                        key={l.accountId}
                                        href={statement(l)}
                                        className="font-mono text-muted-foreground hover:underline"
                                    >
                                        {l.entity}
                                    </Link>
                                ))}
                            </span>
                        )}
                    </div>
                </TableCell>
                {columns.map((c) => (
                    <TableCell key={c} className="text-right">
                        <Money value={row.columns[c]} />
                    </TableCell>
                ))}
                <TableCell className="text-right font-medium">
                    <Money value={row.total} />
                </TableCell>
                <TableCell className="text-right text-muted-foreground tabular-nums">
                    {row.entries}
                </TableCell>
            </TableRow>
        </>
    );
}
