import { Head, useForm } from '@inertiajs/react';
import { Archive, ArchiveRestore, Pencil, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import typeRoutes from '@/routes/document-types';

type DocumentType = {
    id: number;
    key: string;
    name: string;
    areas: string[];
    builtIn: boolean;
    /** "Other document": the fallback for uploads without a type. */
    locked: boolean;
    archived: boolean;
    /** Documents, agreements and templates with this type. */
    used: number;
};

type Option = { value: string; label: string };

/**
 * Settings → Document types: the kinds of agreements and files offered with
 * people, counterparties and companies.
 */
export default function DocumentTypes({
    types,
    areas,
}: {
    types: DocumentType[];
    areas: Option[];
}) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<DocumentType | null>(null);
    const form = useForm<{ name: string; areas: string[] }>({
        name: '',
        areas: [],
    });
    const areaLabel = (value: string) =>
        areas.find((a) => a.value === value)?.label ?? value;

    const startEdit = (type: DocumentType) => {
        setEditing(type);
        form.clearErrors();
        form.setData({ name: type.name, areas: type.areas });
    };

    const cancel = () => {
        setEditing(null);
        form.reset();
        form.clearErrors();
    };

    const toggleArea = (value: string, on: boolean) =>
        form.setData(
            'areas',
            on
                ? [...form.data.areas, value]
                : form.data.areas.filter((a) => a !== value),
        );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: cancel };
        if (editing) {
            form.put(typeRoutes.update.url(editing.id), options);
        } else {
            form.post(typeRoutes.store.url(), options);
        }
    };

    const errors = form.errors as Record<string, string | undefined>;
    const areasError =
        errors.areas ??
        Object.entries(errors).find(([k]) => k.startsWith('areas.'))?.[1];

    return (
        <>
            <Head title={t('Document types')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Document types')}
                    description={t(
                        'The kinds of agreements and files you can choose for people, counterparties and companies.',
                    )}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {editing
                                ? t('Edit document type')
                                : t('Add document type')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-2 sm:max-w-sm">
                                <Label htmlFor="type-name">{t('Name')}</Label>
                                <Input
                                    id="type-name"
                                    value={form.data.name}
                                    placeholder={t('e.g. Supplier form')}
                                    onChange={(e) =>
                                        form.setData('name', e.target.value)
                                    }
                                    required
                                />
                                <InputError message={form.errors.name} />
                            </div>
                            <fieldset className="grid gap-2">
                                <legend className="mb-2 text-sm font-medium">
                                    {t('Offered for')}
                                </legend>
                                {areas.map((a) => (
                                    <label
                                        key={a.value}
                                        className="flex items-center gap-2 text-sm"
                                    >
                                        <Checkbox
                                            checked={form.data.areas.includes(
                                                a.value,
                                            )}
                                            onCheckedChange={(v) =>
                                                toggleArea(a.value, v === true)
                                            }
                                        />
                                        {a.label}
                                    </label>
                                ))}
                                <InputError message={areasError} />
                            </fieldset>
                            <div className="flex gap-2">
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    {editing ? t('Save') : t('Add type')}
                                </Button>
                                {editing && (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        onClick={cancel}
                                    >
                                        {t('Cancel')}
                                    </Button>
                                )}
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Type')}</TableHead>
                                <TableHead>{t('Offered for')}</TableHead>
                                <TableHead>{t('In use')}</TableHead>
                                <TableHead className="w-32" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {types.map((type) => (
                                <TableRow
                                    key={type.id}
                                    className={
                                        type.archived
                                            ? 'text-muted-foreground'
                                            : undefined
                                    }
                                >
                                    <TableCell className="font-medium">
                                        {type.name}
                                        {type.archived && (
                                            <Badge
                                                variant="muted"
                                                className="ms-2"
                                            >
                                                {t('Archived')}
                                            </Badge>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap gap-1">
                                            {type.areas.map((a) => (
                                                <Badge key={a} variant="muted">
                                                    {areaLabel(a)}
                                                </Badge>
                                            ))}
                                        </div>
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {type.used}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap">
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Edit')}
                                            onClick={() => startEdit(type)}
                                        >
                                            <Pencil />
                                        </Button>
                                        {!type.locked &&
                                            (type.archived ? (
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={t('Restore')}
                                                    onClick={() =>
                                                        action.put(
                                                            typeRoutes.archive.url(
                                                                type.id,
                                                            ),
                                                            { archived: false },
                                                        )
                                                    }
                                                >
                                                    <ArchiveRestore />
                                                </Button>
                                            ) : (
                                                <ConfirmButton
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={t('Archive')}
                                                    title={t(
                                                        'Archive this document type?',
                                                    )}
                                                    description={t(
                                                        'It is no longer offered for new documents. Documents that have it keep it.',
                                                    )}
                                                    confirmLabel={t('Archive')}
                                                    onConfirm={() =>
                                                        action.put(
                                                            typeRoutes.archive.url(
                                                                type.id,
                                                            ),
                                                            { archived: true },
                                                        )
                                                    }
                                                >
                                                    <Archive />
                                                </ConfirmButton>
                                            ))}
                                        {!type.builtIn && type.used === 0 && (
                                            <ConfirmButton
                                                variant="ghost"
                                                size="icon"
                                                aria-label={t('Delete')}
                                                title={t(
                                                    'Delete this document type?',
                                                )}
                                                confirmLabel={t('Delete')}
                                                onConfirm={() =>
                                                    action.delete(
                                                        typeRoutes.destroy.url(
                                                            type.id,
                                                        ),
                                                    )
                                                }
                                            >
                                                <Trash2 />
                                            </ConfirmButton>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>
        </>
    );
}

DocumentTypes.layout = {
    breadcrumbs: [{ title: 'Document types', href: typeRoutes.index() }],
};
