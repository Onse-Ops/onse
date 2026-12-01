import { useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import exchangeRates from '@/routes/finance/exchange-rates';

/**
 * Shown under any page whose action failed for want of an exchange rate
 * (`missing_rate` = "RUB|2026-10-31"): type the rate here and repeat the
 * action, instead of leaving for the Exchange rates screen.
 */
export function MissingRateFix() {
    const { t } = useTrans();
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [currency, date] = (errors.missing_rate ?? '').split('|');
    const form = useForm({
        currency_code: currency ?? '',
        date: date ?? '',
        per_eur: '',
    });

    if (!currency || !date) {
        return null;
    }

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({ ...d, currency_code: currency, date }));
        form.post(exchangeRates.store.url(), {
            preserveScroll: true,
            preserveState: true,
        });
    };

    return (
        <form
            onSubmit={submit}
            className="mx-4 mt-4 grid gap-2 rounded-lg border border-amber-500/40 bg-amber-500/5 p-4 md:mx-6"
        >
            <Label htmlFor="missing-rate" className="leading-snug">
                {t(
                    'No :currency rate for :date. Enter it here, then repeat what you were doing.',
                    { currency, date },
                )}
            </Label>
            <div className="flex flex-wrap items-center gap-2 text-sm">
                <span>1 EUR =</span>
                <Input
                    id="missing-rate"
                    inputMode="decimal"
                    className="w-36"
                    value={form.data.per_eur}
                    onChange={(e) => form.setData('per_eur', e.target.value)}
                    placeholder="92.5"
                    required
                />
                <span>{currency}</span>
                <Button type="submit" size="sm" disabled={form.processing}>
                    {t('Save rate')}
                </Button>
            </div>
            <InputError message={form.errors.per_eur} />
        </form>
    );
}
