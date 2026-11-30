import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import { fxRate } from '@/routes/finance';

/**
 * Exchange rate from `from` to `to`. Empty = use the stored rate for the date
 * (shown as the placeholder); typing a value overrides it for this entry.
 */
export function RateField({
    id,
    from,
    to,
    date,
    value,
    onChange,
    error,
}: {
    id: string;
    from: string | null;
    to: string | null;
    date: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
}) {
    const { t } = useTrans();
    const [suggested, setSuggested] = useState<string | null>(null);
    const [missing, setMissing] = useState<string | null>(null);

    useEffect(() => {
        if (!from || !to || from === to || !date) {
            return;
        }
        let cancelled = false;
        fetch(fxRate({ query: { from, to, date } }).url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        })
            .then((r) => (r.ok ? r.json() : { rate: null }))
            .then((json: { rate: string | null; message?: string }) => {
                if (!cancelled) {
                    setSuggested(json.rate);
                    setMissing(json.rate ? null : (json.message ?? null));
                }
            })
            .catch(() => undefined);

        return () => {
            cancelled = true;
        };
    }, [from, to, date]);

    if (!from || !to || from === to) {
        return null;
    }

    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>
                {t('Rate: 1 :from = ? :to', { from, to })}
            </Label>
            <Input
                id={id}
                inputMode="decimal"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={suggested ?? t('Enter the rate')}
            />
            {!value && missing && (
                <p className="text-xs text-warning">{missing}</p>
            )}
            {!value && suggested && (
                <p className="text-xs text-muted-foreground">
                    {t('Leave empty to use the stored rate.')}
                </p>
            )}
            <InputError message={error} />
        </div>
    );
}
