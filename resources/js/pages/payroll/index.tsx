import { Head, Link, useForm } from '@inertiajs/react';
import { formatMonth } from '@/lib/intl';
import { Plus } from 'lucide-react';
import type { FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import InputError from '@/components/input-error';
import {
    PayrollProgressNote,
    type PayrollProgress,
} from '@/components/payroll/progress';
import { statusVariant, type PayrollTotal } from '@/components/payroll/status';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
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
import { formatAmount } from '@/lib/money';
import payroll from '@/routes/payroll';
import type { Paginated } from '@/types';
import { Combobox } from '@/components/ui/combobox';

type Run = {
    id: number;
    entity: string;
    period: string;
    status: string;
    statusLabel: string;
    progress: PayrollProgress;
    combined: {
        currency: string;
        net: string;
        missing: string[];
    } | null;
    people: number;
    totals: PayrollTotal[];
};

type Props = {
    runs: Paginated<Run>;
    entities: { id: number; code: string; name: string }[];
    defaults: { entityId: number | null; month: string };
};

export default function PayrollIndex({ runs, entities, defaults }: Props) {
    const { t, locale } = useTrans();
    const form = useForm({
        entity_id: String(defaults.entityId ?? entities[0]?.id ?? ''),
        month: defaults.month,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(payroll.store.url());
    };

    return (
        <>
            <Head title={t('Payroll')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Payroll')}
                    description={t(
                        'Monthly runs drafted from pay records; approval posts the accrual, payments clear it.',
                    )}
                />

                {entities.length > 0 && (
                    <Card>
                        <CardContent className="pt-6">
                            <form
                                onSubmit={submit}
                                className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_12rem_auto] sm:items-end"
                            >
                                <div className="grid min-w-0 gap-2">
                                    <Label htmlFor="entity_id">
                                        {t('Entity')}
                                    </Label>
                                    <Combobox
                                        id="entity_id"
                                        value={String(
                                            form.data.entity_id ?? '',
                                        )}
                                        onChange={(v) =>
                                            form.setData('entity_id', v)
                                        }
                                        options={entities.map((e) => ({
                                            value: String(e.id),
                                            label: e.name,
                                            hint: e.code,
                                        }))}
                                    />
                                </div>
                                <div className="grid min-w-0 gap-2">
                                    <Label htmlFor="month">{t('Month')}</Label>
                                    <Input
                                        id="month"
                                        type="month"
                                        // iOS sizes date inputs by content: keep it in its column.
                                        className="w-full min-w-0 appearance-none"
                                        value={form.data.month}
                                        onChange={(e) =>
                                            form.setData(
                                                'month',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                </div>
                                <Button
                                    type="submit"
                                    className="w-full sm:w-auto"
                                    disabled={form.processing}
                                >
                                    <Plus />
                                    {t('Draft payroll')}
                                </Button>
                                <InputError
                                    className="sm:col-span-3"
                                    message={
                                        (
                                            form.errors as Record<
                                                string,
                                                string | undefined
                                            >
                                        ).period ??
                                        form.errors.month ??
                                        form.errors.entity_id
                                    }
                                />
                            </form>
                        </CardContent>
                    </Card>
                )}

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Month')}</TableHead>
                                <TableHead>{t('Entity')}</TableHead>
                                <TableHead>{t('People')}</TableHead>
                                <TableHead>{t('Net pay')}</TableHead>
                                <TableHead>{t('Status')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {runs.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No payroll runs yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {runs.data.map((r) => (
                                <TableRow key={r.id}>
                                    <TableCell>
                                        <Link
                                            href={payroll.show(r.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {formatMonth(r.period, locale)}
                                        </Link>
                                    </TableCell>
                                    <TableCell>{r.entity}</TableCell>
                                    <TableCell className="tabular-nums">
                                        {r.people}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {r.totals
                                            .map((x) =>
                                                formatAmount(
                                                    x.net,
                                                    x.currency,
                                                    locale,
                                                ),
                                            )
                                            .join(' · ') || '—'}
                                        {r.combined &&
                                            (r.totals.length > 1 ||
                                                r.totals[0]?.currency !==
                                                    r.combined.currency) && (
                                                <div className="text-xs text-muted-foreground">
                                                    {`≈ ${formatAmount(r.combined.net, r.combined.currency, locale)}${r.combined.missing.length ? ` (${t('without :currencies (no rate)', { currencies: r.combined.missing.join(', ') })})` : ''}`}
                                                </div>
                                            )}
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-col items-start gap-1">
                                            <Badge
                                                variant={statusVariant(
                                                    r.status,
                                                )}
                                            >
                                                {r.statusLabel}
                                            </Badge>
                                            <PayrollProgressNote
                                                status={r.status}
                                                progress={r.progress}
                                            />
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                <Pagination page={runs} />
            </div>
        </>
    );
}

PayrollIndex.layout = {
    breadcrumbs: [{ title: 'Payroll', href: payroll.index() }],
};
