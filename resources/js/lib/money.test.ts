import { describe, expect, it } from 'vite-plus/test';
import {
    formatAmount,
    formatValue,
    isZero,
    signOf,
    sumDecimals,
} from './money';

describe('formatAmount', () => {
    it('shows fiat with two decimals and the code', () => {
        expect(formatAmount('1234.5', 'EUR', 'en')).toBe('1,234.50 EUR');
    });

    it('keeps crypto precision', () => {
        expect(formatAmount('0.00012345', 'BTC', 'en')).toBe('0.00012345 BTC');
    });

    it('handles empty values', () => {
        expect(formatAmount(null, 'EUR', 'en')).toBe('—');
    });
});

describe('isZero', () => {
    it('recognises zero strings exactly', () => {
        expect(isZero('0')).toBe(true);
        expect(isZero('0.000000000000000000')).toBe(true);
        expect(isZero('0.000000000000000001')).toBe(false);
    });
});

describe('sumDecimals', () => {
    it('adds without floating point error', () => {
        expect(sumDecimals(['0.1', '0.2'])).toBe('0.3');
        expect(sumDecimals(['100.10', '-0.10', '1,5'])).toBe('101.5');
        expect(sumDecimals(['0.000000000000000001', '1'])).toBe(
            '1.000000000000000001',
        );
        expect(sumDecimals(['', 'abc'])).toBe('0');
    });
});

describe('formatValue', () => {
    it('uses a true minus sign and the currency decimals', () => {
        expect(formatValue('-1234.5', 'EUR', 'en')).toBe('\u22121,234.50');
        expect(formatValue('12', 'USDT', 'en')).toBe('12');
        expect(formatValue('5', 'EUR', 'en', { signed: true })).toBe('+5.00');
    });

    it('finds the sign without floats', () => {
        expect(signOf('-0.000000000000000001')).toBe(-1);
        expect(signOf('-0.00')).toBe(0);
        expect(signOf('42')).toBe(1);
        expect(signOf(null)).toBe(0);
    });
});
