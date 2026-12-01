import { Head, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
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
import { shortAddress } from '@/lib/crypto';
import wallets from '@/routes/finance/wallets';
import { Combobox } from '@/components/ui/combobox';
import {
    CategoryPicker,
    CounterpartyPicker,
} from '@/components/finance/pickers';

type RuleRow = {
    id: number;
    entityId: number;
    name: string;
    direction: string;
    counterpartyAddress: string | null;
    currency: string | null;
    action: string;
    categoryId: number | null;
    category: string | null;
    counterpartyId: number | null;
    counterparty: string | null;
    description: string | null;
    autoPost: boolean;
    priority: number;
    isActive: boolean;
};

type Props = {
    rules: RuleRow[];
    entities: { id: number; code: string; name: string }[];
    categories: { id: number; entityId: number; label: string; type: string }[];
    counterparties: { id: number; name: string }[];
};

export default function WalletRules({
    rules,
    entities,
    categories,
    counterparties,
}: Props) {
    const { t } = useTrans();
    const actionLabel: Record<string, string> = {
        expense: t('Expense'),
        income: t('Income'),
        fee: t('Network fee'),
        ignore: t('Ignore'),
    };
    const directionLabel: Record<string, string> = {
        in: t('Incoming'),
        out: t('Outgoing'),
        any: t('Any direction'),
    };

    return (
        <>
            <Head title={t('Wallet rules')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Wallet rules')}
                    description={t(
                        'Applied to newly imported transfers, lowest priority number first. Transfers between your own wallets are matched automatically.',
                    )}
                    actions={
                        <RuleDialog
                            entities={entities}
                            categories={categories}
                            counterparties={counterparties}
                            trigger={
                                <Button>
                                    <Plus />
                                    {t('Add rule')}
                                </Button>
                            }
                        />
                    }
                />
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Rule')}</TableHead>
                                <TableHead>{t('When')}</TableHead>
                                <TableHead>{t('Then')}</TableHead>
                                <TableHead className="w-24" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rules.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No rules yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {rules.map((r) => (
                                <TableRow
                                    key={r.id}
                                    className={
                                        r.isActive
                                            ? ''
                                            : 'text-muted-foreground'
                                    }
                                >
                                    <TableCell>
                                        <span className="font-medium">
                                            {r.name}
                                        </span>
                                        <div className="text-xs text-muted-foreground">
                                            {
                                                entities.find(
                                                    (e) => e.id === r.entityId,
                                                )?.code
                                            }{' '}
                                            ·{' '}
                                            {t('priority :n', {
                                                n: r.priority,
                                            })}
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-sm">
                                        {directionLabel[r.direction]}
                                        {r.counterpartyAddress && (
                                            <span className="font-mono">
                                                {' '}
                                                ·{' '}
                                                {shortAddress(
                                                    r.counterpartyAddress,
                                                    8,
                                                    6,
                                                )}
                                            </span>
                                        )}
                                        {r.currency && ` · ${r.currency}`}
                                    </TableCell>
                                    <TableCell className="text-sm">
                                        <Badge variant="outline">
                                            {actionLabel[r.action]}
                                        </Badge>{' '}
                                        {r.category}
                                        {r.counterparty &&
                                            ` · ${r.counterparty}`}
                                        {r.autoPost && (
                                            <Badge
                                                variant="secondary"
                                                className="ml-1"
                                            >
                                                {t('auto-post')}
                                            </Badge>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <RuleDialog
                                            rule={r}
                                            entities={entities}
                                            categories={categories}
                                            counterparties={counterparties}
                                            trigger={
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={t('Edit')}
                                                >
                                                    <Pencil />
                                                </Button>
                                            }
                                        />
                                        <ConfirmButton
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Delete')}
                                            title={t('Delete this rule?')}
                                            confirmLabel={t('Delete')}
                                            onConfirm={() =>
                                                action.delete(
                                                    wallets.rules.destroy.url(
                                                        r.id,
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

function RuleDialog({
    rule,
    entities,
    categories,
    counterparties,
    trigger,
}: { rule?: RuleRow; trigger: React.ReactNode } & Omit<Props, 'rules'>) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        entity_id: String(rule?.entityId ?? entities[0]?.id ?? ''),
        name: rule?.name ?? '',
        direction: rule?.direction ?? 'out',
        counterparty_address: rule?.counterpartyAddress ?? '',
        currency_code: rule?.currency ?? '',
        action: rule?.action ?? 'expense',
        category_id: rule?.categoryId ? String(rule.categoryId) : '',
        counterparty_id: rule?.counterpartyId
            ? String(rule.counterpartyId)
            : '',
        description: rule?.description ?? '',
        auto_post: rule?.autoPost ?? false,
        priority: rule?.priority ?? 100,
        is_active: rule?.isActive ?? true,
    });
    const wanted = form.data.action === 'income' ? 'revenue' : 'expense';
    // The other P&L side is excluded; balance-sheet accounts fit both.
    const unwanted = wanted === 'revenue' ? 'expense' : 'revenue';
    const options = categories.filter(
        (c) =>
            String(c.entityId) === form.data.entity_id && c.type !== unwanted,
    );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            category_id: d.category_id || null,
            counterparty_id: d.counterparty_id || null,
            currency_code: d.currency_code || null,
            counterparty_address: d.counterparty_address || null,
        }));
        const opts = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (rule) {
            form.put(wallets.rules.update.url(rule.id), opts);
        } else {
            form.post(wallets.rules.store.url(), opts);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {rule ? rule.name : t('Add rule')}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="r-name">{t('Name')}</Label>
                            <Input
                                id="r-name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                required
                                placeholder={t('e.g. Monthly hosting')}
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="r-entity">{t('Entity')}</Label>
                            <Combobox
                                id="r-entity"
                                value={
                                    form.data.entity_id == null
                                        ? ''
                                        : String(form.data.entity_id)
                                }
                                onChange={(v) =>
                                    form.setData((d) => ({
                                        ...d,
                                        entity_id: v,
                                        category_id: '',
                                    }))
                                }
                                options={entities.map((e) => ({
                                    value: String(e.id),
                                    label: e.code,
                                }))}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="r-direction">
                                {t('Direction')}
                            </Label>
                            <NativeSelect
                                id="r-direction"
                                value={form.data.direction}
                                onChange={(e) =>
                                    form.setData('direction', e.target.value)
                                }
                            >
                                <option value="out">{t('Outgoing')}</option>
                                <option value="in">{t('Incoming')}</option>
                                <option value="any">
                                    {t('Any direction')}
                                </option>
                            </NativeSelect>
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="r-address">
                                {t('Counterparty address (optional)')}
                            </Label>
                            <Input
                                id="r-address"
                                className="font-mono"
                                value={form.data.counterparty_address}
                                onChange={(e) =>
                                    form.setData(
                                        'counterparty_address',
                                        e.target.value,
                                    )
                                }
                                spellCheck={false}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="r-action">
                                {t('Then book as')}
                            </Label>
                            <NativeSelect
                                id="r-action"
                                value={form.data.action}
                                onChange={(e) =>
                                    form.setData((d) => ({
                                        ...d,
                                        action: e.target.value,
                                        category_id: '',
                                    }))
                                }
                            >
                                <option value="expense">{t('Expense')}</option>
                                <option value="income">{t('Income')}</option>
                                <option value="fee">{t('Network fee')}</option>
                                <option value="ignore">{t('Ignore')}</option>
                            </NativeSelect>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="r-priority">{t('Priority')}</Label>
                            <Input
                                id="r-priority"
                                type="number"
                                min={1}
                                max={1000}
                                value={form.data.priority}
                                onChange={(e) =>
                                    form.setData(
                                        'priority',
                                        Number(e.target.value),
                                    )
                                }
                            />
                        </div>
                        {form.data.action !== 'ignore' && (
                            <>
                                {form.data.action !== 'fee' && (
                                    <div className="grid gap-2">
                                        <Label htmlFor="r-category">
                                            {t('Category')}
                                        </Label>
                                        <CategoryPicker
                                            id="r-category"
                                            categories={options}
                                            value={form.data.category_id}
                                            onChange={(v) =>
                                                form.setData('category_id', v)
                                            }
                                        />
                                        <InputError
                                            message={form.errors.category_id}
                                        />
                                    </div>
                                )}
                                <div className="grid gap-2">
                                    <Label htmlFor="r-cp">
                                        {t('Counterparty')}
                                    </Label>
                                    <CounterpartyPicker
                                        id="r-cp"
                                        counterparties={counterparties}
                                        value={String(
                                            form.data.counterparty_id ?? '',
                                        )}
                                        onChange={(v) =>
                                            form.setData('counterparty_id', v)
                                        }
                                    />
                                </div>
                                <div className="grid gap-2 sm:col-span-2">
                                    <Label htmlFor="r-desc">
                                        {t('Description')}
                                    </Label>
                                    <Textarea
                                        rows={2}
                                        id="r-desc"
                                        value={form.data.description}
                                        onChange={(e) =>
                                            form.setData(
                                                'description',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                                <label className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        checked={form.data.auto_post}
                                        onCheckedChange={(v) =>
                                            form.setData(
                                                'auto_post',
                                                v === true,
                                            )
                                        }
                                    />
                                    {t('Post automatically (else a draft)')}
                                </label>
                            </>
                        )}
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={form.data.is_active}
                                onCheckedChange={(v) =>
                                    form.setData('is_active', v === true)
                                }
                            />
                            {t('Active')}
                        </label>
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

WalletRules.layout = {
    breadcrumbs: [{ title: 'Wallet rules', href: wallets.rules.index() }],
};
