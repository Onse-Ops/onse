import { describe, expect, it } from 'vite-plus/test';
import { clampBox, moveBox, placeAt, resizeBox } from './placement-math';

describe('placement math', () => {
    it('centres a new box on the click and keeps it on the page', () => {
        const box = placeAt(1, 'signature', 2, 0.5, 0.5);
        expect(box).toMatchObject({ signer: 1, kind: 'signature', page: 2 });
        expect(box.x).toBeCloseTo(0.375);
        expect(box.y).toBeCloseTo(0.47);

        const corner = placeAt(1, 'date', 1, 0.99, 0.99);
        expect(corner.x + corner.w).toBeLessThanOrEqual(1);
        expect(corner.y + corner.h).toBeLessThanOrEqual(1);
    });

    it('moves without leaving the page', () => {
        const box = placeAt(1, 'name', 1, 0.5, 0.5);
        const moved = moveBox(box, 2, -2);
        expect(moved.x).toBeCloseTo(1 - box.w);
        expect(moved.y).toBe(0);
    });

    it('resizes within the page and not below the minimum', () => {
        const box = clampBox({
            signer: 1,
            kind: 'signature',
            page: 1,
            x: 0.8,
            y: 0.9,
            w: 0.1,
            h: 0.05,
        });
        const big = resizeBox(box, 1, 1);
        expect(big.x + big.w).toBeCloseTo(1);
        expect(big.y + big.h).toBeCloseTo(1);
        const tiny = resizeBox(box, -1, -1);
        expect(tiny.w).toBe(0.01);
        expect(tiny.h).toBe(0.01);
    });
});
