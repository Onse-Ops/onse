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

    it('says nothing while a part is not an amount', () => {
        expect(splitLeft('100', ['50', ''])).toBeNull();
        expect(splitLeft('100', ['150', '-50'])).toBeNull();
        expect(splitLeft('100', ['0', '100'])).toBeNull();
    });
});
