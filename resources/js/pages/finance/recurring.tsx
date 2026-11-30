import { Head, Link, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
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
import {
    AmountInput,
    CategoryPicker,
    CounterpartyPicker,
    EntityPicker,
    MoneyAccountPicker,
} from '@/components/finance/pickers';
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
import { formatDate, todayLocal } from '@/lib/intl';
import { formatAmount } from '@/lib/money';
import recurring from '@/routes/finance/recurring';
import transactions from '@/routes/finance/transactions';

type Template = {
    id: number;
    entityId: number;
    entity: string;
    type: 'expense' | 'income';
    moneyAccountId: number;
    account: string;
    currency: string;
    categoryId: number;
    category: string;
    counterpartyId: number | null;
    amount: string;
    description: string;
    everyMonths: number;
    nextDate: string;
    endDate: string | null;
    isActive: boolean;
    finished: boolean;
    lastEntryId: number | null;
    createdBy: string | null;
    canManage: boolean;
};

type Options = {
    entities: { id: number; code: string; name: string }[];
    moneyAccounts: {
        id: number;
        entityId: number;
        name: string;
        currency: string;
    }[];
    expenseCategories: { id: number; entityId: number; label: string }[];
    incomeCategories: { id: number; entityId: number; label: string }[];
    counterparties: { id: number; name: string }[];
};

export default function Recurring({
    templates,
    ...options
}: Options & { templates: Template[] }) {
    const { t, locale } = useTrans();
    const every = (m: number) =>
        ({
            1: t('Monthly'),
            3: t('Quarterly'),
            6: t('Every six months'),
            12: t('Yearly'),
        })[m] ?? m;

    return (
        <>
            <Head title={t('Recurring')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Recurring')}
                    description={t(
                        'Rent, subscriptions and other regular payments: a draft is created on each date for you to review and post.',
                    )}
                    actions={
                        options.entities.length > 0 && (
                            <TemplateDialog
                                options={options}
                                trigger={
                                    <Button>
                                        <Plus />
                                        {t('New template')}
                                    </Button>
                                }
                            />
                        )
                    }
                />
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Description')}</TableHead>
                                <TableHead>{t('Account')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Amount')}
                                </TableHead>
                                <TableHead>{t('Next')}</TableHead>
                                <TableHead className="w-24" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {templates.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No recurring templates.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {templates.map((x) => (
                                <TableRow
                                    key={x.id}
                                    className={
                                        x.isActive
                                            ? ''
                                            : 'text-muted-foreground'
                                    }
                                >
                                    <TableCell>
                                        <div className="font-medium">
                                            {x.description}{' '}
                                            {!x.isActive && (
                                                <Badge variant="outline">
                                                    {x.finished
                                                        ? t('Finished')
                                                        : t('Paused')}
                                                </Badge>
                                            )}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {x.entity} · {x.category} ·{' '}
                                            {every(x.everyMonths)}
                                        </div>
                                    </TableCell>
                                    <TableCell>{x.account}</TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatAmount(
                                            x.type === 'expense'
                                                ? `-${x.amount}`
                                                : x.amount,
                                            x.currency,
                                            locale,
                                            { signed: true },
                                        )}
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        {formatDate(x.nextDate, locale)}
                                        {x.lastEntryId && (
                                            <Link
                                                href={transactions.show(
                                                    x.lastEntryId,
                                                )}
                                                className="block text-xs text-muted-foreground hover:underline"
                                            >
                                                {t('Last draft')}
                                            </Link>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap">
                                        {x.canManage && (
                                            <>
                                                <TemplateDialog
                                                    options={options}
                                                    template={x}
                                                    trigger={
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            aria-label={t(
                                                                'Edit',
                                                            )}
                                                        >
                                                            <Pencil />
                                                        </Button>
                                                    }
                                                />
                                                <ConfirmButton
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={t('Delete')}
                                                    title={t(
                                                        'Delete this template?',
                                                    )}
                                                    description={t(
                                                        'Drafts already created stay.',
                                                    )}
                                                    confirmLabel={t('Delete')}
                                                    onConfirm={() =>
                                                        action.delete(
                                                            recurring.destroy.url(
                                                                x.id,
                                                            ),
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    <Trash2 />
                                                </ConfirmButton>
                                            </>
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

function TemplateDialog({
    options,
    template,
    trigger,
}: {
    options: Options;
    template?: Template;
    trigger: ReactNode;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        entity_id: String(template?.entityId ?? options.entities[0]?.id ?? ''),
        type: template?.type ?? 'expense',
        money_account_id: String(template?.moneyAccountId ?? ''),
        category_id: String(template?.categoryId ?? ''),
        counterparty_id: template?.counterpartyId
            ? String(template.counterpartyId)
            : '',
        amount: template?.amount ?? '',
        description: template?.description ?? '',
        every_months: String(template?.everyMonths ?? 1),
        next_date: template?.nextDate ?? todayLocal(),
        end_date: template?.endDate ?? '',
        is_active: template?.isActive ?? true,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const accounts = options.moneyAccounts.filter(
        (m) => String(m.entityId) === form.data.entity_id,
    );
    const account = accounts.find(
        (m) => String(m.id) === form.data.money_account_id,
    );
    const categories = (
        form.data.type === 'income'
            ? options.incomeCategories
            : options.expenseCategories
    ).filter((c) => String(c.entityId) === form.data.entity_id);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            counterparty_id: d.counterparty_id || null,
            end_date: d.end_date || null,
        }));
        const o = { preserveScroll: true, onSuccess: () => setOpen(false) };
        if (template) {
            form.put(recurring.update.url(template.id), o);
        } else {
            form.post(recurring.store.url(), o);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {template ? t('Edit template') : t('New template')}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <F id="r-entity" label={t('Entity')}>
                            <EntityPicker
                                id="r-entity"
                                entities={options.entities}
                                value={form.data.entity_id}
                                disabled={!!template}
                                onChange={(v) =>
                                    form.setData((d) => ({
                                        ...d,
                                        entity_id: v,
                                        money_account_id: '',
                                        category_id: '',
                                    }))
                                }
                            />
                        </F>
                        <F id="r-type" label={t('Type')}>
                            <NativeSelect
                                id="r-type"
                                value={form.data.type}
                                onChange={(e) =>
                                    form.setData((d) => ({
                                        ...d,
                                        type: e.target.value as
                                            | 'expense'
                                            | 'income',
                                        category_id: '',
                                    }))
                                }
                            >
                                <option value="expense">{t('Expense')}</option>
                                <option value="income">{t('Income')}</option>
                            </NativeSelect>
                        </F>
                        <div className="sm:col-span-2">
                            <F
                                id="r-account"
                                label={
                                    form.data.type === 'income'
                                        ? t('Received into')
                                        : t('Paid from')
                                }
                                error={errors.money_account_id}
                            >
                                <MoneyAccountPicker
                                    id="r-account"
                                    accounts={accounts}
                                    value={form.data.money_account_id}
                                    onChange={(v) =>
                                        form.setData('money_account_id', v)
                                    }
                                />
                            </F>
                        </div>
                        {account ? (
                            <>
                                <F
                                    id="r-amount"
                                    label={t('Amount')}
                                    error={errors.amount}
                                >
                                    <AmountInput
                                        id="r-amount"
                                        currency={account.currency}
                                        value={form.data.amount}
                                        onChange={(v) =>
                                            form.setData('amount', v)
                                        }
                                        required
                                    />
                                </F>
                                <F
                                    id="r-cat"
                                    label={t('Category')}
                                    error={errors.category_id}
                                >
                                    <CategoryPicker
                                        id="r-cat"
                                        categories={categories}
                                        value={form.data.category_id}
                                        onChange={(v) =>
                                            form.setData('category_id', v)
                                        }
                                    />
                                </F>
                                <F id="r-every" label={t('Repeats')}>
                                    <NativeSelect
                                        id="r-every"
                                        value={form.data.every_months}
                                        onChange={(e) =>
                                            form.setData(
                                                'every_months',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="1">
                                            {t('Monthly')}
                                        </option>
                                        <option value="3">
                                            {t('Quarterly')}
                                        </option>
                                        <option value="6">
                                            {t('Every six months')}
                                        </option>
                                        <option value="12">
                                            {t('Yearly')}
                                        </option>
                                    </NativeSelect>
                                </F>
                                <F
                                    id="r-cp"
                                    label={t('Counterparty')}
                                    error={errors.counterparty_id}
                                >
                                    <CounterpartyPicker
                                        id="r-cp"
                                        counterparties={options.counterparties}
                                        value={form.data.counterparty_id}
                                        onChange={(v) =>
                                            form.setData('counterparty_id', v)
                                        }
                                    />
                                </F>
                                <F
                                    id="r-next"
                                    label={t('Next date')}
                                    error={errors.next_date}
                                >
                                    <Input
                                        id="r-next"
                                        type="date"
                                        value={form.data.next_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'next_date',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                </F>
                                <F
                                    id="r-end"
                                    label={t('Until (optional)')}
                                    error={errors.end_date}
                                >
                                    <Input
                                        id="r-end"
                                        type="date"
                                        value={form.data.end_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'end_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </F>
                                <div className="sm:col-span-2">
                                    <F
                                        id="r-desc"
                                        label={t('Description')}
                                        error={errors.description}
                                    >
                                        <Textarea
                                            id="r-desc"
                                            rows={2}
                                            value={form.data.description}
                                            onChange={(e) =>
                                                form.setData(
                                                    'description',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder={t(
                                                'e.g. Office rent, Kyiv',
                                            )}
                                            required
                                        />
                                    </F>
                                </div>
                                <label className="flex items-center gap-2 text-sm sm:col-span-2">
                                    <Checkbox
                                        checked={form.data.is_active}
                                        onCheckedChange={(v) =>
                                            form.setData(
                                                'is_active',
                                                v === true,
                                            )
                                        }
                                    />
                                    {t('Active')}
                                </label>
                            </>
                        ) : (
                            <p className="rounded-md border border-dashed px-3 py-2 text-sm text-muted-foreground sm:col-span-2">
                                {accounts.length === 0
                                    ? t('This entity has no accounts yet.')
                                    : t(
                                          'Choose the account first: the amount is in its currency.',
                                      )}
                            </p>
                        )}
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

function F({
    id,
    label,
    error,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}

Recurring.layout = {
    breadcrumbs: [{ title: 'Recurring', href: recurring.index() }],
};
