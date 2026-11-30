import { Head, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Pencil, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { GroupBadge } from '@/components/group-badge';
import InputError from '@/components/input-error';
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
import { useTrans } from '@/hooks/use-trans';
import groupRoutes from '@/routes/holding/groups';

type Group = {
    id: number;
    name: string;
    color: string;
    description: string | null;
    entitiesCount: number;
};

export default function Groups({
    groups,
    colors,
}: {
    groups: Group[];
    colors: string[];
}) {
    const { t } = useTrans();
    const colorLabels: Record<string, string> = {
        slate: t('Grey'),
        red: t('Red'),
        amber: t('Amber'),
        green: t('Green'),
        teal: t('Teal'),
        blue: t('Blue'),
        violet: t('Violet'),
        pink: t('Pink'),
    };
    const [editing, setEditing] = useState<Group | null>(null);
    const form = useForm({
        name: '',
        color: colors[0] ?? 'slate',
        description: '',
    });

    const startEdit = (g: Group) => {
        setEditing(g);
        form.setData({
            name: g.name,
            color: g.color,
            description: g.description ?? '',
        });
    };

    const cancel = () => {
        setEditing(null);
        form.reset();
        form.clearErrors();
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = { preserveScroll: true, onSuccess: cancel };
        if (editing) {
            form.put(groupRoutes.update.url(editing.id), options);
        } else {
            form.post(groupRoutes.store.url(), options);
        }
    };

    return (
        <>
            <Head title={t('Entity groups')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Entity groups')}
                    description={t(
                        'Tags for filtering entities, e.g. by region or business line. Assign them on the entity form.',
                    )}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>
                            {editing ? t('Edit group') : t('Add group')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form
                            onSubmit={submit}
                            className="grid items-end gap-3 sm:grid-cols-[1fr_10rem_1.5fr_auto]"
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="group-name">{t('Name')}</Label>
                                <Input
                                    id="group-name"
                                    value={form.data.name}
                                    onChange={(e) =>
                                        form.setData('name', e.target.value)
                                    }
                                    required
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="group-color">
                                    {t('Colour')}
                                </Label>
                                <NativeSelect
                                    id="group-color"
                                    value={form.data.color}
                                    onChange={(e) =>
                                        form.setData('color', e.target.value)
                                    }
                                >
                                    {colors.map((c) => (
                                        <option key={c} value={c}>
                                            {colorLabels[c] ?? c}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="group-description">
                                    {t('Description')}
                                </Label>
                                <Input
                                    id="group-description"
                                    value={form.data.description}
                                    onChange={(e) =>
                                        form.setData(
                                            'description',
                                            e.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="flex gap-2">
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    {editing ? t('Save') : t('Add')}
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
                        <InputError
                            className="mt-2"
                            message={form.errors.name ?? form.errors.color}
                        />
                    </CardContent>
                </Card>

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Group')}</TableHead>
                                <TableHead>{t('Description')}</TableHead>
                                <TableHead>{t('Entities')}</TableHead>
                                <TableHead className="w-24" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {groups.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No groups yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {groups.map((g) => (
                                <TableRow key={g.id}>
                                    <TableCell>
                                        <GroupBadge
                                            name={g.name}
                                            color={g.color}
                                        />
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {g.description ?? '—'}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {g.entitiesCount}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Edit')}
                                            onClick={() => startEdit(g)}
                                        >
                                            <Pencil />
                                        </Button>
                                        <ConfirmButton
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Delete')}
                                            title={t('Delete this group?')}
                                            description={t(
                                                'Entities stay; they just lose this tag.',
                                            )}
                                            confirmLabel={t('Delete')}
                                            onConfirm={() =>
                                                action.delete(
                                                    groupRoutes.destroy.url(
                                                        g.id,
                                                    ),
                                                    { preserveScroll: true },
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

Groups.layout = {
    breadcrumbs: [{ title: 'Entity groups', href: groupRoutes.index() }],
};
