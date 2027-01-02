import { Head, Link, router } from '@inertiajs/react';
import { Link2, Pencil, Send, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { FilterBar } from '@/components/filter-bar';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { Money } from '@/components/money';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/hooks/use-trans';
import { action as act } from '@/lib/action';
import { shortAddress } from '@/lib/crypto';
import { formatDateTime } from '@/lib/format';
import { formatDate } from '@/lib/intl';
import drafts from '@/routes/finance/drafts';
import transactions from '@/routes/finance/transactions';
import type { Paginated } from '@/types';

type Line = {
    id: number;
    account: string;
    debit: string;
    credit: string;
    amount: string | null;
    lineCurrency: string;
    counterparty: string | null;
};

type Draft = {
    id: number;
    date: string;
    description: string;
    typeLabel: string;
    entity: string;
    currency: string;
    isIntercompany: boolean;
    createdBy: string | null;
    createdAt: string | null;
    total: string;
    lines: Line[];
    needsApproval: boolean;
    match: {
        id: number;
        wallet: string;
        direction: 'in' | 'out';
        amount: string;
        currency: string;
        occurredAt: string;
        hash: string;
    } | null;
    can: { post: boolean; edit: boolean; delete: boolean };
};

type Filters = {
    entity: number | null;
    search: string;
    creator: number | null;
};

type Props = {
    entries: Paginated<Draft>;
    filters: Filters;
    entities: { id: number; code: string }[];
    creators: { id: number; name: string }[];
};

export default function Drafts({
    entries,
    filters,
    entities,
    creators,
}: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search);
    const [selected, setSelected] = useState<number[]>([]);
    // Matched wallet transfers the user chose not to link.
    const [unlinked, setUnlinked] = useState<number[]>([]);

    const apply = (next: Partial<Filters>) => {
        setSelected([]);
        router.get(
            drafts.index().url,
            Object.fromEntries(
                Object.entries({ ...filters, search, ...next }).filter(
                    ([, v]) => v !== null && v !== '',
                ),
            ),
            { preserveState: true, replace: true },
        );
    };

    const links = (ids: number[]) =>
        Object.fromEntries(
            entries.data
                .filter(
                    (d) =>
                        ids.includes(d.id) &&
                        d.match &&
                        !unlinked.includes(d.id),
                )
                .map((d) => [d.id, d.match!.id]),
        );

    const run = (action: 'post' | 'delete', ids: number[]) =>
        act.post(
            drafts.bulk.url(),
            { action, ids, links: action === 'post' ? links(ids) : {} },
            {
                preserveScroll: true,
                onSuccess: () =>
                    setSelected((s) => s.filter((x) => !ids.includes(x))),
            },
        );

    const postable = entries.data.filter((d) => d.can.post).map((d) => d.id);
    const selectedPostable = selected.filter((id) => postable.includes(id));
    const selectedDeletable = selected.filter(
        (id) => entries.data.find((d) => d.id === id)?.can.delete,
    );
    const allSelected =
        entries.data.length > 0 && selected.length === entries.data.length;
    const toggle = (id: number, on: boolean) =>
        setSelected((s) => (on ? [...s, id] : s.filter((x) => x !== id)));

    return (
        <>
            <Head title={t('Drafts')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Drafts')}
                    description={t(
                        'Entries not in the books yet. Check the lines, then post or delete them, one by one or together.',
                    )}
                />

                <form
                    className="flex flex-wrap gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        apply({});
                    }}
                >
                    <Input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Search description')}
                        aria-label={t('Search description')}
                        className="max-w-xs max-sm:w-auto max-sm:min-w-0 max-sm:flex-1 max-sm:basis-36"
                    />
                    <FilterBar
                        count={
                            [filters.entity, filters.creator].filter(Boolean)
                                .length
                        }
                    >
                        <Combobox
                            aria-label={t('Entity')}
                            className="w-40"
                            value={String(filters.entity ?? '')}
                            onChange={(v) =>
                                apply({ entity: v ? Number(v) : null })
                            }
                            clearable
                            clearLabel={t('All entities')}
                            placeholder={t('All entities')}
                            options={entities.map((e) => ({
                                value: String(e.id),
                                label: e.code,
                            }))}
                        />
                        <Combobox
                            aria-label={t('Created by')}
                            className="w-48"
                            value={String(filters.creator ?? '')}
                            onChange={(v) =>
                                apply({ creator: v ? Number(v) : null })
                            }
                            clearable
                            clearLabel={t('Anyone')}
                            placeholder={t('Created by anyone')}
                            options={creators.map((c) => ({
                                value: String(c.id),
                                label: c.name,
                            }))}
                        />
                    </FilterBar>
                </form>

                {entries.data.length > 0 && (
                    <div className="sticky top-0 z-10 flex flex-wrap items-center gap-3 rounded-lg border bg-background/95 px-4 py-2 backdrop-blur">
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={allSelected}
                                onCheckedChange={(v) =>
                                    setSelected(
                                        v === true
                                            ? entries.data.map((d) => d.id)
                                            : [],
                                    )
                                }
                            />
                            {selected.length > 0
                                ? t(':n selected', {
                                      n: String(selected.length),
                                  })
                                : t('Select all on this page')}
                        </label>
                        <div className="ml-auto flex gap-2">
                            <Button
                                size="sm"
                                disabled={selectedPostable.length === 0}
                                onClick={() => run('post', selectedPostable)}
                            >
                                <Send />
                                {t('Post :n', {
                                    n: String(selectedPostable.length),
                                })}
                            </Button>
                            {selectedDeletable.length > 0 && (
                                <ConfirmButton
                                    size="sm"
                                    variant="outline"
                                    title={t('Delete :n drafts?', {
                                        n: String(selectedDeletable.length),
                                    })}
                                    description={t(
                                        'They are removed for good. Posted entries are not affected.',
                                    )}
                                    confirmLabel={t('Delete')}
                                    onConfirm={() =>
                                        run('delete', selectedDeletable)
                                    }
                                >
                                    <Trash2 />
                                    {t('Delete :n', {
                                        n: String(selectedDeletable.length),
                                    })}
                                </ConfirmButton>
                            )}
                        </div>
                    </div>
                )}

                {entries.data.length === 0 && (
                    <div className="surface py-12 text-center text-muted-foreground">
                        {t('No drafts. Everything is posted.')}
                    </div>
                )}

                <div className="flex flex-col gap-3">
                    {entries.data.map((d) => (
                        <div
                            key={d.id}
                            className="flex flex-col gap-3 surface p-4"
                        >
                            <div className="flex flex-wrap items-start gap-3">
                                <Checkbox
                                    className="mt-1"
                                    aria-label={t('Select')}
                                    checked={selected.includes(d.id)}
                                    onCheckedChange={(v) =>
                                        toggle(d.id, v === true)
                                    }
                                />
                                <div className="min-w-0 flex-1">
                                    <Link
                                        href={transactions.show(d.id)}
                                        className="font-medium hover:underline"
                                    >
                                        {d.description}
                                    </Link>
                                    <div className="text-xs text-muted-foreground">
                                        {formatDate(d.date, locale)} ·{' '}
                                        <span className="font-mono">
                                            {d.entity}
                                        </span>{' '}
                                        · {d.typeLabel}
                                        {d.createdBy &&
                                            ` · ${t('by :name', { name: d.createdBy })}, ${formatDateTime(d.createdAt, locale)}`}
                                    </div>
                                </div>
                                <div className="flex items-center gap-2">
                                    {d.isIntercompany && (
                                        <Badge variant="info">
                                            {t('Intercompany pair')}
                                        </Badge>
                                    )}
                                    {d.needsApproval && (
                                        <Badge variant="warning">
                                            {t('Needs approval')}
                                        </Badge>
                                    )}
                                    <Money
                                        value={d.total}
                                        currency={d.currency}
                                        className="font-medium"
                                    />
                                </div>
                            </div>

                            <table className="w-full text-sm">
                                <tbody>
                                    {d.lines.map((l) => (
                                        <tr
                                            key={l.id}
                                            className="border-t first:border-t-0"
                                        >
                                            <td className="py-1 pr-3">
                                                {l.account}
                                                {l.counterparty && (
                                                    <span className="text-muted-foreground">
                                                        {' '}
                                                        · {l.counterparty}
                                                    </span>
                                                )}
                                            </td>
                                            <td className="w-28 py-1 text-right">
                                                {Number(l.debit) !== 0 && (
                                                    <Money
                                                        value={l.debit}
                                                        hideCurrency
                                                        tone="none"
                                                    />
                                                )}
                                            </td>
                                            <td className="w-28 py-1 text-right">
                                                {Number(l.credit) !== 0 && (
                                                    <Money
                                                        value={l.credit}
                                                        hideCurrency
                                                        tone="none"
                                                    />
                                                )}
                                            </td>
                                            <td className="hidden w-36 py-1 text-right text-xs text-muted-foreground sm:table-cell">
                                                {l.amount && (
                                                    <Money
                                                        value={l.amount}
                                                        currency={
                                                            l.lineCurrency
                                                        }
                                                        tone="none"
                                                    />
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>

                            <div className="flex flex-wrap items-center gap-3">
                                {d.match ? (
                                    <label className="flex items-center gap-2 text-sm">
                                        <Checkbox
                                            checked={!unlinked.includes(d.id)}
                                            onCheckedChange={(v) =>
                                                setUnlinked((s) =>
                                                    v === true
                                                        ? s.filter(
                                                              (x) => x !== d.id,
                                                          )
                                                        : [...s, d.id],
                                                )
                                            }
                                        />
                                        <Link2 className="size-4 text-muted-foreground" />
                                        <span>
                                            {t(
                                                'On posting, link the wallet transfer',
                                            )}{' '}
                                            <Money
                                                value={
                                                    d.match.direction === 'out'
                                                        ? `-${d.match.amount}`
                                                        : d.match.amount
                                                }
                                                currency={d.match.currency}
                                                tone="flow"
                                            />{' '}
                                            <span className="text-muted-foreground">
                                                · {d.match.wallet} ·{' '}
                                                {formatDateTime(
                                                    d.match.occurredAt,
                                                    locale,
                                                )}{' '}
                                                ·{' '}
                                                <span className="font-mono">
                                                    {shortAddress(d.match.hash)}
                                                </span>
                                            </span>
                                        </span>
                                    </label>
                                ) : (
                                    <span />
                                )}
                                <div className="ml-auto flex flex-wrap justify-end gap-2">
                                    {d.can.edit && (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            asChild
                                        >
                                            <Link
                                                href={transactions.edit(d.id, {
                                                    query: { back: 'drafts' },
                                                })}
                                            >
                                                <Pencil />
                                                {t('Edit')}
                                            </Link>
                                        </Button>
                                    )}
                                    {d.can.delete && (
                                        <ConfirmButton
                                            size="sm"
                                            variant="ghost"
                                            title={t('Delete this draft?')}
                                            confirmLabel={t('Delete')}
                                            onConfirm={() =>
                                                run('delete', [d.id])
                                            }
                                        >
                                            <Trash2 />
                                            {t('Delete')}
                                        </ConfirmButton>
                                    )}
                                    {d.can.post && (
                                        <Button
                                            size="sm"
                                            onClick={() => run('post', [d.id])}
                                        >
                                            <Send />
                                            {d.match && !unlinked.includes(d.id)
                                                ? t('Post and link')
                                                : t('Post')}
                                        </Button>
                                    )}
                                </div>
                            </div>
                        </div>
                    ))}
                </div>

                <Pagination page={entries} />
            </div>
        </>
    );
}

Drafts.layout = {
    breadcrumbs: [{ title: 'Drafts', href: drafts.index() }],
};
