/**
 * Invoice totals on scaled integers (6 decimals), so they never go through
 * floats. Kept outside React components on purpose: the React Compiler
 * rewrites BigInt literals inside a component body to `undefined`.
 */
const SCALE = 6n;
const UNIT = 10n ** SCALE;

/** "1 234,5" style input → scaled integer, or null when it isn't a number. */
export function scaled(value: string): bigint | null {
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

/** Scaled integer → decimal string, half away from zero at `decimals`. */
export function unscaled(value: bigint, decimals = 2): string {
    const step = 10n ** (SCALE - BigInt(decimals));
    const abs = value < 0n ? -value : value;
    const rounded = ((abs + step / 2n) / step) * step;
    const int = rounded / UNIT;
    const frac = (rounded % UNIT).toString().padStart(Number(SCALE), '0');
    const text = `${int}.${frac.slice(0, decimals)}`;

    return value < 0n && rounded !== 0n ? `-${text}` : text;
}

/** Quantity (default 1) × unit price, or null while either is not a number. */
export function lineNet(line: {
    quantity: string;
    unit_price: string;
}): bigint | null {
    const q = scaled(line.quantity || '1');
    const p = scaled(line.unit_price);

    return q === null || p === null ? null : (q * p) / UNIT;
}

type TaxRate = { id: number; rate: string; kind: string };

/** Net, tax and total of the lines; only standard and reduced rates charge tax. */
export function invoiceTotals(
    lines: { quantity: string; unit_price: string; tax_rate_id: string }[],
    rates: TaxRate[],
): { net: string; tax: string; total: string } {
    let net = 0n;
    let tax = 0n;
    for (const line of lines) {
        const n = lineNet(line);
        if (n === null) {
            continue;
        }
        net += n;
        const rate = rates.find((r) => String(r.id) === line.tax_rate_id);
        if (rate && (rate.kind === 'standard' || rate.kind === 'reduced')) {
            tax += (n * (scaled(rate.rate) ?? 0n)) / (100n * UNIT);
        }
    }

    return {
        net: unscaled(net),
        tax: unscaled(tax),
        total: unscaled(net + tax),
    };
}
