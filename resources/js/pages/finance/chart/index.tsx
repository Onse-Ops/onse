import { Head, useForm } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { EntityPicker } from '@/components/finance/entity-picker';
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
import { cn } from '@/lib/utils';
import chart from '@/routes/finance/chart';
import { statement } from '@/routes/finance/reports';

type Account = {
    id: number;
    parentId: number | null;
    code: string;
    name: string;
    type: string;
    typeLabel: string;
    currency: string | null;
    systemKey: string | null;
    isIntercompany: boolean;
    isPostable: boolean;
    isActive: boolean;
    isMoneyAccount: boolean;
    description: string | null;
    hasPostings: boolean;
};

type Props = {
    entity: { id: number; code: string; name: string; currency: string };
    entities: { id: number; code: string; name: string }[];
    accounts: Account[];
    types: { value: string; label: string }[];
    currencies: string[];
    canManage: boolean;
};

export default function ChartOfAccounts({
    entity,
    entities,
    accounts,
    types,
    currencies,
    canManage,
}: Props) {
    const { t } = useTrans();
    const depth = (a: Account): number => {
        let d = 0;
        let parent = accounts.find((p) => p.id === a.parentId);
        while (parent) {
            d++;
            parent = accounts.find((p) => p.id === parent!.parentId);
        }
        return d;
    };

    return (
        <>
            <Head title={t('Chart of accounts')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Chart of accounts')}
                    description={t(':entity · books in :currency', {
                        entity: entity.name,
                        currency: entity.currency,
                    })}
                    actions={
                        <>
                            <EntityPicker
                                entities={entities}
                                value={entity.id}
                                url={chart.index().url}
                            />
                            {canManage && (
                                <AddAccountDialog
                                    entity={entity}
                                    accounts={accounts}
                                    types={types}
                                    currencies={currencies}
                                />
                            )}
                        </>
                    }
                />

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Code')}</TableHead>
                                <TableHead>{t('Account')}</TableHead>
                                <TableHead>{t('Type')}</TableHead>
                                <TableHead className="w-12" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {accounts.map((a) => (
                                <TableRow
                                    key={a.id}
                                    className={cn(
                                        !a.isPostable &&
                                            'bg-muted/40 font-medium',
                                        !a.isActive && 'text-muted-foreground',
                                    )}
                                >
                                    <TableCell className="font-mono">
                                        {a.code}
                                    </TableCell>
                                    <TableCell>
                                        <div
                                            style={{
                                                paddingLeft: depth(a) * 16,
                                            }}
                                            className="flex flex-wrap items-center gap-2"
                                        >
                                            {a.isPostable ? (
                                                <a
                                                    href={
                                                        statement({
                                                            query: {
                                                                entity: entity.id,
                                                                account: a.id,
                                                            },
                                                        }).url
                                                    }
                                                    className="hover:underline"
                                                >
                                                    {a.name}
                                                </a>
                                            ) : (
                                                a.name
                                            )}
                                            {a.currency && (
                                                <Badge variant="outline">
                                                    {a.currency}
                                                </Badge>
                                            )}
                                            {a.systemKey && (
                                                <Badge variant="outline">
                                                    {t('System')}
                                                </Badge>
                                            )}
                                            {a.isIntercompany && (
                                                <Badge variant="outline">
                                                    {t('Intercompany')}
                                                </Badge>
                                            )}
                                            {!a.isActive && (
                                                <Badge variant="outline">
                                                    {t('Inactive')}
                                                </Badge>
                                            )}
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {a.typeLabel}
                                    </TableCell>
                                    <TableCell>
                                        {canManage && (
                                            <EditAccountDialog account={a} />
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

function AddAccountDialog({
    entity,
    accounts,
    types,
    currencies,
}: Pick<Props, 'entity' | 'accounts' | 'types' | 'currencies'>) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        entity_id: entity.id,
        code: '',
        name: '',
        type: 'expense',
        parent_id: '',
        is_postable: true,
        currency_code: '',
        is_intercompany: false,
        description: '',
    });
    const headers = accounts.filter((a) => !a.isPostable);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            entity_id: entity.id,
            parent_id: d.parent_id ? Number(d.parent_id) : null,
            currency_code: d.is_postable ? d.currency_code || null : null,
        }));
        form.post(chart.store.url(), {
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
                <Button>
                    <Plus />
                    {t('Add account')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Add account')}</DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="acc-code">{t('Code')}</Label>
                            <Input
                                id="acc-code"
                                className="font-mono"
                                value={form.data.code}
                                onChange={(e) =>
                                    form.setData('code', e.target.value)
                                }
                                required
                            />
                            <InputError message={form.errors.code} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="acc-type">{t('Type')}</Label>
                            <NativeSelect
                                id="acc-type"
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
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="acc-name">{t('Name')}</Label>
                            <Input
                                id="acc-name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                required
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="acc-parent">
                                {t('Group under')}
                            </Label>
                            <NativeSelect
                                id="acc-parent"
                                value={form.data.parent_id}
                                onChange={(e) =>
                                    form.setData('parent_id', e.target.value)
                                }
                            >
                                <option value="">{t('Top level')}</option>
                                {headers.map((h) => (
                                    <option key={h.id} value={h.id}>
                                        {h.code} · {h.name}
                                    </option>
                                ))}
                            </NativeSelect>
                            <InputError message={form.errors.parent_id} />
                        </div>
                        {form.data.is_postable && (
                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="acc-currency">
                                    {t('Kept in one currency (optional)')}
                                </Label>
                                <NativeSelect
                                    id="acc-currency"
                                    value={form.data.currency_code}
                                    onChange={(e) =>
                                        form.setData(
                                            'currency_code',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">
                                        {t('Any currency')}
                                    </option>
                                    {currencies.map((c) => (
                                        <option key={c} value={c}>
                                            {c}
                                        </option>
                                    ))}
                                </NativeSelect>
                                <InputError
                                    message={form.errors.currency_code}
                                />
                            </div>
                        )}
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={!form.data.is_postable}
                                onCheckedChange={(v) =>
                                    form.setData('is_postable', v !== true)
                                }
                            />
                            {t('Group only (no postings)')}
                        </label>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={form.data.is_intercompany}
                                onCheckedChange={(v) =>
                                    form.setData('is_intercompany', v === true)
                                }
                            />
                            {t('Intercompany')}
                        </label>
                    </div>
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

function EditAccountDialog({ account }: { account: Account }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const structural = !account.systemKey && !account.isMoneyAccount;
    const form = useForm({
        name: account.name,
        description: account.description ?? '',
        is_active: account.isActive,
        is_intercompany: account.isIntercompany,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(chart.update.url(account.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="ghost" size="icon" aria-label={t('Edit')}>
                    <Pencil />
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {account.code} · {account.name}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor={`name-${account.id}`}>
                            {t('Name')}
                        </Label>
                        <Input
                            id={`name-${account.id}`}
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor={`desc-${account.id}`}>
                            {t('Description')}
                        </Label>
                        <Input
                            id={`desc-${account.id}`}
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                        />
                    </div>
                    <InputError
                        message={(form.errors as Record<string, string>).active}
                    />
                    {structural ? (
                        <div className="flex flex-wrap gap-4">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.is_active}
                                    onCheckedChange={(v) =>
                                        form.setData('is_active', v === true)
                                    }
                                />
                                {t('Active')}
                            </label>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.is_intercompany}
                                    onCheckedChange={(v) =>
                                        form.setData(
                                            'is_intercompany',
                                            v === true,
                                        )
                                    }
                                />
                                {t('Intercompany')}
                            </label>
                        </div>
                    ) : (
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'System and money accounts stay active; only their name and description can change.',
                            )}
                        </p>
                    )}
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

ChartOfAccounts.layout = {
    breadcrumbs: [{ title: 'Chart of accounts', href: chart.index() }],
};
