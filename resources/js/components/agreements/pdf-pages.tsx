import type { PDFDocumentProxy } from 'pdfjs-dist';
import {
    useEffect,
    useRef,
    useState,
    type MouseEvent,
    type ReactNode,
} from 'react';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';

type Size = { width: number; height: number };

/**
 * The pages of a PDF, drawn with pdf.js (loaded only where this is used),
 * each with a layer on top for boxes. Positions are fractions of the page
 * as displayed, which is also how the server stamps them.
 */
export function PdfPages({
    url,
    overlay,
    onPageClick,
}: {
    url: string;
    /** What to draw over a page (positioned against the whole page). */
    overlay?: (page: number) => ReactNode;
    /** A click on empty page space, as fractions of the page. */
    onPageClick?: (page: number, x: number, y: number) => void;
}) {
    const { t } = useTrans();
    const [doc, setDoc] = useState<PDFDocumentProxy | null>(null);
    const [sizes, setSizes] = useState<Size[] | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        let cancelled = false;
        let task: { destroy: () => Promise<void> } | null = null;
        (async () => {
            const pdfjs = await import('pdfjs-dist');
            const worker =
                await import('pdfjs-dist/build/pdf.worker.min.mjs?url');
            pdfjs.GlobalWorkerOptions.workerSrc = worker.default;
            const loading = pdfjs.getDocument({ url, withCredentials: true });
            task = loading;
            const loaded = await loading.promise;
            const list: Size[] = await Promise.all(
                Array.from({ length: loaded.numPages }, async (_, i) => {
                    const viewport = (await loaded.getPage(i + 1)).getViewport({
                        scale: 1,
                    });

                    return { width: viewport.width, height: viewport.height };
                }),
            );
            if (!cancelled) {
                setDoc(loaded);
                setSizes(list);
            }
        })().catch(() => !cancelled && setFailed(true));

        return () => {
            cancelled = true;
            void task?.destroy();
        };
    }, [url]);

    if (failed) {
        return (
            <p className="text-sm text-destructive">
                {t('The document could not be shown.')}
            </p>
        );
    }
    if (doc === null || sizes === null) {
        return (
            <div className="flex justify-center py-12">
                <Spinner />
            </div>
        );
    }

    return (
        <div className="flex flex-col items-center gap-4">
            {sizes.map((size, i) => (
                <div key={i} className="w-full max-w-3xl">
                    <div className="mb-1 text-xs text-muted-foreground">
                        {t('Page :n of :total', {
                            n: i + 1,
                            total: sizes.length,
                        })}
                    </div>
                    <div
                        className="relative w-full border bg-white shadow-sm"
                        style={{
                            aspectRatio: `${size.width} / ${size.height}`,
                        }}
                    >
                        <PageCanvas doc={doc} page={i + 1} />
                        <div
                            className={`absolute inset-0 ${onPageClick ? 'cursor-crosshair' : ''}`}
                            onClick={(e: MouseEvent<HTMLDivElement>) => {
                                // Clicks on a box are the box's own.
                                if (
                                    !onPageClick ||
                                    e.target !== e.currentTarget
                                ) {
                                    return;
                                }
                                const rect =
                                    e.currentTarget.getBoundingClientRect();
                                onPageClick(
                                    i + 1,
                                    (e.clientX - rect.left) / rect.width,
                                    (e.clientY - rect.top) / rect.height,
                                );
                            }}
                        >
                            {overlay?.(i + 1)}
                        </div>
                    </div>
                </div>
            ))}
        </div>
    );
}

/** One page, drawn sharp enough for the widest layout, once it scrolls near view. */
function PageCanvas({ doc, page }: { doc: PDFDocumentProxy; page: number }) {
    const ref = useRef<HTMLCanvasElement>(null);
    const [visible, setVisible] = useState(false);

    useEffect(() => {
        const canvas = ref.current;
        if (!canvas || visible) {
            return;
        }
        const observer = new IntersectionObserver(
            (entries) => {
                if (entries.some((e) => e.isIntersecting)) {
                    setVisible(true);
                    observer.disconnect();
                }
            },
            { rootMargin: '800px 0px' },
        );
        observer.observe(canvas);

        return () => observer.disconnect();
    }, [visible]);

    useEffect(() => {
        if (!visible) {
            return;
        }
        let cancelled = false;
        let task: { cancel: () => void } | null = null;
        void doc.getPage(page).then((p) => {
            const canvas = ref.current;
            if (cancelled || !canvas) {
                return;
            }
            const viewport = p.getViewport({
                scale: 1.5 * (window.devicePixelRatio || 1),
            });
            canvas.width = viewport.width;
            canvas.height = viewport.height;
            const render = p.render({ canvas, viewport });
            task = render;
            render.promise.catch(() => undefined);
        });

        return () => {
            cancelled = true;
            task?.cancel();
        };
    }, [doc, page, visible]);

    return (
        <canvas
            ref={ref}
            className="pointer-events-none absolute inset-0 h-full w-full"
        />
    );
}
