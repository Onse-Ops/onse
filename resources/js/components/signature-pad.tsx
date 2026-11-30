import { useEffect, useRef } from 'react';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';

/**
 * Draw-to-sign canvas (mouse, pen, touch). Emits a PNG data URL, or null
 * when cleared.
 */
export function SignaturePad({
    onChange,
}: {
    onChange: (png: string | null) => void;
}) {
    const { t } = useTrans();
    const canvas = useRef<HTMLCanvasElement>(null);
    const drawing = useRef(false);
    const dirty = useRef(false);

    useEffect(() => {
        const el = canvas.current;
        const ctx = el?.getContext('2d');
        if (!el || !ctx) {
            return;
        }
        const ratio = window.devicePixelRatio || 1;
        el.width = el.offsetWidth * ratio;
        el.height = el.offsetHeight * ratio;
        ctx.scale(ratio, ratio);
        ctx.lineWidth = 2.2;
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';
        ctx.strokeStyle = '#111';
    }, []);

    const point = (e: React.PointerEvent<HTMLCanvasElement>) => {
        const rect = e.currentTarget.getBoundingClientRect();
        return { x: e.clientX - rect.left, y: e.clientY - rect.top };
    };

    const clear = () => {
        const el = canvas.current;
        el?.getContext('2d')?.clearRect(0, 0, el.width, el.height);
        dirty.current = false;
        onChange(null);
    };

    return (
        <div className="space-y-2">
            <canvas
                ref={canvas}
                aria-label={t('Signature area')}
                className="h-40 w-full touch-none rounded-md border bg-white"
                onPointerDown={(e) => {
                    const ctx = e.currentTarget.getContext('2d');
                    const p = point(e);
                    drawing.current = true;
                    e.currentTarget.setPointerCapture(e.pointerId);
                    ctx?.beginPath();
                    ctx?.moveTo(p.x, p.y);
                }}
                onPointerMove={(e) => {
                    if (!drawing.current) {
                        return;
                    }
                    const ctx = e.currentTarget.getContext('2d');
                    const p = point(e);
                    ctx?.lineTo(p.x, p.y);
                    ctx?.stroke();
                    dirty.current = true;
                }}
                onPointerUp={(e) => {
                    drawing.current = false;
                    if (dirty.current) {
                        onChange(e.currentTarget.toDataURL('image/png'));
                    }
                }}
            />
            <Button type="button" variant="ghost" size="sm" onClick={clear}>
                {t('Clear')}
            </Button>
        </div>
    );
}
