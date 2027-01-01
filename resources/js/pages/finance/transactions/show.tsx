import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Money } from '@/components/money';
import { shortAddress } from '@/lib/crypto';
import {
    Download,
    ExternalLink,
    Link2,
    Paperclip,
    Pencil,
    RotateCcw,
    Send,
    Trash2,
    Workflow,
} from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { HistoryButton } from '@/components/activity/activity-card';
import { StatusBadge } from '@/components/finance/status-badge';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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
import { Textarea } from '@/components/ui/textarea';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatDateTime } from '@/lib/format';
import { formatDate, todayLocal } from '@/lib/intl';
import { formatAmount, isZero } from '@/lib/money';
import postingRules from '@/routes/finance/rules';
import transactions from '@/routes/finance/transactions';

type Line = {
    id: number;
    account: { id: number; code: string; name: string };
    debit: string;
    credit: string;
    amount: string;
    currency: string;
    rate: string;
    counterparty: string | null;
    description: string | null;
};

type Entry = {
    id: number;
    number: string | null;
    date: string;
    description: string;
    type: string;
    typeLabel: string;
    status: string;
    entity: { id: number; code: string; name: string; currency: string };
    createdBy: string | null;
    createdAt: string | null;
    postedBy: string | null;
    postedAt: string | null;
    reversalOf: { id: number; number: string } | null;
    reversedBy: { id: number; number: string } | null;
    sibling: { id: number; number: string | null; entity: string } | null;
    lines: Line[];
    totalDebit: string;
    totalCredit: string;
    descriptionHistory: {
        id: number;
        old: string;
        new: string;
        by: string | null;
        at: string;
    }[];
    attachments: {
        id: number;
        name: string;
        size: number;
        uploadedBy: string | null;
    }[];
};

type Onchain = {
    transfers: {
        id: number;
        wallet: string;
        direction: 'in' | 'out' | 'self';
        amount: string;
        currency: string;
        fee: string | null;
        feeCurrency: string | null;
        occurredAt: string;
        hash: string;
        explorerUrl: string | null;
    }[];
    unmatched: string[];
};

type Props = {
    entry: Entry;
    onchain?: Onchain | null;
    needsApproval?: boolean;
    /** The posting rule it was recorded by, and what was entered. */
    rule?: {
        id: number;
        name: string;
        version: number;
        values: { label: string; value: string }[];
    } | null;
    can: {
        makeRule: boolean;
        edit: boolean;
        post: boolean;
        delete: boolean;
        reverse: boolean;
        attach: boolean;
        describe: boolean;
    };
};

