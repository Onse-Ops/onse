import { useTrans } from '@/hooks/use-trans';
import { type AmountOptions, formatValue, signOf } from '@/lib/money';
import { cn } from '@/lib/utils';

type Props = AmountOptions & {
    value: string | number | null | undefined;
    currency?: string | null;
    /**
     * auto: negatives in red, zeros dimmed; flow: also positives in green
     * (money in vs out); none: plain.
     */
    tone?: 'auto' | 'flow' | 'none';
    /** Hide the currency code (e.g. a column already titled with it). */
    hideCurrency?: boolean;
    className?: string;
};

/**
 * An amount as people who work with numbers expect it: tabular figures, a
 * real minus sign, the currency code quiet next to the figure.
 */
export function Money({
    value,
    currency = null,
    tone = 'auto',
    hideCurrency = false,
    className,
    ...options
}: Props) {
    const { locale } = useTrans();
    // Without a currency (report columns): two decimals unless told otherwise.
    const maxDecimals = options.maxDecimals ?? (currency ? undefined : 2);
    const text = formatValue(value, currency, locale, {
        maxDecimals,
        minDecimals:
            options.minDecimals ??
            (currency ? undefined : Math.min(2, maxDecimals ?? 2)),
        signed: options.signed ?? tone === 'flow',
    });
    const sign = signOf(value);

    return (
        <span
            className={cn(
                'whitespace-nowrap tabular-nums',
                tone !== 'none' && sign < 0 && 'text-negative',
                tone === 'flow' && sign > 0 && 'text-positive',
                sign === 0 && 'text-muted-foreground',
                className,
            )}
        >
            {text}
            {currency && !hideCurrency && text !== '—' && (
                <span className="ms-1 text-[0.78em] font-normal tracking-wide text-muted-foreground">
                    {currency}
                </span>
            )}
        </span>
    );
}
