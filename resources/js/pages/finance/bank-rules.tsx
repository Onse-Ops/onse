import { Head, useForm } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { AutoPost } from '@/components/finance/auto-post';
import {
    CategoryPicker,
    CounterpartyPicker,
} from '@/components/finance/pickers';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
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
import { action } from '@/lib/action';
import { moneyInCategories } from '@/lib/money-in-categories';
import bankRules from '@/routes/finance/bank-rules';

type Rule = {
    id: number;
    entityId: number;
    entity: string;
    direction: 'in' | 'out';
    text: string;
    categoryId: number;
    category: string | null;
    counterpartyId: number | null;
    counterparty: string | null;
    autoPost: boolean;
};

type Category = { id: number; entityId: number; label: string; type: string };

type Options = {
    entities: { id: number; code: string; name: string }[];
    expenseCategories: Category[];
    incomeCategories: Category[];
    counterparties: { id: number; name: string }[];
};

export default function BankRules({
    rules,
    ...options
}: { rules: Rule[] } & Options) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Bank rules')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Bank rules')}
                    description={t(
                        'How lines in the bank inbox are booked, by the words the bank writes on them. When several rules fit a line, the one with the longest text is used.',
                    )}
                    actions={
                        <RuleDialog
                            {...options}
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
                                <TableHead>{t('When')}</TableHead>
                                <TableHead>{t('Then')}</TableHead>
                                <TableHead>{t('Entity')}</TableHead>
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
                                        {t(
                                            'No rules yet. Add one here, or tick “Always like this” when you book a line.',
                                        )}
                                    </TableCell>
                                </TableRow>
                            )}
                            {rules.map((r) => (
                                <TableRow key={r.id}>
                                    <TableCell>
                                        <span className="font-medium">
                                            {r.text}
                                        </span>
                                        <div className="text-xs text-muted-foreground">
                                            {r.direction === 'out'
                                                ? t('Money out')
                                                : t('Money in')}
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-sm">
                                        {[r.category, r.counterparty]
                                            .filter(Boolean)
                                            .join(' · ')}
                                        {r.autoPost && (
                                            <Badge
                                                variant="secondary"
                                                className="ms-2"
                                            >
                                                {t('books by itself')}
                                            </Badge>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-sm">
                                        {r.entity}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap">
                                        <RuleDialog
                                            key={JSON.stringify(r)}
                                            rule={r}
                                            {...options}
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
                                                    bankRules.destroy.url(r.id),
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
    trigger,
    entities,
    expenseCategories,
    incomeCategories,
    counterparties,
}: { rule?: Rule; trigger: ReactNode } & Options) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        entity_id: String(rule?.entityId ?? entities[0]?.id ?? ''),
        direction: (rule?.direction ?? 'out') as 'in' | 'out',
        text: rule?.text ?? '',
        category_id: String(rule?.categoryId ?? ''),
        counterparty_id: String(rule?.counterpartyId ?? ''),
        auto_post: rule?.autoPost ?? false,
    });
    const categories = (
        form.data.direction === 'out'
            ? expenseCategories
            : moneyInCategories(incomeCategories, expenseCategories)
    ).filter((c) => String(c.entityId) === form.data.entity_id);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            counterparty_id: d.counterparty_id || null,
        }));
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                form.reset();
            },
        };
        if (rule) {
            form.put(bankRules.update.url(rule.id), options);
        } else {
            form.post(bankRules.store.url(), options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {rule ? rule.text : t('Add rule')}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="br-entity">{t('Entity')}</Label>
                        <Combobox
                            id="br-entity"
                            disabled={rule !== undefined}
                            value={form.data.entity_id}
                            onChange={(v) =>
                                form.setData((d) => ({
                                    ...d,
                                    entity_id: v,
                                    category_id: '',
                                }))
                            }
                            options={entities.map((e) => ({
                                value: String(e.id),
                                label: `${e.code} · ${e.name}`,
                            }))}
                        />
                        <InputError message={form.errors.entity_id} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="br-direction">{t('Direction')}</Label>
                        <NativeSelect
                            id="br-direction"
                            value={form.data.direction}
                            onChange={(e) =>
                                form.setData((d) => ({
                                    ...d,
                                    direction: e.target.value as 'in' | 'out',
                                    category_id: '',
                                }))
                            }
                        >
                            <option value="out">{t('Money out')}</option>
                            <option value="in">{t('Money in')}</option>
                        </NativeSelect>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="br-text">
                            {t('When the bank’s text has these words')}
                        </Label>
                        <Input
                            id="br-text"
                            value={form.data.text}
                            maxLength={120}
                            required
                            onChange={(e) =>
                                form.setData('text', e.target.value)
                            }
                        />
                        <InputError message={form.errors.text} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="br-category">{t('Category')}</Label>
                        <CategoryPicker
                            id="br-category"
                            categories={categories}
                            moneyIn={form.data.direction === 'in'}
                            value={form.data.category_id}
                            onChange={(v) => form.setData('category_id', v)}
                        />
                        <InputError message={form.errors.category_id} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="br-cp">{t('Counterparty')}</Label>
                        <CounterpartyPicker
                            id="br-cp"
                            counterparties={counterparties}
                            value={form.data.counterparty_id}
                            onChange={(v) => form.setData('counterparty_id', v)}
                        />
                        <InputError message={form.errors.counterparty_id} />
                    </div>
                    <AutoPost
                        error={form.errors.auto_post}
                        checked={form.data.auto_post}
                        onChange={(v) => form.setData('auto_post', v)}
                    />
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

BankRules.layout = {
    breadcrumbs: [{ title: 'Bank rules', href: bankRules.index() }],
};
