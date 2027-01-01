import { Head, router, usePage } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Money } from '@/components/money';
import { CheckCircle2, Lock, Save, Trash2, Undo2, Wand2 } from 'lucide-react';
import { useMemo, useState } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { HistoryButton } from '@/components/activity/activity-card';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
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
import { monthName } from '@/lib/intl';
import { formatNumber, sumDecimals } from '@/lib/money';
import budgets from '@/routes/budgets';
import { Combobox } from '@/components/ui/combobox';

type Props = {
    version: {
        id: number;
        year: number;
        name: string;
        status: string;
        statusLabel: string;
    };
    entities: { id: number; code: string; name: string }[];
    entity: { id: number; code: string; currency: string };
    months: string[];
    lines: {
        id: number;
        name: string;
        kind: 'line' | 'subtotal';
        type: 'revenue' | 'expense';
    }[];
    amounts: Record<string, Record<string, string>>;
    can: { edit: boolean; approve: boolean };
};

export default function BudgetShow({
    version,
    entities,
    entity,
    months,
    lines,
    amounts,
    can,
}: Props) {
    const { t, locale } = useTrans();
    const on = useModules();
    const errors = usePage().props.errors as Record<string, string>;
    const [edits, setEdits] = useState<Record<string, Record<string, string>>>(
        {},
    );
    const [helper, setHelper] = useState({
        action: 'spread',
        pnl_line_id: String(lines.find((l) => l.kind === 'line')?.id ?? ''),
        annual: '',
        percent: '',
    });
    const value = (lineId: number, m: string) =>
        edits[lineId]?.[m] ?? amounts[lineId]?.[m] ?? '';
    const dirty = Object.keys(edits).length > 0;

    // Subtotals: running income − costs of the lines above.
    const totals = useMemo(() => {
        const out: Record<number, Record<string, string>> = {};
        const running: Record<string, string> = Object.fromEntries(
            months.map((m) => [m, '0']),
        );
        for (const l of lines) {
            if (l.kind === 'subtotal') {
                out[l.id] = { ...running };
                continue;
            }
            for (const m of months) {
                const v = value(l.id, m) || '0';
                running[m] = sumDecimals([
                    running[m],
                    l.type === 'revenue' ? v : `-${v}`.replace('--', ''),
                ]);
            }
        }

        return out;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [edits, amounts, lines, months]);

    const save = () =>
        action.put(
            budgets.save.url(version.id),
            { entity_id: entity.id, cells: edits },
            { preserveScroll: true, onSuccess: () => setEdits({}) },
        );

    const apply = () =>
        action.post(
            budgets.apply.url(version.id),
            {
                entity_id: entity.id,
                ...helper,
                pnl_line_id: helper.pnl_line_id || null,
            },
            { preserveScroll: true },
        );

    const status = (to: string) =>
        action.post(
            budgets.status.url(version.id),
            { status: to },
            { preserveScroll: true },
        );

    return (
        <>
            <Head title={version.name} />
            <div className="flex flex-col gap-4 p-4">
                <PageHeader
                    title={version.name}
                    description={t(':entity, amounts in :currency', {
                        entity: entity.code,
                        currency: entity.currency,
                    })}
                    actions={
                        <>
                            <HistoryButton
                                subject={`BudgetVersion:${version.id}`}
                            />
                            <Badge
                                variant={
                                    version.status === 'draft'
                                        ? 'outline'
                                        : 'secondary'
                                }
                            >
                                {version.statusLabel}
                            </Badge>
                            {can.approve && version.status === 'draft' && (
                                <ConfirmButton
                                    variant="outline"
                                    title={t('Delete this budget?')}
                                    description={t(
                                        'This deletes the draft with its amounts for every entity. It cannot be undone.',
                                    )}
                                    confirmLabel={t('Delete budget')}
                                    onConfirm={() =>
                                        action.delete(
                                            budgets.destroy.url(version.id),
                                        )
                                    }
                                >
                                    <Trash2 />
                                    {t('Delete')}
                                </ConfirmButton>
                            )}
                            {can.approve && version.status === 'draft' && (
                                <Button
                                    variant="outline"
                                    onClick={() => status('approved')}
                                >
                                    <CheckCircle2 />
                                    {t('Approve')}
                                </Button>
                            )}
                            {can.approve && version.status === 'approved' && (
                                <>
                                    <Button
                                        variant="outline"
                                        onClick={() => status('draft')}
                                    >
                                        <Undo2 />
                                        {t('Back to draft')}
                                    </Button>
                                    <ConfirmButton
                                        tone="positive"
                                        title={t('Lock this budget?')}
                                        description={t(
                                            'A locked budget can no longer change.',
                                        )}
                                        confirmLabel={t('Lock')}
                                        onConfirm={() => status('locked')}
                                    >
                                        <Lock />
                                        {t('Lock')}
                                    </ConfirmButton>
                                </>
                            )}
                            {can.edit && (
                                <Button disabled={!dirty} onClick={save}>
                                    <Save />
                                    {t('Save')}
                                </Button>
                            )}
                        </>
                    }
                />
                <div className="flex flex-wrap items-center gap-2">
                    <Combobox
                        aria-label={t('Entity')}
                        disabled={dirty}
                        title={dirty ? t('Save your changes first') : undefined}
                        className="w-56"
                        value={entity.id == null ? '' : String(entity.id)}
                        onChange={(v) =>
                            router.get(
                                budgets.show.url(version.id),
                                { entity: v },
                                { preserveState: false },
                            )
                        }
                        options={entities.map((e) => ({
                            value: String(e.id),
                            label: e.name,
                            hint: e.code,
                        }))}
                    />
                    {can.edit && (
                        <div className="flex flex-wrap items-center gap-2 rounded-md border p-1.5">
                            <NativeSelect
                                aria-label={t('Helper')}
                                value={helper.action}
                                onChange={(e) =>
                                    setHelper({
                                        ...helper,
                                        action: e.target.value,
                                    })
                                }
                            >
                                <option value="spread">
                                    {t('Spread a yearly amount')}
                                </option>
                                <option value="adjust">
                                    {t('Adjust by %')}
                                </option>
                                <option value="from_actuals">
                                    {t('Copy last year’s actuals')}
                                </option>
                                {on('employment') && (
                                    <option value="from_compensation">
                                        {t('Payroll from current pay')}
                                    </option>
                                )}
                            </NativeSelect>
                            {(helper.action === 'spread' ||
                                helper.action === 'adjust') && (
                                <NativeSelect
                                    aria-label={t('Line')}
                                    value={helper.pnl_line_id}
                                    onChange={(e) =>
                                        setHelper({
                                            ...helper,
                                            pnl_line_id: e.target.value,
                                        })
                                    }
                                >
                                    {helper.action === 'adjust' && (
                                        <option value="">
                                            {t('All lines')}
                                        </option>
                                    )}
                                    {lines
                                        .filter((l) => l.kind === 'line')
                                        .map((l) => (
                                            <option key={l.id} value={l.id}>
                                                {l.name}
                                            </option>
                                        ))}
                                </NativeSelect>
                            )}
                            {helper.action === 'spread' && (
                                <Input
                                    aria-label={t('Yearly amount')}
                                    className="w-32"
                                    inputMode="decimal"
                                    placeholder={t('Yearly amount')}
                                    value={helper.annual}
                                    onChange={(e) =>
                                        setHelper({
                                            ...helper,
                                            annual: e.target.value,
                                        })
                                    }
                                />
                            )}
                            {helper.action === 'adjust' && (
                                <Input
                                    aria-label={t('Percent')}
                                    className="w-24"
                                    inputMode="decimal"
                                    placeholder="+5"
                                    value={helper.percent}
                                    onChange={(e) =>
                                        setHelper({
                                            ...helper,
                                            percent: e.target.value,
                                        })
                                    }
                                />
                            )}
                            <Button
                                size="sm"
                                variant="secondary"
                                disabled={dirty}
                                onClick={apply}
                                title={
                                    dirty
                                        ? t('Save your changes first')
                                        : undefined
                                }
                            >
                                <Wand2 />
                                {t('Apply')}
                            </Button>
                        </div>
                    )}
                </div>
                <InputError
                    message={
                        errors.status ??
                        errors.cells ??
                        errors.annual ??
                        errors.percent ??
                        errors.pnl_line_id ??
                        Object.entries(errors).find(([k]) =>
                            k.startsWith('cells'),
                        )?.[1]
                    }
                />

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead className="sticky left-0 bg-background">
                                    {t('Line')}
                                </TableHead>
                                {months.map((m) => (
                                    <TableHead
                                        key={m}
                                        className="text-right whitespace-nowrap"
                                    >
                                        {monthName(
                                            Number(m.slice(5)),
                                            locale,
                                        ).slice(0, 3)}{' '}
                                        {m.slice(2, 4)}
                                    </TableHead>
                                ))}
                                <TableHead className="text-right">
                                    {t('Year')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {lines.map((l) => {
                                const row =
                                    l.kind === 'subtotal'
                                        ? (totals[l.id] ?? {})
                                        : null;
                                const yearTotal = sumDecimals(
                                    months.map(
                                        (m) =>
                                            (row ? row[m] : value(l.id, m)) ||
                                            '0',
                                    ),
                                );

                                return (
                                    <TableRow
                                        key={l.id}
                                        className={
                                            l.kind === 'subtotal'
                                                ? 'bg-muted/50 font-semibold'
                                                : ''
                                        }
                                    >
                                        <TableCell className="sticky left-0 bg-background whitespace-nowrap">
                                            {l.name}
                                        </TableCell>
                                        {months.map((m) => (
                                            <TableCell
                                                key={m}
                                                className="p-1 text-right tabular-nums"
                                            >
                                                {row ? (
                                                    formatNumber(
                                                        row[m],
                                                        locale,
                                                        0,
                                                    )
                                                ) : can.edit ? (
                                                    <Input
                                                        aria-label={`${l.name} ${m}`}
                                                        className="h-8 w-24 text-right"
                                                        inputMode="decimal"
                                                        value={value(l.id, m)}
                                                        onChange={(e) =>
                                                            setEdits((x) => ({
                                                                ...x,
                                                                [l.id]: {
                                                                    ...x[l.id],
                                                                    [m]: e
                                                                        .target
                                                                        .value,
                                                                },
                                                            }))
                                                        }
                                                    />
                                                ) : value(l.id, m) ? (
                                                    formatNumber(
                                                        value(l.id, m),
                                                        locale,
                                                        0,
                                                    )
                                                ) : (
                                                    '—'
                                                )}
                                            </TableCell>
                                        ))}
                                        <TableCell className="text-right font-medium tabular-nums">
                                            <Money
                                                value={yearTotal}
                                                maxDecimals={0}
                                            />
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                </div>
            </div>
        </>
    );
}

BudgetShow.layout = {
    breadcrumbs: [{ title: 'Budgets', href: budgets.index() }],
};
