import { router, useForm } from '@inertiajs/react';
import {
    Check,
    CircleAlert,
    FileText,
    Pencil,
    Trash2,
    Upload,
} from 'lucide-react';
import { useRef, useState, type DragEvent, type FormEvent } from 'react';
import { toast } from 'sonner';
import { ConfirmButton } from '@/components/admin/confirm-button';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDate } from '@/lib/intl';
import { cn } from '@/lib/utils';
import entities from '@/routes/holding/entities';

export type EntityDocumentRow = {
    id: number;
    type: string;
    typeLabel: string;
    title: string | null;
    name: string;
    issuedOn: string | null;
    expiresOn: string | null;
    /** Days until it expires (negative: expired), null without a date. */
    expiresInDays: number | null;
    originalName: string;
    size: number;
    uploadedBy: string | null;
    uploadedAt: string;
    url: string;
};

type Option = { value: string; label: string };

/** Documents within this many days of expiry are flagged. */
const SOON = 30;

/** What the server takes (EntityDocumentController::store). */
const EXTENSIONS = [
    'pdf',
    'jpg',
    'jpeg',
    'png',
    'webp',
    'heic',
    'heif',
    'doc',
    'docx',
    'xls',
    'xlsx',
    'odt',
    'ods',
    'txt',
];
const ACCEPT =
    'application/pdf,image/jpeg,image/png,image/webp,image/heic,image/heif,.heic,.heif,.doc,.docx,.xls,.xlsx,.odt,.ods,.txt';
const MAX_BYTES = 20 * 1024 * 1024;
/** Files per drop: uploads go one by one and the server allows 60 a minute. */
const MAX_FILES = 20;

/**
 * Company records: certificate of incorporation, articles, register
 * extracts, licences… Files are encrypted at rest.
 */
