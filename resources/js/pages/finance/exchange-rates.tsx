import { Head, router, useForm, usePoll } from '@inertiajs/react';
import { action } from '@/lib/action';
import { RefreshCw } from 'lucide-react';
import { useEffect } from 'react';
import type { FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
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
import { formatDate, todayLocal } from '@/lib/intl';
import exchangeRates from '@/routes/finance/exchange-rates';
import { CurrencyPicker } from '@/components/finance/pickers';

type Row = {
    code: string;
    name: string;
    kind: string;
    eurValue: string | null;
    inReporting: string | null;
    source: string | null;
    fromEarlierDay: boolean;
};

type Backfill = {
    state: 'running' | 'done' | 'failed';
    from: string;
    to: string;
    total: number;
    done: number;
    saved: number;
    failed: string[];
    error: string | null;
} | null;

type Props = {
    date: string;
    reportingCurrency: string;
    rows: Row[];
    canEdit: boolean;
    backfill: Backfill;
};

export default function ExchangeRatesPage({
    date,
    reportingCurrency,
    rows,
    canEdit,
    backfill,
}: Props) {
    const { t, locale } = useTrans();
    const form = useForm({
        date,
        currency_code: rows[0]?.code ?? 'USD',
        base: 'EUR',
        per_eur: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(exchangeRates.store.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset('per_eur'),
        });
    };

    return (
        <>
            <Head title={t('Exchange rates')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Exchange rates')}
                    description={t(
                        'Fetched daily: ECB for fiat, the National Bank of Ukraine for UAH, CoinGecko for crypto and for currencies the ECB does not publish (RUB…). A manual rate always wins.',
                    )}
                    actions={
                        <>
                            <Input
                                type="date"
                                aria-label={t('Date')}
                                className="h-9 w-40"
                                value={date}
                                onChange={(e) =>
                                    e.target.value &&
                                    router.get(
                                        exchangeRates.index().url,
                                        { date: e.target.value },
                                        { preserveState: true },
                                    )
                                }
                            />
                            {canEdit && (
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        action.post(
                                            exchangeRates.fetch.url(),
                                            { date },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <RefreshCw />
                                    {t('Fetch now')}
                                </Button>
                            )}
                        </>
                    }
                />

                {canEdit && <LoadPastRates backfill={backfill} />}

                {canEdit && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Enter a rate')}</CardTitle>
                            <CardDescription>
                                {t(
                                    'As banks quote it: how many units one unit of the chosen currency buys (e.g. 1 USDT = 80,5 RUB).',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form
                                onSubmit={submit}
                                className="grid items-end gap-3 sm:grid-cols-[10rem_10rem_7rem_1fr_auto]"
                            >
                                <div className="grid gap-2">
                                    <Label htmlFor="rate-date">
                                        {t('Date')}
                                    </Label>
                                    <Input
                                        id="rate-date"
                                        type="date"
                                        value={form.data.date}
                                        onChange={(e) =>
                                            form.setData('date', e.target.value)
                                        }
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="rate-currency">
                                        {t('Currency')}
                                    </Label>
                                    <CurrencyPicker
                                        id="rate-currency"
                                        currencies={rows.map((r) => r.code)}
                                        value={form.data.currency_code}
                                        onChange={(v) =>
                                            form.setData('currency_code', v)
                                        }
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="rate-base">
                                        {t('Quoted against')}
                                    </Label>
                                    <CurrencyPicker
                                        id="rate-base"
                                        currencies={[
                                            'EUR',
                                            ...rows.map((r) => r.code),
                                        ].filter(
                                            (c) =>
                                                c !== form.data.currency_code,
                                        )}
                                        value={form.data.base}
                                        onChange={(v) =>
                                            form.setData('base', v)
                                        }
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="rate-value">
                                        {t('1 :base = ? :currency', {
                                            base: form.data.base,
                                            currency: form.data.currency_code,
                                        })}
                                    </Label>
                                    <Input
                                        id="rate-value"
                                        inputMode="decimal"
                                        value={form.data.per_eur}
                                        onChange={(e) =>
                                            form.setData(
                                                'per_eur',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                </div>
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    {t('Save')}
                                </Button>
                            </form>
                            <InputError
                                className="mt-2"
                                message={
                                    form.errors.base ??
                                    form.errors.per_eur ??
                                    form.errors.currency_code ??
                                    form.errors.date
                                }
                            />
                        </CardContent>
                    </Card>
                )}

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Currency')}</TableHead>
                                <TableHead className="text-right">
                                    {t('1 unit in EUR')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('1 unit in :currency', {
                                        currency: reportingCurrency,
                                    })}
                                </TableHead>
                                <TableHead>{t('Source')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((r) => (
                                <TableRow key={r.code}>
                                    <TableCell>
                                        <span className="font-mono font-medium">
                                            {r.code}
                                        </span>{' '}
                                        <span className="text-muted-foreground">
                                            {r.name}
                                        </span>
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {r.eurValue
                                            ? formatAmount(
                                                  r.eurValue,
                                                  null,
                                                  locale,
                                                  {
                                                      maxDecimals: 8,
                                                      minDecimals: 2,
                                                  },
                                              )
                                            : '—'}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {r.inReporting
                                            ? formatAmount(
                                                  r.inReporting,
                                                  null,
                                                  locale,
                                                  {
                                                      maxDecimals: 8,
                                                      minDecimals: 2,
                                                  },
                                              )
                                            : '—'}
                                    </TableCell>
                                    <TableCell>
                                        {r.source ? (
                                            <Badge
                                                variant={
                                                    r.source === 'manual'
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {r.source}
                                            </Badge>
                                        ) : r.fromEarlierDay ? (
                                            <span className="text-xs text-muted-foreground">
                                                {t('earlier day')}
                                            </span>
                                        ) : (
                                            <span className="text-xs text-warning">
                                                {t('missing')}
                                            </span>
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

ExchangeRatesPage.layout = {
    breadcrumbs: [{ title: 'Exchange rates', href: exchangeRates.index() }],
};

/** Load a range of past days in the background (the daily job only fetches today). */
function LoadPastRates({ backfill }: { backfill: Backfill }) {
    const { t, locale } = useTrans();
    const today = todayLocal();
    const yearAgo = new Date();
    yearAgo.setDate(yearAgo.getDate() - 364);
    const form = useForm({
        from: todayLocal(yearAgo),
        to: today,
    });
    const running = backfill?.state === 'running';
    const { start, stop } = usePoll(
        3000,
        { only: ['backfill'] },
        { autoStart: false },
    );
    useEffect(() => {
        if (running) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [running, start, stop]);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(exchangeRates.backfill.url(), { preserveScroll: true });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Load past rates')}</CardTitle>
                <CardDescription>
                    {t(
                        'For dates before the daily fetch started, e.g. to approve old payrolls. Runs in the background; crypto and market rates go back one year.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-3">
                <form
                    onSubmit={submit}
                    className="grid items-end gap-3 sm:grid-cols-[10rem_10rem_auto]"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="bf-from">{t('From')}</Label>
                        <Input
                            id="bf-from"
                            type="date"
                            max={today}
                            value={form.data.from}
                            onChange={(e) =>
                                form.setData('from', e.target.value)
                            }
                            required
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="bf-to">{t('To')}</Label>
                        <Input
                            id="bf-to"
                            type="date"
                            max={today}
                            value={form.data.to}
                            onChange={(e) => form.setData('to', e.target.value)}
                            required
                        />
                    </div>
                    <Button type="submit" disabled={form.processing || running}>
                        <RefreshCw />
                        {t('Load rates')}
                    </Button>
                </form>
                <InputError message={form.errors.from ?? form.errors.to} />
                {backfill && (
                    <p className="text-sm text-muted-foreground" role="status">
                        {backfill.state === 'running' &&
                            t('Loading :from – :to: :done of :total days…', {
                                from: formatDate(backfill.from, locale),
                                to: formatDate(backfill.to, locale),
                                done: String(backfill.done),
                                total: String(backfill.total),
                            })}
                        {backfill.state === 'done' &&
                            t('Loaded :from – :to: :saved rates.', {
                                from: formatDate(backfill.from, locale),
                                to: formatDate(backfill.to, locale),
                                saved: String(backfill.saved),
                            })}
                        {backfill.state === 'failed' &&
                            t('Stopped after :done of :total days: :error', {
                                done: String(backfill.done),
                                total: String(backfill.total),
                                error: backfill.error ?? '',
                            })}
                        {backfill.failed.length > 0 &&
                            ` ${t('Some feeds failed: :sources.', { sources: backfill.failed.join(', ') })}`}
                    </p>
                )}
            </CardContent>
        </Card>
    );
}
