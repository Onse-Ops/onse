import { describe, expect, it } from 'vite-plus/test';
import { interpolate } from './interpolate';

describe('interpolate', () => {
    it('does not let a short key eat a longer one', () => {
        expect(
            interpolate(':from–:to of :total', { from: 1, to: 25, total: 40 }),
        ).toBe('1–25 of 40');
    });

    it('does not re-substitute inside inserted values', () => {
        expect(interpolate(':a and :b', { a: ':b', b: 'x' })).toBe(':b and x');
    });

    it('leaves unknown placeholders and plain text alone', () => {
        expect(interpolate('Time :at', { other: 1 })).toBe('Time :at');
        expect(interpolate('No placeholders')).toBe('No placeholders');
    });
});
