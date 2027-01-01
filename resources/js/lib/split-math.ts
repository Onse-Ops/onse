/** Crypto amounts have up to 18 decimals, and the parts must fit exactly. */
const DECIMALS = 18;

/** "20,5" → whole number of 10^-18, or null when it isn't a plain amount. */
function units(value: string): bigint | null {
    const match = /^(-?)(\d+)(?:[.,](\d{1,18}))?$/.exec(value.trim());
    if (match === null) {
        return null;
    }
    const digits = BigInt(match[2] + (match[3] ?? '').padEnd(DECIMALS, '0'));

    return match[1] ? -digits : digits;
}

/** The reverse, without trailing zeros: "12.5". */
function text(value: bigint): string {
    const digits = (value < 0n ? -value : value)
        .toString()
        .padStart(DECIMALS + 1, '0');
    const fraction = digits.slice(-DECIMALS).replace(/0+$/, '');

    return `${value < 0n ? '-' : ''}${digits.slice(0, -DECIMALS)}${fraction && `.${fraction}`}`;
}

/**
 * What is left of a line once its parts are taken off. A part not filled in
 * yet counts as nothing; null when one isn't an amount above zero. Kept
 * outside components like invoice-math (BigInt and the React Compiler).
 */
export function splitLeft(total: string, parts: string[]): string | null {
    const whole = units(total);
    if (whole === null) {
        return null;
    }
    let left = whole < 0n ? -whole : whole;
    for (const part of parts) {
        if (part.trim() === '') {
            continue;
        }
        const n = units(part);
        if (n === null || n <= 0n) {
            return null;
        }
        left -= n;
    }

    return text(left);
}
