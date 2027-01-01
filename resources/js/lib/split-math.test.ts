import { describe, expect, it } from 'vite-plus/test';
import { splitLeft } from './split-math';

describe('splitLeft', () => {
    it('takes the parts off the line, whatever its sign', () => {
        expect(splitLeft('-80.50', ['60', '20,5'])).toBe('0');
        expect(splitLeft('100', ['33.33', '33.33'])).toBe('33.34');
        expect(splitLeft('0.3', ['0.1', '0.2'])).toBe('0');
        expect(splitLeft('100', ['100.01'])).toBe('-0.01');
        expect(splitLeft('100', [])).toBe('100');
    });

    it('keeps every decimal of a crypto amount', () => {
        expect(splitLeft('0.2469134', ['0.1234567', '0.1234567'])).toBe('0');
        expect(splitLeft('0.12345678', ['0.1'])).toBe('0.02345678');
        expect(
            splitLeft('-1.000000000000000001', ['1', '0.000000000000000001']),
        ).toBe('0');
        expect(splitLeft('0.1', ['0.100000000000000001'])).toBe(
            '-0.000000000000000001',
        );
    });

    it('counts a part not filled in yet as nothing', () => {
        expect(splitLeft('100', ['60', ''])).toBe('40');
        expect(splitLeft('100', ['', ' '])).toBe('100');
    });

    it('says nothing while a part is not an amount', () => {
        expect(splitLeft('100', ['50', 'x'])).toBeNull();
        expect(splitLeft('100', ['150', '-50'])).toBeNull();
        expect(splitLeft('100', ['0', '100'])).toBeNull();
    });
});
