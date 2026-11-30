import { Head, router, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { RefreshCw } from 'lucide-react';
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

type Props = {
    date: string;
    reportingCurrency: string;
    rows: Row[];
    canEdit: boolean;
};

export default function ExchangeRatesPage({
    date,
    reportingCurrency,
    rows,
    canEdit,
}: Props) {
    const { t, locale } = useTrans();
    const form = useForm({
        date,
        currency_code: rows[0]?.code ?? 'USD',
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
                        'Fetched daily: ECB for fiat, the National Bank of Ukraine for UAH, CoinGecko for crypto. A manual rate always wins.',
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

                {canEdit && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Enter a rate')}</CardTitle>
                            <CardDescription>
                                {t(
                                    'As banks quote it: how many units one euro buys.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form
                                onSubmit={submit}
                                className="grid items-end gap-3 sm:grid-cols-[10rem_10rem_1fr_auto]"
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
                                    <Label htmlFor="rate-value">
                                        {t('1 EUR = ? :currency', {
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
