import { useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import { formatDate } from '@/lib/intl';
import exchangeRates from '@/routes/finance/exchange-rates';

/**
 * Shown under any page whose action failed for want of an exchange rate
 * (`missing_rate` = "RUB|2026-10-31|USD,EUR"): type the rate here, quoted
 * against a currency people think in, and repeat the action.
 */
export function MissingRateFix() {
    const { t, locale } = useTrans();
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [currency, date, list] = (errors.missing_rate ?? '').split('|');
    const bases = (list ?? '').split(',').filter(Boolean);
    const form = useForm({ base: '', per_eur: '' });

    if (!currency || !date) {
        return null;
    }
    const base = form.data.base || bases[0] || 'EUR';

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            currency_code: currency,
            date,
            base,
            per_eur: d.per_eur,
        }));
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
                    { currency, date: formatDate(date, locale) },
                )}
            </Label>
            <div className="flex flex-wrap items-center gap-2 text-sm">
                <span>1</span>
                <NativeSelect
                    aria-label={t('Quoted against')}
                    className="w-24"
                    value={base}
                    onChange={(e) => form.setData('base', e.target.value)}
                >
                    {(bases.length ? bases : ['EUR']).map((b) => (
                        <option key={b} value={b}>
                            {b}
                        </option>
                    ))}
                </NativeSelect>
                <span>=</span>
                <Input
                    id="missing-rate"
                    inputMode="decimal"
                    className="w-32"
                    value={form.data.per_eur}
                    onChange={(e) => form.setData('per_eur', e.target.value)}
                    placeholder="80,5"
                    required
                />
                <span>{currency}</span>
                <Button type="submit" size="sm" disabled={form.processing}>
                    {t('Save rate')}
                </Button>
            </div>
            <InputError
                message={
                    (form.errors as Record<string, string | undefined>).base ??
                    form.errors.per_eur
                }
            />
        </form>
    );
}
