const tag = (locale: string) => (locale === 'uk' ? 'uk-UA' : 'en-GB');

/**
 * Format a decimal string for display. Amounts arrive from the server as
 * exact strings; Number() is only used for display grouping, which is safe
 * up to ~15 significant digits (more than any balance we show).
 *
 * Crypto codes (USDT, ETH…) are not ISO currencies for Intl, so the code is
 * appended instead of using `style: currency`.
 */
export type AmountOptions = {
    maxDecimals?: number;
    minDecimals?: number;
    signed?: boolean;
};

export function formatAmount(
    value: string | number | null | undefined,
    currency: string | null,
    locale: string,
    options: AmountOptions = {},
): string {
    const formatted = formatValue(value, currency, locale, options);

    return currency && formatted !== '—'
        ? `${formatted} ${currency}`
        : formatted;
}

/**
 * The number alone, with the decimals of the currency (2 for fiat, up to 8
 * for crypto) and a true minus sign (−) so negatives read at a glance.
 */
export function formatValue(
    value: string | number | null | undefined,
    currency: string | null,
    locale: string,
    options: AmountOptions = {},
): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    const n = Number(value);
    if (!Number.isFinite(n)) {
        return String(value);
    }

    return new Intl.NumberFormat(tag(locale), {
        minimumFractionDigits:
            options.minDecimals ?? (isFiat(currency) ? 2 : 0),
        maximumFractionDigits:
            options.maxDecimals ?? (isFiat(currency) ? 2 : 8),
        signDisplay: options.signed ? 'exceptZero' : 'auto',
    })
        .format(n)
        .replace(/^-/, '\u2212');
}

/** Sign of a decimal string without float maths: -1, 0 or 1. */
export function signOf(value: string | number | null | undefined): -1 | 0 | 1 {
    if (value === null || value === undefined || value === '') {
        return 0;
    }
    const s = String(value).trim();
    if (!/[1-9]/.test(s)) {
        return 0;
    }

    return s.startsWith('-') ? -1 : 1;
}

/** Plain number (no currency), e.g. for table cells under a currency header. */
export function formatNumber(
    value: string | number | null | undefined,
    locale: string,
    maxDecimals = 2,
): string {
    return formatAmount(value, null, locale, {
        maxDecimals,
        minDecimals: Math.min(2, maxDecimals),
    });
}

function isFiat(currency: string | null): boolean {
    return (
        currency !== null &&
        currency.length === 3 &&
        !['BTC', 'ETH', 'TRX', 'BNB', 'POL', 'SOL'].includes(currency)
    );
}

/** Exact check that a decimal string is zero, without float rounding. */
export function isZero(value: string | null | undefined): boolean {
    return !value || /^-?0*(\.0*)?$/.test(value);
}

const SCALE = 18n;
const FACTOR = 10n ** SCALE;

/** Exact decimal string → scaled BigInt (18 places). Invalid input → 0. */
function toScaled(value: string): bigint {
    // Spaces group thousands ("1 000"), as the server accepts.
    const match = /^(-?)(\d*)(?:[.,](\d*))?$/.exec(
        value.replace(/[\s\u00a0]/g, ''),
    );
    if (!match || (match[2] === '' && !match[3])) {
        return 0n;
    }
    const [, sign, whole, fraction = ''] = match;
    const scaled =
        BigInt(whole || '0') * FACTOR +
        BigInt((fraction + '0'.repeat(18)).slice(0, 18) || '0');

    return sign === '-' ? -scaled : scaled;
}

/** Exact sum of decimal strings, returned as a decimal string. */
export function sumDecimals(values: string[]): string {
    const total = values.reduce((acc, v) => acc + toScaled(v), 0n);
    const negative = total < 0n;
    const abs = negative ? -total : total;
    const whole = abs / FACTOR;
    const fraction = (abs % FACTOR)
        .toString()
        .padStart(18, '0')
        .replace(/0+$/, '');

    return `${negative ? '-' : ''}${whole}${fraction ? `.${fraction}` : ''}`;
}