export function EntityDocumentsCard({
    entityId,
    documents,
    types,
    canManage,
}: {
    entityId: number;
    documents: EntityDocumentRow[];
    types: Option[];
    canManage: boolean;
}) {
    const { t, locale } = useTrans();

    return (
        <Card>
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2">
                <div className="space-y-1.5">
                    <CardTitle>{t('Documents')}</CardTitle>
                    <CardDescription>
                        {t(
                            'Certificate of incorporation, articles, register extracts and licences. Files are stored encrypted.',
                        )}
                    </CardDescription>
                </div>
                {canManage && (
                    <DocumentDialog entityId={entityId} types={types} />
                )}
            </CardHeader>
            <CardContent className="grid gap-4">
                {canManage && <DropZone entityId={entityId} />}
                {documents.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('No documents yet.')}
                    </p>
                ) : (
                    <ul className="divide-y text-sm">
                        {documents.map((d) => (
                            <li
                                key={d.id}
                                className="flex flex-wrap items-center justify-between gap-2 py-3"
                            >
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <a
                                            href={d.url}
                                            target="_blank"
                                            rel="noopener"
                                            className="inline-flex items-center gap-1.5 font-medium hover:underline"
                                        >
                                            <FileText className="size-4 shrink-0" />
                                            {d.name}
                                        </a>
                                        <ExpiryBadge days={d.expiresInDays} />
                                    </div>
                                    {canManage && (
                                        <CategoryPicker
                                            document={d}
                                            types={types}
                                        />
                                    )}
                                    <div className="mt-0.5 text-xs break-words text-muted-foreground">
                                        {[
                                            !canManage &&
                                                d.title &&
                                                d.typeLabel,
                                            d.issuedOn &&
                                                t('issued :date', {
                                                    date: formatDate(
                                                        d.issuedOn,
                                                        locale,
                                                    ),
                                                }),
                                            d.expiresOn &&
                                                t('valid until :date', {
                                                    date: formatDate(
                                                        d.expiresOn,
                                                        locale,
                                                    ),
                                                }),
                                            `${d.originalName} · ${fileSize(d.size)}`,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </div>
                                </div>
                                {canManage && (
                                    <div className="flex items-center gap-1">
                                        <DocumentDialog
                                            entityId={entityId}
                                            types={types}
                                            document={d}
                                        />
                                        <ConfirmButton
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Remove document')}
                                            title={t('Remove this document?')}
                                            description={t(
                                                'The file is deleted for good.',
                                            )}
                                            confirmLabel={t('Remove document')}
                                            onConfirm={() =>
                                                action.delete(
                                                    entities.documents.destroy.url(
                                                        d.id,
                                                    ),
                                                )
                                            }
                                        >
                                            <Trash2 />
                                        </ConfirmButton>
                                    </div>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function ExpiryBadge({ days }: { days: number | null }) {
    const { t } = useTrans();

    if (days === null || days > SOON) {
        return null;
    }

    return days < 0 ? (
        <Badge variant="negative">{t('Expired')}</Badge>
    ) : (
        <Badge variant="warning">
            {days === 0
                ? t('Expires today')
                : t('Expires in :days days', { days })}
        </Badge>
    );
}

function fileSize(bytes: number): string {
    if (bytes < 1024 * 1024) {
        return `${Math.max(1, Math.round(bytes / 1024))} KB`;
    }

    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

/** Upload a new document, or edit the details of one (no `file` then). */
function DocumentDialog({
    entityId,
    types,
    document,
}: {
    entityId: number;
    types: Option[];
    document?: EntityDocumentRow;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const editing = document !== undefined;
    const form = useForm<{
        type: string;
        title: string;
        issued_on: string;
        expires_on: string;
        file: File | null;
    }>({
        type: document?.type ?? types[0]?.value ?? 'other',
        title: document?.title ?? '',
        issued_on: document?.issuedOn ?? '',
        expires_on: document?.expiresOn ?? '',
        file: null,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                if (!editing) {
                    form.reset();
                }
                setOpen(false);
            },
        };

        if (editing) {
            form.transform(({ file: _file, ...data }) => data);
            form.put(entities.documents.update.url(document.id), options);
        } else {
            form.post(entities.documents.store.url(entityId), {
                ...options,
                forceFormData: true,
            });
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                {editing ? (
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label={t('Edit document')}
                    >
                        <Pencil />
                    </Button>
                ) : (
                    <Button variant="outline" size="sm">
                        <Upload />
                        {t('Upload document')}
                    </Button>
                )}
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {editing
                                ? t('Edit document')
                                : t('Upload document')}
                        </DialogTitle>
                        <DialogDescription>
                            {editing
                                ? document.originalName
                                : t(
                                      'A PDF, scan, photo or office file, up to 20 MB. Add the expiry date to get a reminder 30 days before.',
                                  )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="edoc-type">{t('Document')}</Label>
                        <NativeSelect
                            id="edoc-type"
                            value={form.data.type}
                            onChange={(e) =>
                                form.setData('type', e.target.value)
                            }
                        >
                            {types.map((ty) => (
                                <option key={ty.value} value={ty.value}>
                                    {ty.label}
                                </option>
                            ))}
                        </NativeSelect>
                        <InputError message={form.errors.type} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="edoc-title">
                            {t('Document name')}{' '}
                            <span className="font-normal text-muted-foreground">
                                ({t('optional')})
                            </span>
                        </Label>
                        <Input
                            id="edoc-title"
                            value={form.data.title}
                            placeholder={t('e.g. Register extract 2026')}
                            onChange={(e) =>
                                form.setData('title', e.target.value)
                            }
                        />
                        <InputError message={form.errors.title} />
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid min-w-0 gap-2">
                            <Label htmlFor="edoc-issued">
                                {t('Issued on')}
                            </Label>
                            <Input
                                id="edoc-issued"
                                type="date"
                                className="w-full min-w-0 appearance-none"
                                value={form.data.issued_on}
                                onChange={(e) =>
                                    form.setData('issued_on', e.target.value)
                                }
                            />
                            <InputError message={form.errors.issued_on} />
                        </div>
                        <div className="grid min-w-0 gap-2">
                            <Label htmlFor="edoc-expires">
                                {t('Valid until')}
                            </Label>
                            <Input
                                id="edoc-expires"
                                type="date"
                                className="w-full min-w-0 appearance-none"
                                value={form.data.expires_on}
                                onChange={(e) =>
                                    form.setData('expires_on', e.target.value)
                                }
                            />
                            <InputError message={form.errors.expires_on} />
                        </div>
                    </div>
                    {!editing && (
                        <div className="grid gap-2">
                            <Label htmlFor="edoc-file">{t('File')}</Label>
                            <Input
                                id="edoc-file"
                                type="file"
                                accept={ACCEPT}
                                onChange={(e) =>
                                    form.setData(
                                        'file',
                                        e.target.files?.[0] ?? null,
                                    )
                                }
                                required
                            />
                            <InputError message={form.errors.file} />
                        </div>
                    )}
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {editing ? t('Save') : t('Upload')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Sort a document into a category without opening the edit dialog: files
 * dropped in a batch arrive as "Other".
 */
function CategoryPicker({
    document,
    types,
}: {
    document: EntityDocumentRow;
    types: Option[];
}) {
    const { t } = useTrans();

    return (
        <NativeSelect
            aria-label={t('Category')}
            className={cn(
                'mt-1 h-7 w-auto py-0 text-xs',
                document.type === 'other' && 'text-muted-foreground',
            )}
            value={document.type}
            onChange={(e) =>
                action.put(entities.documents.update.url(document.id), {
                    type: e.target.value,
                    title: document.title ?? '',
                    issued_on: document.issuedOn ?? '',
                    expires_on: document.expiresOn ?? '',
                })
            }
        >
            {types.map((ty) => (
                <option key={ty.value} value={ty.value}>
                    {ty.label}
                </option>
            ))}
        </NativeSelect>
    );
}

type Queued = {
    key: string;
    file: File;
    status: 'waiting' | 'uploading' | 'done' | 'failed';
    error?: string;
};

/**
 * Drop several files at once. Each goes up in its own request, one after
 * another, so one bad file doesn't stop the rest and no request grows past
 * the server's limit. They arrive as "Other", named after the file.
 */
function DropZone({ entityId }: { entityId: number }) {
    const { t } = useTrans();
    const input = useRef<HTMLInputElement>(null);
    const [over, setOver] = useState(false);
    const [queue, setQueue] = useState<Queued[]>([]);
    const busy = queue.some(
        (q) => q.status === 'waiting' || q.status === 'uploading',
    );

    const patch = (key: string, change: Partial<Queued>) =>
        setQueue((items) =>
            items.map((q) => (q.key === key ? { ...q, ...change } : q)),
        );

    const upload = (item: Queued) =>
        new Promise<boolean>((resolve) => {
            let ok = false;
            patch(item.key, { status: 'uploading' });
            router.post(
                entities.documents.store.url(entityId),
                { file: item.file, batch: 1 },
                {
                    forceFormData: true,
                    preserveScroll: true,
                    preserveState: true,
                    only: ['documents'],
                    onSuccess: () => {
                        ok = true;
                        patch(item.key, { status: 'done' });
                    },
                    onError: (errors) =>
                        patch(item.key, {
                            status: 'failed',
                            error:
                                Object.values(errors)[0] ??
                                t('The upload failed.'),
                        }),
                    onHttpException: () => {
                        patch(item.key, {
                            status: 'failed',
                            error: t('The upload failed.'),
                        });

                        return false;
                    },
                    onNetworkError: () => {
                        patch(item.key, {
                            status: 'failed',
                            error: t('The upload failed.'),
                        });

                        return false;
                    },
                    onFinish: () => resolve(ok),
                },
            );
        });

    const add = async (files: File[]) => {
        if (busy || files.length === 0) {
            return;
        }
        if (files.length > MAX_FILES) {
            toast.error(
                t('Drop up to :count files at a time.', { count: MAX_FILES }),
            );

            return;
        }

        const items: Queued[] = files.map((file, i) => {
            const ext = file.name.split('.').pop()?.toLowerCase() ?? '';
            const error = !EXTENSIONS.includes(ext)
                ? t('This kind of file is not accepted.')
                : file.size > MAX_BYTES
                  ? t('The file is larger than 20 MB.')
                  : file.size === 0
                    ? t('The file is empty.')
                    : undefined;

            return {
                key: `${Date.now()}-${i}-${file.name}`,
                file,
                status: error ? 'failed' : 'waiting',
                error,
            };
        });
        setQueue(items);

        let uploaded = 0;
        for (const item of items.filter((q) => q.status === 'waiting')) {
            if (await upload(item)) {
                uploaded++;
            }
        }
        const failed = items.length - uploaded;
        if (failed === 0) {
            toast.success(
                t(':count documents uploaded. Set their categories below.', {
                    count: uploaded,
                }),
            );
        } else {
            toast.error(
                t(':done uploaded, :failed failed.', {
                    done: uploaded,
                    failed,
                }),
            );
        }
    };

    const onDrop = (e: DragEvent) => {
        e.preventDefault();
        setOver(false);
        void add(Array.from(e.dataTransfer.files));
    };

    return (
        <div className="grid gap-2">
            <div
                role="button"
                tabIndex={busy ? -1 : 0}
                aria-disabled={busy}
                onClick={() => !busy && input.current?.click()}
                onKeyDown={(e) => {
                    if (!busy && (e.key === 'Enter' || e.key === ' ')) {
                        e.preventDefault();
                        input.current?.click();
                    }
                }}
                onDragOver={(e) => {
                    e.preventDefault();
                    setOver(true);
                }}
                onDragLeave={() => setOver(false)}
                onDrop={onDrop}
                className={cn(
                    'flex cursor-pointer flex-col items-center gap-1 rounded-md border border-dashed px-4 py-6 text-center text-sm text-muted-foreground transition-colors focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                    over && 'border-primary bg-muted',
                    busy && 'cursor-progress opacity-70',
                )}
            >
                <Upload className="size-5" />
                <span className="font-medium text-foreground">
                    {t('Drop files here or click to choose')}
                </span>
                <span>
                    {t(
                        'Up to :count files at once, 20 MB each. Set the category after the upload.',
                        { count: MAX_FILES },
                    )}
                </span>
                <input
                    ref={input}
                    type="file"
                    multiple
                    accept={ACCEPT}
                    className="hidden"
                    onChange={(e) => {
                        void add(Array.from(e.target.files ?? []));
                        e.target.value = '';
                    }}
                />
            </div>
            {queue.length > 0 && (
                <ul className="grid gap-1 text-sm" aria-live="polite">
                    {queue.map((q) => (
                        <li key={q.key} className="flex items-center gap-2">
                            {q.status === 'done' ? (
                                <Check className="size-4 shrink-0 text-positive" />
                            ) : q.status === 'failed' ? (
                                <CircleAlert className="size-4 shrink-0 text-destructive" />
                            ) : q.status === 'uploading' ? (
                                <Spinner className="size-4 shrink-0" />
                            ) : (
                                <FileText className="size-4 shrink-0 text-muted-foreground" />
                            )}
                            <span className="min-w-0 truncate">
                                {q.file.name}
                            </span>
                            {q.error && (
                                <span className="text-xs text-destructive">
                                    {q.error}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
