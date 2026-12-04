import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { describe, expect, it } from 'vite-plus/test';
import { invoiceTotals, lineNet, scaled, unscaled } from './invoice-math';

describe('invoice math', () => {
    it('reads decimal input with a dot or a comma', () => {
        expect(scaled('12,5')).toBe(12_500_000n);
        expect(scaled('-0.000001')).toBe(-1n);
        expect(scaled('abc')).toBeNull();
        expect(scaled('')).toBeNull();
    });

    it('rounds half away from zero at the currency precision', () => {
        expect(unscaled(1_005_000n)).toBe('1.01');
        expect(unscaled(-1_005_000n)).toBe('-1.01');
        expect(unscaled(-1n)).toBe('0.00');
        expect(unscaled(123_456_789n, 0)).toBe('123.');
    });

    it('treats an empty quantity as one', () => {
        expect(lineNet({ quantity: '', unit_price: '10' })).toBe(10_000_000n);
        expect(lineNet({ quantity: '2', unit_price: '' })).toBeNull();
    });

    it('totals an empty form, and charges only standard and reduced rates', () => {
        expect(invoiceTotals([], [])).toEqual({
            net: '0.00',
            tax: '0.00',
            total: '0.00',
        });

        const rates = [
            { id: 1, rate: '23', kind: 'standard' },
            { id: 2, rate: '0', kind: 'reverse_charge' },
        ];
        expect(
            invoiceTotals(
                [
                    { quantity: '3', unit_price: '33.33', tax_rate_id: '1' },
                    { quantity: '1', unit_price: '100', tax_rate_id: '2' },
                    { quantity: '1', unit_price: '', tax_rate_id: '1' },
                ],
                rates,
            ),
        ).toEqual({ net: '199.99', tax: '23.00', total: '222.99' });
    });

    // The React Compiler turns BigInt literals inside components into
    // `undefined` (a blank invoice form in production). Keep them in lib/.
    it('keeps BigInt literals out of components and pages', () => {
        const files = (dir: string): string[] =>
            readdirSync(dir).flatMap((name) => {
                const path = join(dir, name);

                return statSync(path).isDirectory()
                    ? files(path)
                    : path.endsWith('.tsx')
                      ? [path]
                      : [];
            });
        const offenders = ['resources/js/pages', 'resources/js/components']
            .flatMap(files)
            .filter((f) => /[^\w.]\d+n\b/.test(readFileSync(f, 'utf8')));
        expect(offenders).toEqual([]);
    });
});
