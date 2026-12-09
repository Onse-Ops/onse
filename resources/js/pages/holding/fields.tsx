import { Head, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Pencil, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import fieldRoutes from '@/routes/holding/fields';

type Field = {
    id: number;
    label: string;
    type: string;
    typeLabel: string;
    options: string[];
    /** Companies with a value in this field. */
    used: number;
};

/**
 * Settings → Company fields: extra details every company gets, filled in
 * on the entity form and shown with its details.
 */
export default function Fields({
    fields,
    types,
}: {
    fields: Field[];
    types: { value: string; label: string }[];
}) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<Field | null>(null);
    const form = useForm({
        label: '',
        type: types[0]?.value ?? 'text',
        // One choice per line in the textarea.
        options: '',
    });

    const startEdit = (f: Field) => {
        setEditing(f);
        form.clearErrors();
        form.setData({
            label: f.label,
            type: f.type,
            options: f.options.join('\n'),
        });
    };

    const cancel = () => {
        setEditing(null);
        form.reset();
        form.clearErrors();
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            options: data.options
                .split('\n')
                .map((o) => o.trim())
                .filter(Boolean),
        }));
        const options = { preserveScroll: true, onSuccess: cancel };
        if (editing) {
            form.put(fieldRoutes.update.url(editing.id), options);
        } else {
            form.post(fieldRoutes.store.url(), options);
        }
    };

    const errors = form.errors as Record<string, string | undefined>;
    const optionsError =
        errors.options ??
        Object.entries(errors).find(([k]) => k.startsWith('options.'))?.[1];

    return (
        <>
            <Head title={t('Company fields')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Company fields')}
                    description={t(
                        'Extra details every company gets, such as an LEI or the registered agent. Fill them in on the entity form.',
                    )}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {editing ? t('Edit field') : t('Add field')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form onSubmit={submit} className="grid gap-4">
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="field-label">
                                        {t('Name')}
                                    </Label>
                                    <Input
                                        id="field-label"
                                        value={form.data.label}
                                        placeholder={t('e.g. LEI')}
                                        onChange={(e) =>
                                            form.setData(
                                                'label',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError message={form.errors.label} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="field-type">
                                        {t('Kind')}
                                    </Label>
                                    <NativeSelect
                                        id="field-type"
                                        value={form.data.type}
                                        disabled={editing !== null}
                                        onChange={(e) =>
                                            form.setData('type', e.target.value)
                                        }
                                    >
                                        {types.map((ty) => (
                                            <option
                                                key={ty.value}
                                                value={ty.value}
                                            >
                                                {ty.label}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    {editing && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'The kind stays once the field exists.',
                                            )}
                                        </p>
                                    )}
                                    <InputError message={form.errors.type} />
                                </div>
                            </div>
                            {form.data.type === 'select' && (
                                <div className="grid gap-2">
                                    <Label htmlFor="field-options">
                                        {t('Choices')}
                                    </Label>
                                    <Textarea
                                        id="field-options"
                                        rows={4}
                                        placeholder={t('One per line')}
                                        value={form.data.options}
                                        onChange={(e) =>
                                            form.setData(
                                                'options',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError message={optionsError} />
                                </div>
                            )}
                            <div className="flex gap-2">
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    {editing ? t('Save') : t('Add field')}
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
                                <TableHead>{t('Field')}</TableHead>
                                <TableHead>{t('Kind')}</TableHead>
                                <TableHead>{t('Filled in')}</TableHead>
                                <TableHead className="w-40" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {fields.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No fields yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {fields.map((f, i) => (
                                <TableRow key={f.id}>
                                    <TableCell className="font-medium">
                                        {f.label}
                                    </TableCell>
                                    <TableCell>
                                        <Badge variant="muted">
                                            {f.typeLabel}
                                        </Badge>
                                        {f.type === 'select' && (
                                            <span className="ms-2 text-xs text-muted-foreground">
                                                {f.options.join(', ')}
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {t(':count companies', {
                                            count: f.used,
                                        })}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap">
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Move up')}
                                            disabled={i === 0}
                                            onClick={() =>
                                                action.put(
                                                    fieldRoutes.move.url(f.id),
                                                    { direction: 'up' },
                                                )
                                            }
                                        >
                                            <ArrowUp />
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Move down')}
                                            disabled={i === fields.length - 1}
                                            onClick={() =>
                                                action.put(
                                                    fieldRoutes.move.url(f.id),
                                                    { direction: 'down' },
                                                )
                                            }
                                        >
                                            <ArrowDown />
                                        </Button>
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Edit')}
                                            onClick={() => startEdit(f)}
                                        >
                                            <Pencil />
                                        </Button>
                                        <ConfirmButton
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Delete')}
                                            title={t('Delete this field?')}
                                            description={
                                                f.used > 0
                                                    ? t(
                                                          'Its values on :count companies are deleted too.',
                                                          { count: f.used },
                                                      )
                                                    : undefined
                                            }
                                            confirmLabel={t('Delete')}
                                            onConfirm={() =>
                                                action.delete(
                                                    fieldRoutes.destroy.url(
                                                        f.id,
                                                    ),
                                                )
                                            }
                                        >
                                            <Trash2 />
                                        </ConfirmButton>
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

Fields.layout = {
    breadcrumbs: [{ title: 'Company fields', href: fieldRoutes.index() }],
};
