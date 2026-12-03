import { Head, router, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Archive, ArchiveRestore, Pencil, Plus } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { CountrySelect } from '@/components/country-select';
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
import { countryName } from '@/lib/intl';
import counterparties from '@/routes/finance/counterparties';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    name: string;
    kind: string;
    kindLabel: string;
    taxId: string | null;
    address: string | null;
    country: string | null;
    email: string | null;
    website: string | null;
    login: string | null;
    notes: string | null;
    archived: boolean;
    linesCount: number;
};

type Props = {
    counterparties: Paginated<Row>;
    filters: { search: string; archived: boolean };
    kinds: { value: string; label: string }[];
    countries: string[];
    canManage: boolean;
};

export default function Counterparties({
    counterparties: page,
    filters,
    kinds,
    countries,
    canManage,
}: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search);
    const apply = (next: { archived?: boolean }) =>
        router.get(
            counterparties.index().url,
            {
                search: search || undefined,
                archived: (next.archived ?? filters.archived) ? 1 : undefined,
            },
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title={t('Counterparties')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Counterparties')}
                    description={t(
                        'Vendors and customers, shared by all entities.',
                    )}
                    actions={
                        canManage && (
                            <CounterpartyDialog
                                kinds={kinds}
                                countries={countries}
                                trigger={
                                    <Button>
                                        <Plus />
                                        {t('Add counterparty')}
                                    </Button>
                                }
                            />
                        )
                    }
                />
                <form
                    className="flex flex-wrap items-center gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        apply({});
                    }}
                >
                    <Input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Search')}
                        aria-label={t('Search')}
                        className="max-w-xs"
                    />
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox
                            checked={filters.archived}
                            onCheckedChange={(v) =>
                                apply({ archived: v === true })
                            }
                        />
                        {t('Archived only')}
                    </label>
                </form>
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Name')}</TableHead>
                                <TableHead>{t('Kind')}</TableHead>
                                <TableHead>{t('Country')}</TableHead>
                                <TableHead>{t('Tax ID')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Postings')}
                                </TableHead>
                                <TableHead className="w-24" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {page.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No counterparties yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {page.data.map((c) => (
                                <TableRow key={c.id}>
                                    <TableCell>
                                        <span className="font-medium">
                                            {c.name}
                                        </span>
                                        {(c.email || c.website || c.login) && (
                                            <div className="flex flex-wrap gap-x-2 text-xs text-muted-foreground">
                                                {c.website && (
                                                    <a
                                                        href={c.website}
                                                        target="_blank"
                                                        rel="noreferrer noopener"
                                                        className="hover:underline"
                                                    >
                                                        {c.website.replace(
                                                            /^https?:\/\//,
                                                            '',
                                                        )}
                                                    </a>
                                                )}
                                                {c.login && (
                                                    <span>
                                                        {t('Login')}: {c.login}
                                                    </span>
                                                )}
                                                {c.email && (
                                                    <span>{c.email}</span>
                                                )}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <Badge variant="outline">
                                            {c.kindLabel}
                                        </Badge>
                                    </TableCell>
                                    <TableCell>
                                        {countryName(c.country, locale)}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {c.taxId ?? '—'}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {c.linesCount}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {canManage && (
                                            <>
                                                <CounterpartyDialog
                                                    kinds={kinds}
                                                    countries={countries}
                                                    counterparty={c}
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
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={
                                                        c.archived
                                                            ? t('Restore')
                                                            : t('Archive')
                                                    }
                                                    onClick={() =>
                                                        action.post(
                                                            counterparties.archive.url(
                                                                c.id,
                                                            ),
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    {c.archived ? (
                                                        <ArchiveRestore />
                                                    ) : (
                                                        <Archive />
                                                    )}
                                                </Button>
                                            </>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                <Pagination page={page} />
            </div>
        </>
    );
}

function CounterpartyDialog({
    kinds,
    countries,
    counterparty,
    trigger,
}: {
    kinds: Props['kinds'];
    countries: string[];
    counterparty?: Row;
    trigger: React.ReactNode;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        name: counterparty?.name ?? '',
        kind: counterparty?.kind ?? 'vendor',
        tax_id: counterparty?.taxId ?? '',
        address: counterparty?.address ?? '',
        country: counterparty?.country ?? '',
        email: counterparty?.email ?? '',
        website: counterparty?.website ?? '',
        login: counterparty?.login ?? '',
        notes: counterparty?.notes ?? '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                if (!counterparty) form.reset();
            },
        };
        if (counterparty) {
            form.put(counterparties.update.url(counterparty.id), options);
        } else {
            form.post(counterparties.store.url(), options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {counterparty
                                ? counterparty.name
                                : t('Add counterparty')}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="cp-name">{t('Name')}</Label>
                            <Input
                                id="cp-name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                required
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-kind">{t('Kind')}</Label>
                            <NativeSelect
                                id="cp-kind"
                                value={form.data.kind}
                                onChange={(e) =>
                                    form.setData('kind', e.target.value)
                                }
                            >
                                {kinds.map((k) => (
                                    <option key={k.value} value={k.value}>
                                        {k.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-country">{t('Country')}</Label>
                            <CountrySelect
                                id="cp-country"
                                codes={countries}
                                value={form.data.country}
                                onChange={(v) => form.setData('country', v)}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-tax">{t('Tax or VAT ID')}</Label>
                            <Input
                                id="cp-tax"
                                value={form.data.tax_id}
                                onChange={(e) =>
                                    form.setData('tax_id', e.target.value)
                                }
                            />
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="cp-address">
                                {t('Billing address')}
                            </Label>
                            <Textarea
                                id="cp-address"
                                rows={2}
                                value={form.data.address}
                                onChange={(e) =>
                                    form.setData('address', e.target.value)
                                }
                            />
                            <InputError message={form.errors.address} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-email">
                                {t('Email address')}
                            </Label>
                            <Input
                                id="cp-email"
                                type="email"
                                value={form.data.email}
                                onChange={(e) =>
                                    form.setData('email', e.target.value)
                                }
                            />
                            <InputError message={form.errors.email} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-website">{t('Website')}</Label>
                            <Input
                                id="cp-website"
                                inputMode="url"
                                placeholder="figma.com"
                                value={form.data.website}
                                onChange={(e) =>
                                    form.setData('website', e.target.value)
                                }
                            />
                            <InputError message={form.errors.website} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-login">{t('Login')}</Label>
                            <Input
                                id="cp-login"
                                autoComplete="off"
                                placeholder={t(
                                    'Email or username used on their site',
                                )}
                                value={form.data.login}
                                onChange={(e) =>
                                    form.setData('login', e.target.value)
                                }
                            />
                            <InputError message={form.errors.login} />
                        </div>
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

Counterparties.layout = {
    breadcrumbs: [{ title: 'Counterparties', href: counterparties.index() }],
};
