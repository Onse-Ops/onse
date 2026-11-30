import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import settings from '@/routes/finance/settings';
import { CurrencyPicker } from '@/components/finance/pickers';

type Props = {
    reportingCurrency: string;
    currencies: { code: string; name: string; is_active: boolean }[];
};

export default function FinanceSettings({
    reportingCurrency,
    currencies,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        reporting_currency: reportingCurrency,
        active_currencies: currencies
            .filter((c) => c.is_active)
            .map((c) => c.code),
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(settings.update.url(), { preserveScroll: true });
    };

    return (
        <>
            <Head title={t('Finance settings')} />
            <form
                onSubmit={submit}
                className="flex max-w-4xl flex-col gap-6 p-4"
            >
                <PageHeader title={t('Finance settings')} />
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Reporting currency')}</CardTitle>
                        <CardDescription>
                            {t(
                                'Holding-wide figures (balances, consolidated reports) are shown in this currency.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="max-w-xs">
                        <CurrencyPicker
                            aria-label={t('Reporting currency')}
                            currencies={currencies.map((c) => c.code)}
                            value={form.data.reporting_currency}
                            onChange={(v) =>
                                form.setData('reporting_currency', v)
                            }
                        />
                        <InputError message={form.errors.reporting_currency} />
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>{t('Currencies in use')}</CardTitle>
                        <CardDescription>
                            {t(
                                'Rates are fetched daily for these. Currencies used by an entity or account always stay on.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        {currencies.map((c) => (
                            <Label
                                key={c.code}
                                className="flex items-center gap-2 font-normal"
                            >
                                <Checkbox
                                    checked={form.data.active_currencies.includes(
                                        c.code,
                                    )}
                                    onCheckedChange={(v) =>
                                        form.setData(
                                            'active_currencies',
                                            v === true
                                                ? [
                                                      ...form.data
                                                          .active_currencies,
                                                      c.code,
                                                  ]
                                                : form.data.active_currencies.filter(
                                                      (x) => x !== c.code,
                                                  ),
                                        )
                                    }
                                />
                                <span className="font-mono">{c.code}</span>
                                <span className="truncate text-xs text-muted-foreground">
                                    {c.name}
                                </span>
                            </Label>
                        ))}
                    </CardContent>
                </Card>
                <div>
                    <Button type="submit" disabled={form.processing}>
                        {t('Save')}
                    </Button>
                </div>
            </form>
        </>
    );
}

FinanceSettings.layout = {
    breadcrumbs: [{ title: 'Finance settings', href: settings.edit() }],
};
