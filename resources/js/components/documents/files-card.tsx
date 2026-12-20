import { router, useForm } from '@inertiajs/react';
import {
    Check,
    CircleAlert,
    FileText,
    Pencil,
    Trash2,
    Upload,
} from 'lucide-react';
import {
    useRef,
    useState,
    type DragEvent,
    type FormEvent,
    type ReactNode,
} from 'react';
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

export type FileRow = {
    id: number;
    /** Who else the file concerns (e.g. which of our companies), shown as a badge. */
    context?: string | null;
    /** Per-row override of the card's canManage. */
    canManage?: boolean;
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

/** `offered` false: an archived type kept only for the documents that have it. */
type Option = { value: string; label: string; offered?: boolean };

/** The types to pick from: those offered, plus the document's own one. */
function choicesFor(types: Option[], current?: string): Option[] {
    return types.filter((ty) => ty.offered !== false || ty.value === current);
}

/** Where a card's files are written. */
export type FileEndpoints = {
    store: string;
    update: (id: number) => string;
    destroy: (id: number) => string;
};

type Upload = {
    endpoints: FileEndpoints;
    /** Extra fields sent with every upload (e.g. entity_id). */
    data?: Record<string, string | number>;
    /** Inertia props to reload after a batch upload. */
    only: string[];
};

/** Documents within this many days of expiry are flagged. */
const SOON = 30;

/** What the servers take (EntityDocumentController, CounterpartyDocumentController). */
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
 * A list of encrypted files with a drop zone for several at once, sorted
 * into types afterwards. Company records and counterparty contracts use it.
 */
export function FilesCard({
    title,
    description,
    titlePlaceholder,
    documents,
    types,
    canManage,
    endpoints,
    uploadData,
    uploadControls,
    only,
}: {
    title: string;
    description: string;
    titlePlaceholder: string;
    documents: FileRow[];
    types: Option[];
    /** May upload (rows may narrow it with their own canManage). */
    canManage: boolean;
    endpoints: FileEndpoints;
    uploadData?: Record<string, string | number>;
    /** Shown above the drop zone, e.g. a company picker. */
    uploadControls?: ReactNode;
    only: string[];
}) {
    const { t, locale } = useTrans();
    const upload: Upload = { endpoints, data: uploadData, only };

    return (
        <Card>
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2">
                <div className="space-y-1.5">
                    <CardTitle>{title}</CardTitle>
                    <CardDescription>{description}</CardDescription>
                </div>
                {canManage && (
                    <DocumentDialog
                        upload={upload}
                        types={types}
                        titlePlaceholder={titlePlaceholder}
                    />
                )}
            </CardHeader>
            <CardContent className="grid gap-4">
                {canManage && uploadControls}
                {canManage && <DropZone upload={upload} />}
                {documents.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('No documents yet.')}
                    </p>
                ) : (
                    <ul className="divide-y text-sm">
                        {documents.map((d) => {
                            const manage = d.canManage ?? canManage;

                            return (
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
                                            {d.context && (
                                                <Badge variant="secondary">
                                                    {d.context}
                                                </Badge>
                                            )}
                                            <ExpiryBadge
                                                days={d.expiresInDays}
                                            />
                                        </div>
                                        {manage && (
                                            <CategoryPicker
                                                document={d}
                                                types={types}
                                                update={endpoints.update}
                                            />
                                        )}
                                        <div className="mt-0.5 text-xs break-words text-muted-foreground">
                                            {[
                                                !manage &&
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
                                    {manage && (
                                        <div className="flex items-center gap-1">
                                            <DocumentDialog
                                                upload={upload}
                                                types={types}
                                                titlePlaceholder={
                                                    titlePlaceholder
                                                }
                                                document={d}
                                            />
                                            <ConfirmButton
                                                variant="ghost"
                                                size="icon"
                                                aria-label={t(
                                                    'Remove document',
                                                )}
                                                title={t(
                                                    'Remove this document?',
                                                )}
                                                description={t(
                                                    'The file is deleted for good.',
                                                )}
                                                confirmLabel={t(
                                                    'Remove document',
                                                )}
                                                onConfirm={() =>
                                                    action.delete(
                                                        endpoints.destroy(d.id),
                                                    )
                                                }
                                            >
                                                <Trash2 />
                                            </ConfirmButton>
                                        </div>
                                    )}
                                </li>
                            );
                        })}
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
    upload,
    types,
    titlePlaceholder,
    document,
}: {
    upload: Upload;
    types: Option[];
    titlePlaceholder: string;
    document?: FileRow;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const editing = document !== undefined;
    const choices = choicesFor(types, document?.type);
    const form = useForm<{
        type: string;
        title: string;
        issued_on: string;
        expires_on: string;
        file: File | null;
    }>({
        type: document?.type ?? choices[0]?.value ?? 'other',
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
            form.put(upload.endpoints.update(document.id), options);
        } else {
            form.transform((data) => ({ ...data, ...upload.data }));
            form.post(upload.endpoints.store, {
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
                            {choices.map((ty) => (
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
                            placeholder={titlePlaceholder}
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
    update,
}: {
    document: FileRow;
    types: Option[];
    update: (id: number) => string;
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
                action.put(update(document.id), {
                    type: e.target.value,
                    title: document.title ?? '',
                    issued_on: document.issuedOn ?? '',
                    expires_on: document.expiresOn ?? '',
                })
            }
        >
            {choicesFor(types, document.type).map((ty) => (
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
function DropZone({ upload: target }: { upload: Upload }) {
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
                target.endpoints.store,
                { ...target.data, file: item.file, batch: 1 },
                {
                    forceFormData: true,
                    preserveScroll: true,
                    preserveState: true,
                    only: target.only,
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
