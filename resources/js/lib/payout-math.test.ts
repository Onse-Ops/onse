import { describe, expect, it } from 'vite-plus/test';
import { convert, settles } from './payout-math';

describe('payout maths', () => {
    it('converts what is owed into the paying currency', () => {
        expect(convert('1000', '1.081234567891', 2)).toBe('1081.23');
        expect(convert('1000', null, 2)).toBeNull();
        expect(convert('abc', '1.1', 2)).toBeNull();
    });

    it('settles the whole debt when the suggested amount was sent', () => {
        expect(settles('1081.23', '1000', '1.081234567891', 2, 2)).toBe(
            '1000.00',
        );
        expect(settles('1100', '1000', '1.081234567891', 2, 2)).toBe('1000.00');
    });

    it('settles only what a smaller transfer is worth', () => {
        // 1000 USDT sent for 1000 EUR at 1.0812: about 924.87 EUR settled.
        expect(settles('1000', '1000', '1.081234567891', 2, 2)).toBe('924.87');
        expect(settles('1000', '1000', null, 2, 2)).toBeNull();
    });
});
