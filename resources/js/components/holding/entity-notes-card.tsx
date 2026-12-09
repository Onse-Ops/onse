import { useForm } from '@inertiajs/react';
import { Pencil, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { localeTag } from '@/lib/intl';
import entities from '@/routes/holding/entities';

export type EntityNoteRow = {
    id: number;
    body: string;
    author: string | null;
    createdAt: string;
    edited: boolean;
    canEdit: boolean;
    canDelete: boolean;
};

/** The company's note log, newest first. */
export function EntityNotesCard({
    entityId,
    notes,
    canAdd,
}: {
    entityId: number;
    notes: EntityNoteRow[];
    canAdd: boolean;
}) {
    const { t } = useTrans();
    const form = useForm({ body: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(entities.notes.store.url(entityId), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Notes')}</CardTitle>
                <CardDescription>
                    {t(
                        'What happened and what to remember: calls with the registry, renewals, agreements in progress.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4">
                {canAdd && (
                    <form onSubmit={submit} className="grid gap-2">
                        <Textarea
                            aria-label={t('New note')}
                            placeholder={t('Add a note…')}
                            rows={2}
                            value={form.data.body}
                            onChange={(e) =>
                                form.setData('body', e.target.value)
                            }
                            onKeyDown={(e) => {
                                if (
                                    e.key === 'Enter' &&
                                    (e.metaKey || e.ctrlKey)
                                ) {
                                    submit(e);
                                }
                            }}
                        />
                        <InputError message={form.errors.body} />
                        {form.data.body.trim() !== '' && (
                            <div>
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={form.processing}
                                >
                                    {form.processing && <Spinner />}
                                    {t('Add note')}
                                </Button>
                            </div>
                        )}
                    </form>
                )}
                {notes.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('No notes yet.')}
                    </p>
                ) : (
                    <ul className="divide-y text-sm">
                        {notes.map((n) => (
                            <Note key={n.id} note={n} />
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function Note({ note }: { note: EntityNoteRow }) {
    const { t, locale } = useTrans();
    const [editing, setEditing] = useState(false);
    const form = useForm({ body: note.body });
    const when = new Intl.DateTimeFormat(localeTag(locale), {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(new Date(note.createdAt));

    const save = (e: FormEvent) => {
        e.preventDefault();
        form.put(entities.notes.update.url(note.id), {
            preserveScroll: true,
            onSuccess: () => setEditing(false),
        });
    };

    return (
        <li className="group py-3">
            <div className="flex items-start justify-between gap-2">
                <div className="text-xs text-muted-foreground">
                    <span className="font-medium text-foreground">
                        {note.author ?? t('Earlier notes')}
                    </span>
                    {' · '}
                    <time dateTime={note.createdAt}>{when}</time>
                    {note.edited && ` · ${t('edited')}`}
                </div>
                {!editing && (note.canEdit || note.canDelete) && (
                    <div className="-my-1 flex gap-1 opacity-100 transition-opacity sm:opacity-0 sm:group-focus-within:opacity-100 sm:group-hover:opacity-100">
                        {note.canEdit && (
                            <Button
                                variant="ghost"
                                size="icon"
                                className="size-7"
                                aria-label={t('Edit note')}
                                onClick={() => setEditing(true)}
                            >
                                <Pencil />
                            </Button>
                        )}
                        {note.canDelete && (
                            <ConfirmButton
                                variant="ghost"
                                size="icon"
                                aria-label={t('Delete note')}
                                title={t('Delete this note?')}
                                confirmLabel={t('Delete note')}
                                onConfirm={() =>
                                    action.delete(
                                        entities.notes.destroy.url(note.id),
                                    )
                                }
                            >
                                <Trash2 />
                            </ConfirmButton>
                        )}
                    </div>
                )}
            </div>
            {editing ? (
                <form onSubmit={save} className="mt-2 grid gap-2">
                    <Textarea
                        aria-label={t('Note')}
                        rows={3}
                        value={form.data.body}
                        onChange={(e) => form.setData('body', e.target.value)}
                        autoFocus
                    />
                    <InputError message={form.errors.body} />
                    <div className="flex gap-2">
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            {t('Save')}
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            onClick={() => {
                                form.reset();
                                setEditing(false);
                            }}
                        >
                            {t('Cancel')}
                        </Button>
                    </div>
                </form>
            ) : (
                <p className="mt-1 break-words whitespace-pre-line">
                    {note.body}
                </p>
            )}
        </li>
    );
}
