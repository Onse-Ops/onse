/**
 * Signature boxes on a PDF page, in fractions of the page as displayed
 * (0–1, origin top left) — the shape SignaturePlacements stores.
 */
export type BoxKind = 'signature' | 'name' | 'date';

export type Box = {
    signer: number;
    kind: BoxKind;
    page: number;
    x: number;
    y: number;
    w: number;
    h: number;
};

/** Smallest box, matching the server's limit with some room. */
export const MIN_SIZE = 0.01;

/** A new box's size: a signature is taller than a name or a date. */
export function defaultSize(kind: BoxKind): { w: number; h: number } {
    if (kind === 'signature') {
        return { w: 0.25, h: 0.06 };
    }

    return kind === 'date' ? { w: 0.16, h: 0.025 } : { w: 0.25, h: 0.025 };
}

const clamp = (v: number, min: number, max: number) =>
    Math.min(Math.max(v, min), max);

/** Keep a box inside its page, no smaller than the minimum. */
export function clampBox(box: Box): Box {
    const w = clamp(box.w, MIN_SIZE, 1);
    const h = clamp(box.h, MIN_SIZE, 1);

    return {
        ...box,
        w: round(w),
        h: round(h),
        x: round(clamp(box.x, 0, 1 - w)),
        y: round(clamp(box.y, 0, 1 - h)),
    };
}

/** A new box centred on the point clicked. */
export function placeAt(
    signer: number,
    kind: BoxKind,
    page: number,
    x: number,
    y: number,
): Box {
    const { w, h } = defaultSize(kind);

    return clampBox({ signer, kind, page, x: x - w / 2, y: y - h / 2, w, h });
}

export function moveBox(box: Box, dx: number, dy: number): Box {
    return clampBox({ ...box, x: box.x + dx, y: box.y + dy });
}

/** Resize from the bottom-right corner. */
export function resizeBox(box: Box, dw: number, dh: number): Box {
    return clampBox({
        ...box,
        w: Math.min(box.w + dw, 1 - box.x),
        h: Math.min(box.h + dh, 1 - box.y),
    });
}

function round(v: number): number {
    return Math.round(v * 100000) / 100000;
}
