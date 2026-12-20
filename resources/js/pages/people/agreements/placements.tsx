import { Head, Link, router, usePage } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useRef, useState, type PointerEvent } from 'react';
import { PdfPages } from '@/components/agreements/pdf-pages';
import { PageHeader } from '@/components/admin/page-header';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import {
    moveBox,
    placeAt,
    resizeBox,
    type Box,
    type BoxKind,
} from '@/lib/placement-math';
import agreements from '@/routes/people/agreements';

type Signer = {
    position: number;
    name: string;
    role: string;
    /** Already signed the file elsewhere: gets no boxes. */
    signedOutside: boolean;
};

/** One colour per signer, so whose box is whose shows at a glance. */
const COLOURS = [
    'border-blue-600 bg-blue-500/15 text-blue-900',
    'border-emerald-600 bg-emerald-500/15 text-emerald-900',
    'border-amber-600 bg-amber-500/15 text-amber-900',
    'border-fuchsia-600 bg-fuchsia-500/15 text-fuchsia-900',
    'border-cyan-600 bg-cyan-500/15 text-cyan-900',
];

const colour = (position: number) => COLOURS[(position - 1) % COLOURS.length];

/**
 * Place where each signer's signature, name and date go on an uploaded
 * PDF. They are stamped into a copy once everyone has signed.
 */
