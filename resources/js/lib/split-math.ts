import { scaled, unscaled } from '@/lib/invoice-math';

/**
 * What is left of a line once its parts are taken off, or null while a part
 * isn't a number above zero. Kept outside components like invoice-math.
 */
export function splitLeft(total: string, parts: string[]): string | null {
    const whole = scaled(total);
    if (whole === null) {
        return null;
    }
    let left = whole < 0n ? -whole : whole;
    for (const part of parts) {
        const n = scaled(part);
        if (n === null || n <= 0n) {
            return null;
        }
        left -= n;
    }

    return plain(unscaled(left, 6));
}

/** "12.500000" → "12.5" */
const plain = (value: string) =>
    value.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