export default function TransactionShow({
    entry,
    onchain = null,
    can,
    needsApproval = false,
    rule = null,
}: Props) {
    const { t, locale } = useTrans();
    const errors = usePage().props.errors as Record<string, string>;
    const currency = entry.entity.currency;

    return (
        <>
            <Head title={entry.number ?? entry.description} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                {needsApproval && (
                    <div className="rounded-md border border-warning/30 bg-warning-soft p-3 text-sm text-warning">
                        {can.post
                            ? t(
                                  'Above the approval limit: you can approve it by posting.',
                              )
                            : t(
                                  'Above the approval limit: waiting for a second approver.',
                              )}
                    </div>
                )}
                <PageHeader
                    title={entry.description}
                    description={`${entry.typeLabel} · ${entry.entity.code} · ${formatDate(entry.date, locale)}`}
                    actions={
                        <>
                            <HistoryButton
                                subject={`JournalEntry:${entry.id}`}
                            />
                            {can.edit && (
                                <Button variant="outline" asChild>
                                    <Link href={transactions.edit(entry.id)}>
                                        <Pencil />
                                        {t('Edit')}
                                    </Link>
                                </Button>
                            )}
                            {can.post && (
                                <Button
                                    onClick={() =>
                                        action.post(
                                            transactions.post.url(entry.id),
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <Send />
                                    {t('Post')}
                                </Button>
                            )}
                            {can.makeRule && (
                                <Button variant="outline" asChild>
                                    <Link
                                        href={postingRules.create({
                                            query: { entry: entry.id },
                                        })}
                                    >
                                        <Workflow />
                                        {t('Make a rule')}
                                    </Link>
                                </Button>
                            )}
                            {can.describe && (
                                <DescriptionDialog entry={entry} />
                            )}
                            {can.reverse && <ReverseDialog entry={entry} />}
                            {can.delete && (
                                <ConfirmButton
                                    title={t('Delete this draft?')}
                                    description={
                                        entry.sibling
                                            ? t(
                                                  'The linked entry in the other entity is deleted too.',
                                              )
                                            : t('This cannot be undone.')
                                    }
                                    confirmLabel={t('Delete')}
                                    onConfirm={() =>
                                        action.delete(
                                            transactions.destroy.url(entry.id),
                                        )
                                    }
                                >
                                    <Trash2 />
                                    {t('Delete')}
                                </ConfirmButton>
                            )}
                        </>
                    }
                />
                <InputError
                    message={
                        errors.entry ??
                        errors.lines ??
                        errors.date ??
                        errors.post
                    }
                />

                <div className="flex flex-wrap items-center gap-3 text-sm">
                    <StatusBadge status={entry.status} />
                    {entry.number && (
                        <span className="font-mono">{entry.number}</span>
                    )}
                    {entry.reversalOf && (
                        <span>
                            {t('Reverses')}{' '}
                            <Link
                                className="font-mono hover:underline"
                                href={transactions.show(entry.reversalOf.id)}
                            >
                                {entry.reversalOf.number}
                            </Link>
                        </span>
                    )}
                    {entry.reversedBy && (
                        <span>
                            {t('Reversed by')}{' '}
                            <Link
                                className="font-mono hover:underline"
                                href={transactions.show(entry.reversedBy.id)}
                            >
                                {entry.reversedBy.number}
                            </Link>
                        </span>
                    )}
                    {entry.sibling && (
                        <span>
                            {t('Linked entry in :entity:', {
                                entity: entry.sibling.entity,
                            })}{' '}
                            <Link
                                className="font-mono hover:underline"
                                href={transactions.show(entry.sibling.id)}
                            >
                                {entry.sibling.number ?? t('draft')}
                            </Link>
                        </span>
                    )}
                </div>

                {entry.status === 'draft' && (
                    <Alert>
                        <AlertDescription>
                            {t(
                                'This is a draft: it is not in the books until it is posted.',
                            )}
                        </AlertDescription>
                    </Alert>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Journal')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Account')}</TableHead>
                                    <TableHead className="text-right">
                                        {t('Debit, :currency', { currency })}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Credit, :currency', { currency })}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Original amount')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {entry.lines.map((l) => (
                                    <TableRow key={l.id}>
                                        <TableCell>
                                            <span className="font-mono text-xs">
                                                {l.account.code}
                                            </span>{' '}
                                            {l.account.name}
                                            {(l.counterparty ||
                                                (l.description &&
                                                    l.description !==
                                                        entry.description)) && (
                                                <div className="text-xs text-muted-foreground">
                                                    {[
                                                        l.counterparty,
                                                        l.description !==
                                                        entry.description
                                                            ? l.description
                                                            : null,
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </div>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {isZero(l.debit)
                                                ? ''
                                                : formatAmount(
                                                      l.debit,
                                                      null,
                                                      locale,
                                                      { minDecimals: 2 },
                                                  )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {isZero(l.credit)
                                                ? ''
                                                : formatAmount(
                                                      l.credit,
                                                      null,
                                                      locale,
                                                      { minDecimals: 2 },
                                                  )}
                                        </TableCell>
                                        <TableCell className="text-right text-xs text-muted-foreground tabular-nums">
                                            {l.currency !== currency && (
                                                <>
                                                    <Money
                                                        value={l.amount}
                                                        currency={l.currency}
                                                    />
                                                    <div>@ {l.rate}</div>
                                                </>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                <TableRow className="font-medium">
                                    <TableCell>{t('Total')}</TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        <Money
                                            value={entry.totalDebit}
                                            minDecimals={2}
                                        />
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        <Money
                                            value={entry.totalCredit}
                                            minDecimals={2}
                                        />
                                    </TableCell>
                                    <TableCell />
                                </TableRow>
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                {rule && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('Recorded by “:rule”, version :n', {
                                    rule: rule.name,
                                    n: rule.version,
                                })}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <dl className="grid gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
                                {rule.values.map((v, i) => (
                                    <div key={i}>
                                        <dt className="text-muted-foreground">
                                            {v.label}
                                        </dt>
                                        <dd>{v.value}</dd>
                                    </div>
                                ))}
                            </dl>
                        </CardContent>
                    </Card>
                )}

                {onchain &&
                    (onchain.transfers.length > 0 ||
                        onchain.unmatched.length > 0) && (
                        <OnchainCard onchain={onchain} />
                    )}

                {entry.descriptionHistory.length > 0 && (
                    <DescriptionHistory entry={entry} />
                )}

                <Attachments entry={entry} canAttach={can.attach} />

                <p className="text-xs text-muted-foreground">
                    {t('Created by :name', {
                        name: entry.createdBy ?? t('System'),
                    })}{' '}
                    · {formatDateTime(entry.createdAt, locale)}
                    {entry.postedAt && (
                        <>
                            {' · '}
                            {t('Posted by :name', {
                                name: entry.postedBy ?? t('System'),
                            })}{' '}
                            · {formatDateTime(entry.postedAt, locale)}
                        </>
                    )}
                </p>
            </div>
        </>
    );
}

function DescriptionDialog({ entry }: { entry: Entry }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({ description: entry.description });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(transactions.description.url(entry.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(next) => {
                setOpen(next);
                if (next) {
                    form.setData('description', entry.description);
                    form.clearErrors();
                }
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline">
                    <Pencil />
                    {t('Edit description')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Edit description')}</DialogTitle>
                    </DialogHeader>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Only the description changes; amounts and accounts stay as posted. The former description is kept in the history.',
                        )}
                    </p>
                    <div className="grid gap-2">
                        <Label htmlFor="entry-description">
                            {t('Description')}
                        </Label>
                        <Textarea
                            id="entry-description"
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                            maxLength={500}
                            required
                        />
                        <InputError
                            message={
                                form.errors.description ??
                                (form.errors as Record<string, string>).entry
                            }
                        />
                    </div>
                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                form.data.description.trim() === '' ||
                                form.data.description.trim() ===
                                    entry.description
                            }
                        >
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function DescriptionHistory({ entry }: { entry: Entry }) {
    const { t, locale } = useTrans();

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Description history')}</CardTitle>
            </CardHeader>
            <CardContent>
                <ul className="grid gap-3 text-sm">
                    {entry.descriptionHistory.map((c) => (
                        <li key={c.id} className="grid gap-1">
                            <div className="text-xs text-muted-foreground">
                                {formatDateTime(c.at, locale)} ·{' '}
                                {c.by ?? t('System')}
                            </div>
                            <div className="text-muted-foreground line-through">
                                {c.old}
                            </div>
                            <div>{c.new}</div>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

function ReverseDialog({ entry }: { entry: Entry }) {
    const { t, locale } = useTrans();
    const [open, setOpen] = useState(false);
    // Undone on its own day, or both values would stand in between.
    const ownDay = entry.type === 'value';
    const form = useForm({
        date: ownDay ? entry.date : todayLocal(),
        reason: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(transactions.reverse.url(entry.id), {
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline">
                    <RotateCcw />
                    {t('Reverse')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Reverse this entry?')}</DialogTitle>
                    </DialogHeader>
                    <p className="text-sm text-muted-foreground">
                        {ownDay
                            ? t('It is undone on its own day, :date.', {
                                  date: formatDate(entry.date, locale),
                              })
                            : entry.sibling
                              ? t(
                                    'A mirror entry is posted in both entities. The originals stay in the books.',
                                )
                              : t(
                                    'A mirror entry is posted on the chosen date. The original stays in the books.',
                                )}
                    </p>
                    <div className="grid gap-2">
                        <Label htmlFor="reverse-date">
                            {t('Reversal date')}
                        </Label>
                        <Input
                            id="reverse-date"
                            type="date"
                            value={form.data.date}
                            min={entry.date}
                            disabled={ownDay}
                            onChange={(e) =>
                                form.setData('date', e.target.value)
                            }
                        />
                        <InputError
                            message={
                                form.errors.date ??
                                (form.errors as Record<string, string>).entry
                            }
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="reverse-reason">{t('Reason')}</Label>
                        <Input
                            id="reverse-reason"
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                            placeholder={t('e.g. Booked twice')}
                            maxLength={255}
                            required
                        />
                        <p className="text-xs text-muted-foreground">
                            {t('Shown on the Reversals page.')}
                        </p>
                        <InputError message={form.errors.reason} />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {t('Reverse')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function OnchainCard({ onchain }: { onchain: Onchain }) {
    const { t, locale } = useTrans();

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <Link2 className="size-4" />
                    {t('On-chain transfers')}
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-3">
                {onchain.transfers.length > 0 && (
                    <ul className="grid gap-2 text-sm">
                        {onchain.transfers.map((tx) => (
                            <li
                                key={tx.id}
                                className="flex flex-wrap items-center gap-x-3 gap-y-1"
                            >
                                <Money
                                    value={
                                        tx.direction === 'out'
                                            ? `-${tx.amount}`
                                            : tx.amount
                                    }
                                    currency={tx.currency}
                                    tone="flow"
                                    className="font-medium"
                                />
                                <span className="text-muted-foreground">
                                    {tx.wallet} ·{' '}
                                    {formatDateTime(tx.occurredAt, locale)}
                                    {tx.fee &&
                                        tx.feeCurrency &&
                                        ` · ${t('fee')} ${formatAmount(tx.fee, tx.feeCurrency, locale)}`}
                                </span>
                                {tx.explorerUrl ? (
                                    <a
                                        href={tx.explorerUrl}
                                        target="_blank"
                                        rel="noreferrer noopener"
                                        className="inline-flex items-center gap-1 font-mono text-xs text-muted-foreground hover:underline"
                                    >
                                        {shortAddress(tx.hash)}
                                        <ExternalLink className="size-3" />
                                    </a>
                                ) : (
                                    <span className="font-mono text-xs text-muted-foreground">
                                        {shortAddress(tx.hash)}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
                {onchain.unmatched.length > 0 && (
                    <p className="rounded-md border border-warning/30 bg-warning-soft p-3 text-sm text-warning">
                        {t(
                            'Not matched to an on-chain transfer: :accounts. Link it from Inbox → Wallet transfers once the wallet has synced.',
                            { accounts: onchain.unmatched.join(', ') },
                        )}
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

function Attachments({
    entry,
    canAttach,
}: {
    entry: Entry;
    canAttach: boolean;
}) {
    const { t } = useTrans();
    const upload = useForm<{ files: File[] }>({ files: [] });
    const errors = upload.errors as Record<string, string>;

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <Paperclip className="size-4" />
                    {t('Attachments')}
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-3">
                {entry.attachments.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t('No files attached.')}
                    </p>
                )}
                <ul className="grid gap-1 text-sm">
                    {entry.attachments.map((a) => (
                        <li
                            key={a.id}
                            className="flex items-center justify-between gap-2"
                        >
                            <a
                                href={transactions.attachments.show.url({
                                    entry: entry.id,
                                    attachment: a.id,
                                })}
                                className="flex items-center gap-2 hover:underline"
                            >
                                <Download className="size-4" />
                                {a.name}
                                <span className="text-xs text-muted-foreground">
                                    {Math.ceil(a.size / 1024)} KB
                                </span>
                            </a>
                            {entry.status === 'draft' && canAttach && (
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    aria-label={t('Remove')}
                                    onClick={() =>
                                        action.delete(
                                            transactions.attachments.destroy.url(
                                                {
                                                    entry: entry.id,
                                                    attachment: a.id,
                                                },
                                            ),
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <Trash2 />
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
                {canAttach && (
                    <form
                        className="flex flex-wrap items-center gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            upload.post(
                                transactions.attachments.store.url(entry.id),
                                {
                                    forceFormData: true,
                                    preserveScroll: true,
                                    onSuccess: () => upload.reset(),
                                },
                            );
                        }}
                    >
                        <Input
                            type="file"
                            multiple
                            className="max-w-sm"
                            aria-label={t('Files')}
                            accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,.xlsx,.xls,.csv,.docx,.doc,.txt"
                            onChange={(e) =>
                                upload.setData(
                                    'files',
                                    Array.from(e.target.files ?? []),
                                )
                            }
                        />
                        <Button
                            type="submit"
                            variant="outline"
                            disabled={
                                upload.data.files.length === 0 ||
                                upload.processing
                            }
                        >
                            {t('Upload')}
                        </Button>
                        <InputError
                            message={
                                errors.files ??
                                Object.entries(errors).find(([k]) =>
                                    k.startsWith('files.'),
                                )?.[1]
                            }
                        />
                    </form>
                )}
            </CardContent>
        </Card>
    );
}

TransactionShow.layout = {
    breadcrumbs: [{ title: 'Transactions', href: transactions.index() }],
};