export default function Placements({
    agreement,
    documentUrl,
    signers,
    placements,
    available,
    digitallySigned,
}: {
    agreement: { id: number; title: string };
    documentUrl: string;
    signers: Signer[];
    placements: Box[];
    available: boolean;
    digitallySigned: boolean;
}) {
    const { t } = useTrans();
    const errors = usePage().props.errors as Record<string, string>;
    const signing = signers.filter((s) => !s.signedOutside);
    const [boxes, setBoxes] = useState<Box[]>(placements);
    const [signer, setSigner] = useState(signing[0]?.position ?? 1);
    const [kind, setKind] = useState<BoxKind>('signature');
    const [saving, setSaving] = useState(false);
    const kinds: { value: BoxKind; label: string }[] = [
        { value: 'signature', label: t('Signature') },
        { value: 'name', label: t('Name') },
        { value: 'date', label: t('Date') },
    ];
    const nameOf = (position: number) =>
        signers.find((s) => s.position === position)?.name ?? '';
    const error =
        errors.placements ??
        Object.entries(errors).find(([k]) => k.startsWith('placements.'))?.[1];

    const save = () =>
        router.put(
            agreements.placements.update.url(agreement.id),
            { placements: boxes },
            {
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
            },
        );

    return (
        <>
            <Head title={t('Signature boxes')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Signature boxes')}
                    description={agreement.title}
                    actions={
                        <>
                            <Button variant="ghost" asChild>
                                <Link href={agreements.show(agreement.id)}>
                                    {t('Cancel')}
                                </Link>
                            </Button>
                            <Button
                                onClick={save}
                                disabled={saving || !available}
                            >
                                {t('Save boxes')}
                            </Button>
                        </>
                    }
                />

                {!available && (
                    <Alert>
                        <AlertDescription>
                            {t(
                                'Signature boxes cannot be stamped on this server (qpdf is missing). Signatures go on the certificate page.',
                            )}
                        </AlertDescription>
                    </Alert>
                )}
                {digitallySigned && (
                    <Alert>
                        <AlertDescription>
                            {t(
                                'This PDF carries a digital signature. Stamping makes a copy, so that signature stays valid on the original only; Onse keeps the original unchanged.',
                            )}
                        </AlertDescription>
                    </Alert>
                )}
                {error && (
                    <Alert variant="destructive">
                        <AlertDescription>{error}</AlertDescription>
                    </Alert>
                )}

                <Card className="sticky top-2 z-10">
                    <CardContent className="flex flex-wrap items-end gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="box-signer">{t('Signer')}</Label>
                            <NativeSelect
                                id="box-signer"
                                value={String(signer)}
                                onChange={(e) =>
                                    setSigner(Number(e.target.value))
                                }
                            >
                                {signing.map((s) => (
                                    <option key={s.position} value={s.position}>
                                        {s.name}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                        <div className="grid gap-2">
                            <Label>{t('Box')}</Label>
                            <div className="flex gap-1">
                                {kinds.map((k) => (
                                    <Button
                                        key={k.value}
                                        type="button"
                                        size="sm"
                                        variant={
                                            kind === k.value
                                                ? 'default'
                                                : 'outline'
                                        }
                                        onClick={() => setKind(k.value)}
                                    >
                                        {k.label}
                                    </Button>
                                ))}
                            </div>
                        </div>
                        <p className="max-w-sm text-xs text-muted-foreground">
                            {t(
                                'Click on the page where it goes. Drag a box to move it, pull its corner to resize.',
                            )}
                        </p>
                    </CardContent>
                </Card>

                <PdfPages
                    url={documentUrl}
                    onPageClick={
                        available && signing.length > 0
                            ? (page, x, y) =>
                                  setBoxes((list) => [
                                      ...list,
                                      placeAt(signer, kind, page, x, y),
                                  ])
                            : undefined
                    }
                    overlay={(page) =>
                        boxes.map((box, i) =>
                            box.page === page ? (
                                <PlacedBox
                                    key={i}
                                    box={box}
                                    label={`${kinds.find((k) => k.value === box.kind)?.label} · ${nameOf(box.signer)}`}
                                    onChange={(next) =>
                                        setBoxes((list) =>
                                            list.map((b, j) =>
                                                j === i ? next : b,
                                            ),
                                        )
                                    }
                                    onRemove={() =>
                                        setBoxes((list) =>
                                            list.filter((_, j) => j !== i),
                                        )
                                    }
                                    removeLabel={t('Remove')}
                                />
                            ) : null,
                        )
                    }
                />
            </div>
        </>
    );
}

/** A box on the page: drag to move, the corner handle resizes. */
function PlacedBox({
    box,
    label,
    onChange,
    onRemove,
    removeLabel,
}: {
    box: Box;
    label: string;
    onChange: (box: Box) => void;
    onRemove: () => void;
    removeLabel: string;
}) {
    const drag = useRef<{
        mode: 'move' | 'resize';
        startX: number;
        startY: number;
        start: Box;
        width: number;
        height: number;
    } | null>(null);

    const begin =
        (mode: 'move' | 'resize') => (e: PointerEvent<HTMLElement>) => {
            e.stopPropagation();
            const page = e.currentTarget.closest('[data-page-layer]');
            const rect = (
                page ?? e.currentTarget.parentElement!
            ).getBoundingClientRect();
            e.currentTarget.setPointerCapture(e.pointerId);
            drag.current = {
                mode,
                startX: e.clientX,
                startY: e.clientY,
                start: box,
                width: rect.width,
                height: rect.height,
            };
        };
    const move = (e: PointerEvent<HTMLElement>) => {
        const d = drag.current;
        if (!d) {
            return;
        }
        const dx = (e.clientX - d.startX) / d.width;
        const dy = (e.clientY - d.startY) / d.height;
        onChange(
            d.mode === 'move'
                ? moveBox(d.start, dx, dy)
                : resizeBox(d.start, dx, dy),
        );
    };
    const end = () => {
        drag.current = null;
    };

    return (
        <div data-page-layer className="pointer-events-none absolute inset-0">
            <div
                className={`pointer-events-auto absolute cursor-move touch-none rounded-sm border-2 ${colour(box.signer)}`}
                style={{
                    left: `${box.x * 100}%`,
                    top: `${box.y * 100}%`,
                    width: `${box.w * 100}%`,
                    height: `${box.h * 100}%`,
                }}
                onPointerDown={begin('move')}
                onPointerMove={move}
                onPointerUp={end}
                onPointerCancel={end}
                onLostPointerCapture={end}
                onClick={(e) => e.stopPropagation()}
            >
                <span className="pointer-events-none absolute -top-5 left-0 rounded bg-background/90 px-1 text-[10px] whitespace-nowrap shadow-sm">
                    {label}
                </span>
                <button
                    type="button"
                    aria-label={removeLabel}
                    className="absolute -top-2.5 -right-2.5 rounded-full border bg-background p-0.5 shadow-sm"
                    onPointerDown={(e) => e.stopPropagation()}
                    onClick={(e) => {
                        e.stopPropagation();
                        onRemove();
                    }}
                >
                    <X className="size-3" />
                </button>
                <span
                    className="absolute -right-1.5 -bottom-1.5 size-3 cursor-se-resize rounded-sm border bg-background"
                    onPointerDown={begin('resize')}
                    onPointerMove={move}
                    onPointerUp={end}
                    onPointerCancel={end}
                    onLostPointerCapture={end}
                />
            </div>
        </div>
    );
}

Placements.layout = {
    breadcrumbs: [{ title: 'Agreements', href: agreements.index() }],
};
