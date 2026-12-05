/**
 * Pay owed in one currency, sent in another: exact decimal maths on scaled
 * integers (12 decimals), never floats. Kept outside React components: the
 * React Compiler rewrites BigInt literals inside a component body.
 */
const SCALE = 12n;
const UNIT = 10n ** SCALE;

function toScaled(value: string): bigint | null {
    const text = value.trim().replace(',', '.');
    if (!/^-?\d+(\.\d+)?$/.test(text)) {
        return null;
    }
    const negative = text.startsWith('-');
    const [int, frac = ''] = text.replace('-', '').split('.');
    const digits = BigInt(
        int + frac.padEnd(Number(SCALE), '0').slice(0, Number(SCALE)),
    );

    return negative ? -digits : digits;
}

function fromScaled(value: bigint, decimals: number): string {
    const step = 10n ** (SCALE - BigInt(decimals));
    const abs = value < 0n ? -value : value;
    const rounded = ((abs + step / 2n) / step) * step;
    const int = rounded / UNIT;
    const frac = (rounded % UNIT).toString().padStart(Number(SCALE), '0');
    const text = decimals > 0 ? `${int}.${frac.slice(0, decimals)}` : `${int}`;

    return value < 0n && rounded !== 0n ? `-${text}` : text;
}

/** amount × rate, rounded half up to `decimals`; null if either isn't a number. */
export function convert(
    amount: string,
    rate: string | null,
    decimals: number,
): string | null {
    const a = toScaled(amount);
    const r = rate === null ? null : toScaled(rate);
    if (a === null || r === null) {
        return null;
    }

    return fromScaled((a * r) / UNIT, decimals);
}

/**
 * How much of the debt a payment settles: all of it when at least the
 * suggested amount (`owed` × `rate`, rounded) was sent, else `paid` ÷ `rate`.
 */
export function settles(
    paid: string,
    owed: string,
    rate: string | null,
    sendDecimals: number,
    owedDecimals: number,
): string | null {
    const p = toScaled(paid);
    const r = rate === null ? null : toScaled(rate);
    const full = convert(owed, rate, sendDecimals);
    if (p === null || r === null || r === 0n || full === null) {
        return null;
    }
    if (p >= (toScaled(full) ?? 0n)) {
        return fromScaled(toScaled(owed) ?? 0n, owedDecimals);
    }

    return fromScaled((p * UNIT) / r, owedDecimals);
}
