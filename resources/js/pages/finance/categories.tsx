import { Head, useForm } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { EntityPicker } from '@/components/finance/entity-picker';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Combobox } from '@/components/ui/combobox';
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import categoryRoutes from '@/routes/finance/categories';
import { statement } from '@/routes/finance/reports';

type Kind = 'income' | 'expense';

type Category = {
    id: number;
    name: string;
    kind: Kind;
    group: string | null;
    lineId: number | null;
    active: boolean;
    canTurnOff: boolean;
};

type Line = { id: number; label: string };

type Props = {
    entity: { id: number; name: string };
    entities: { id: number; code: string; name: string }[];
    categories: Category[];
    groups: { id: number; name: string; kind: Kind }[];
    lines: Line[];
    canManage: boolean;
};

export default function Categories({
    entity,
    entities,
    categories,
    groups,
    lines,
    canManage,
}: Props) {
    const { t } = useTrans();
    const label = (id: number | null) => lines.find((l) => l.id === id)?.label;

    return (
        <>
            <Head title={t('Categories')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Categories')}
                    description={t(
                        'What money comes in for and what it is spent on. The report line says where a category is counted.',
                    )}
                    actions={
                        entities.length > 1 && (
                            <EntityPicker
                                entities={entities}
                                value={entity.id}
                                url={categoryRoutes.index().url}
                            />
                        )
                    }
                />

                {(['income', 'expense'] as const).map((kind) => (
                    <section key={kind} className="space-y-3">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-lg font-semibold">
                                {kind === 'income'
                                    ? t('Income')
                                    : t('Spending')}
                            </h2>
                            {canManage && (
                                <AddDialog
                                    // A fresh form for another company.
                                    key={entity.id}
                                    entityId={entity.id}
                                    kind={kind}
                                    groups={groups.filter(
                                        (g) => g.kind === kind,
                                    )}
                                    lines={lines}
                                />
                            )}
                        </div>
                        <div className="surface">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Category')}</TableHead>
                                        <TableHead className="hidden sm:table-cell">
                                            {t('Group')}
                                        </TableHead>
                                        <TableHead>
                                            {t('Report line')}
                                        </TableHead>
                                        {canManage && (
                                            <TableHead className="w-12" />
                                        )}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {categories
                                        .filter((c) => c.kind === kind)
                                        .map((c) => (
                                            <TableRow
                                                key={c.id}
                                                className={cn(
                                                    !c.active &&
                                                        'text-muted-foreground',
                                                )}
                                            >
                                                <TableCell>
                                                    <span className="flex flex-wrap items-center gap-2">
                                                        <a
                                                            href={
                                                                statement({
                                                                    query: {
                                                                        entity: entity.id,
                                                                        account:
                                                                            c.id,
                                                                    },
                                                                }).url
                                                            }
                                                            className="hover:underline"
                                                        >
                                                            {c.name}
                                                        </a>
                                                        {!c.active && (
                                                            <Badge variant="outline">
                                                                {t('Off')}
                                                            </Badge>
                                                        )}
                                                    </span>
                                                </TableCell>
                                                <TableCell className="hidden text-muted-foreground sm:table-cell">
                                                    {c.group}
                                                </TableCell>
                                                <TableCell>
                                                    {label(c.lineId) ?? (
                                                        <span className="text-warning">
                                                            {t('Not mapped')}
                                                        </span>
                                                    )}
                                                </TableCell>
                                                {canManage && (
                                                    <TableCell>
                                                        <EditDialog
                                                            category={c}
                                                            lines={lines}
                                                        />
                                                    </TableCell>
                                                )}
                                            </TableRow>
                                        ))}
                                </TableBody>
                            </Table>
                        </div>
                    </section>
                ))}
            </div>
        </>
    );
}

function LinePicker({
    lines,
    value,
    onChange,
    error,
}: {
    lines: Line[];
    value: string;
    onChange: (v: string) => void;
    error?: string;
}) {
    const { t } = useTrans();

    return (
        <div className="grid gap-2">
            <Label>{t('Report line')}</Label>
            <Combobox
                aria-label={t('Report line')}
                value={value}
                onChange={onChange}
                placeholder={t('Choose where it is counted')}
                options={lines.map((l) => ({
                    value: String(l.id),
                    label: l.label,
                }))}
            />
            <InputError message={error} />
        </div>
    );
}

function AddDialog({
    entityId,
    kind,
    groups,
    lines,
}: {
    entityId: number;
    kind: Kind;
    groups: Props['groups'];
    lines: Line[];
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        entity_id: entityId,
        name: '',
        // Nothing to choose from: no question.
        group_id: groups.length === 1 ? String(groups[0].id) : '',
        pnl_line_id: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(categoryRoutes.store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    <Plus />
                    {kind === 'income'
                        ? t('Add income category')
                        : t('Add spending category')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {kind === 'income'
                                ? t('Add income category')
                                : t('Add spending category')}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor={`name-${kind}`}>{t('Name')}</Label>
                        <Input
                            id={`name-${kind}`}
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            maxLength={255}
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    {groups.length !== 1 && (
                        <div className="grid gap-2">
                            <Label>{t('Group')}</Label>
                            <Combobox
                                aria-label={t('Group')}
                                value={form.data.group_id}
                                onChange={(v) => form.setData('group_id', v)}
                                placeholder={t('Choose a group')}
                                options={groups.map((g) => ({
                                    value: String(g.id),
                                    label: g.name,
                                }))}
                            />
                        </div>
                    )}
                    <InputError message={form.errors.group_id} />
                    <LinePicker
                        lines={lines}
                        value={form.data.pnl_line_id}
                        onChange={(v) => form.setData('pnl_line_id', v)}
                        error={form.errors.pnl_line_id}
                    />
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {t('Add')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function EditDialog({
    category,
    lines,
}: {
    category: Category;
    lines: Line[];
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button
                    variant="ghost"
                    size="icon"
                    aria-label={t('Edit :name', { name: category.name })}
                >
                    <Pencil />
                </Button>
            </DialogTrigger>
            <DialogContent>
                {/* Mounted with the dialog, so it starts from what is saved. */}
                <EditForm
                    category={category}
                    lines={lines}
                    onSaved={() => setOpen(false)}
                />
            </DialogContent>
        </Dialog>
    );
}

function EditForm({
    category,
    lines,
    onSaved,
}: {
    category: Category;
    lines: Line[];
    onSaved: () => void;
}) {
    const { t } = useTrans();
    const form = useForm({
        name: category.name,
        pnl_line_id: category.lineId === null ? '' : String(category.lineId),
        active: category.active,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(categoryRoutes.update.url(category.id), {
            preserveScroll: true,
            onSuccess: onSaved,
        });
    };

    return (
        <form onSubmit={submit} className="grid gap-4">
            <DialogHeader>
                <DialogTitle>{category.name}</DialogTitle>
                <DialogDescription>
                    {t('Changes show in every report, for past months too.')}
                </DialogDescription>
            </DialogHeader>
            <div className="grid gap-2">
                <Label htmlFor={`name-${category.id}`}>{t('Name')}</Label>
                <Input
                    id={`name-${category.id}`}
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                    maxLength={255}
                    required
                />
                <InputError message={form.errors.name} />
            </div>
            <LinePicker
                lines={lines}
                value={form.data.pnl_line_id}
                onChange={(v) => form.setData('pnl_line_id', v)}
                error={form.errors.pnl_line_id}
            />
            {category.canTurnOff ? (
                <div className="grid gap-1">
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox
                            checked={form.data.active}
                            onCheckedChange={(v) =>
                                form.setData('active', v === true)
                            }
                        />
                        {t('Can be chosen')}
                    </label>
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'Turned off, it stays in reports but is no longer offered.',
                        )}
                    </p>
                    <InputError message={form.errors.active} />
                </div>
            ) : (
                <p className="text-xs text-muted-foreground">
                    {t('The app books here itself, so it stays on.')}
                </p>
            )}
            <DialogFooter>
                <Button type="submit" disabled={form.processing}>
                    {t('Save')}
                </Button>
            </DialogFooter>
        </form>
    );
}

Categories.layout = {
    breadcrumbs: [{ title: 'Categories', href: categoryRoutes.index() }],
};
