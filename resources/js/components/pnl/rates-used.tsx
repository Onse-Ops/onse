import { useTrans } from '@/hooks/use-trans';
import { formatMonth } from '@/lib/intl';
import { formatValue } from '@/lib/money';

export type RateUsed = {
    from: string;
    to: string;
    month: string;
    rate: string;
    basis: 'average' | 'closing';
    days: number;
};

/** The exchange rates a P&L view converted with, one per month and pair. */
export function RatesUsed({ rates }: { rates: RateUsed[] }) {
    const { t, locale } = useTrans();

    if (rates.length === 0) {
        return null;
    }

    const fallback = rates.some((r) => r.basis === 'closing');

    return (
        <details className="max-w-5xl text-sm text-muted-foreground">
            <summary className="cursor-pointer select-none">
                {fallback
                    ? t(
                          'Converted at monthly average rates; some months use the closing rate',
                      )
                    : t('Converted at monthly average rates')}
            </summary>
            <table className="mt-2 tabular-nums">
                <tbody>
                    {rates.map((r) => (
                        <tr key={`${r.month}-${r.from}-${r.to}`}>
                            <td className="py-0.5 pr-4">
                                {formatMonth(r.month, locale)}
                            </td>
                            <td className="pr-4 font-mono">
                                1 {r.from} ={' '}
                                {formatValue(r.rate, null, locale, {
                                    minDecimals: 2,
                                    maxDecimals: 6,
                                })}{' '}
                                {r.to}
                            </td>
                            <td>
                                {r.basis === 'average'
                                    ? t('Average of :days days', {
                                          days: String(r.days),
                                      })
                                    : t(
                                          'Closing rate (too few daily rates for an average)',
                                      )}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </details>
    );
}
