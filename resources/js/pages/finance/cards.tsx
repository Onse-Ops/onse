import { Head, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    Archive,
    ArchiveRestore,
    Pencil,
    Plus,
    Trash2,
} from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { EntityPicker, MoneyAccountPicker } from '@/components/finance/pickers';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { formatDate } from '@/lib/intl';
import cardRoutes from '@/routes/finance/cards';

type CardRow = {
    id: number;
    entityId: number;
    entity: string;
    label: string;
    last4: string;
    expiresOn: string;
    expiresInDays: number;
    accountId: number | null;
    account: string | null;
    personId: number | null;
    person: string | null;
    archived: boolean;
    /** Active commitments charged to it. */
    commitments: string[];
    used: boolean;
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
    persons: { id: number; name: string }[];
};

/** Company cards behind commitments: the last four digits and expiry only. */
export default function Cards({
    cards,
    ...options
}: Options & { cards: CardRow[] }) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={t('Cards')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Cards')}
                    description={t(
                        'Company cards that subscriptions are charged to. Only the last four digits and the expiry are kept.',
                    )}
                    actions={
                        options.entities.length > 0 && (
                            <CardDialog
                                options={options}
                                trigger={
                                    <Button>
                                        <Plus />
                                        {t('Add card')}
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
                                <TableHead>{t('Card')}</TableHead>
                                <TableHead>{t('Entity')}</TableHead>
                                <TableHead>{t('Expires')}</TableHead>
                                <TableHead>{t('Charged to it')}</TableHead>
                                <TableHead className="w-32" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {cards.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No cards yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {cards.map((c) => (
                                <TableRow
                                    key={c.id}
                                    className={
                                        c.archived
                                            ? 'text-muted-foreground'
                                            : undefined
                                    }
                                >
                                    <TableCell>
                                        <div className="font-medium">
                                            {c.label}{' '}
                                            <span className="tabular-nums">
                                                ·· {c.last4}
                                            </span>
                                            {c.archived && (
                                                <Badge
                                                    variant="muted"
                                                    className="ms-2"
                                                >
                                                    {t('Archived')}
                                                </Badge>
                                            )}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {[c.person, c.account]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </div>
                                    </TableCell>
                                    <TableCell>{c.entity}</TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        {formatDate(c.expiresOn, locale)}
                                        {!c.archived &&
                                            c.expiresInDays <= 30 && (
                                                <div>
                                                    <Badge
                                                        variant={
                                                            c.expiresInDays < 0
                                                                ? 'negative'
                                                                : 'warning'
                                                        }
                                                    >
                                                        <AlertTriangle />
                                                        {c.expiresInDays < 0
                                                            ? t('Expired')
                                                            : t('Expires soon')}
                                                    </Badge>
                                                </div>
                                            )}
                                    </TableCell>
                                    <TableCell className="max-w-md">
                                        {c.commitments.join(', ') || '—'}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap">
                                        {c.canManage && (
                                            <>
                                                <CardDialog
                                                    options={options}
                                                    card={c}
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
                                                        action.put(
                                                            cardRoutes.archive.url(
                                                                c.id,
                                                            ),
                                                            {
                                                                archived:
                                                                    !c.archived,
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
                                                {!c.used && (
                                                    <ConfirmButton
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={t('Delete')}
                                                        title={t(
                                                            'Delete this card?',
                                                        )}
                                                        confirmLabel={t(
                                                            'Delete',
                                                        )}
                                                        onConfirm={() =>
                                                            action.delete(
                                                                cardRoutes.destroy.url(
                                                                    c.id,
                                                                ),
                                                            )
                                                        }
                                                    >
                                                        <Trash2 />
                                                    </ConfirmButton>
                                                )}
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

function CardDialog({
    options,
    card,
    trigger,
}: {
    options: Options;
    card?: CardRow;
    trigger: ReactNode;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const thisYear = new Date().getFullYear();
    const [year, month] = card?.expiresOn.split('-') ?? [];
    const years = Array.from({ length: 12 }, (_, i) => thisYear + i);
    const expiryYear = year ? Number(year) : null;
    const form = useForm({
        entity_id: String(card?.entityId ?? options.entities[0]?.id ?? ''),
        label: card?.label ?? '',
        last4: card?.last4 ?? '',
        exp_month: month ? String(Number(month)) : '1',
        exp_year: String(expiryYear ?? thisYear + 1),
        money_account_id: card?.accountId ? String(card.accountId) : '',
        person_id: card?.personId ? String(card.personId) : '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const accounts = options.moneyAccounts.filter(
        (m) => String(m.entityId) === form.data.entity_id,
    );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            money_account_id: d.money_account_id || null,
            person_id: d.person_id || null,
        }));
        const done = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                if (!card) {
                    form.reset();
                }
            },
        };
        if (card) {
            form.put(cardRoutes.update.url(card.id), done);
        } else {
            form.post(cardRoutes.store.url(), done);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {card ? t('Edit card') : t('Add card')}
                        </DialogTitle>
                        <DialogDescription>
                            {t('Never enter the full card number.')}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            id="card-entity"
                            label={t('Our company')}
                            error={errors.entity_id}
                        >
                            <EntityPicker
                                id="card-entity"
                                entities={options.entities}
                                value={form.data.entity_id}
                                disabled={!!card}
                                onChange={(v) =>
                                    form.setData((d) => ({
                                        ...d,
                                        entity_id: v,
                                        money_account_id: '',
                                    }))
                                }
                            />
                        </Field>
                        <Field
                            id="card-label"
                            label={t('Name')}
                            error={errors.label}
                        >
                            <Input
                                id="card-label"
                                value={form.data.label}
                                maxLength={80}
                                placeholder={t('e.g. Visa, marketing')}
                                onChange={(e) =>
                                    form.setData('label', e.target.value)
                                }
                                required
                            />
                        </Field>
                        <Field
                            id="card-last4"
                            label={t('Last four digits')}
                            error={errors.last4}
                        >
                            <Input
                                id="card-last4"
                                value={form.data.last4}
                                inputMode="numeric"
                                autoComplete="off"
                                maxLength={4}
                                pattern="[0-9]{4}"
                                onChange={(e) =>
                                    form.setData('last4', e.target.value)
                                }
                                required
                            />
                        </Field>
                        <Field
                            id="card-month"
                            label={t('Expires')}
                            error={errors.exp_month ?? errors.exp_year}
                        >
                            <div className="flex gap-2">
                                <NativeSelect
                                    id="card-month"
                                    aria-label={t('Month')}
                                    value={form.data.exp_month}
                                    onChange={(e) =>
                                        form.setData(
                                            'exp_month',
                                            e.target.value,
                                        )
                                    }
                                >
                                    {Array.from({ length: 12 }, (_, i) => (
                                        <option key={i} value={i + 1}>
                                            {String(i + 1).padStart(2, '0')}
                                        </option>
                                    ))}
                                </NativeSelect>
                                <NativeSelect
                                    aria-label={t('Year')}
                                    value={form.data.exp_year}
                                    onChange={(e) =>
                                        form.setData('exp_year', e.target.value)
                                    }
                                >
                                    {(expiryYear !== null &&
                                    !years.includes(expiryYear)
                                        ? [expiryYear, ...years]
                                        : years
                                    ).map((y) => (
                                        <option key={y} value={y}>
                                            {y}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                        </Field>
                        <Field
                            id="card-account"
                            label={t('Draws on (optional)')}
                            error={errors.money_account_id}
                        >
                            <MoneyAccountPicker
                                id="card-account"
                                accounts={accounts}
                                value={form.data.money_account_id}
                                clearable
                                onChange={(v) =>
                                    form.setData('money_account_id', v)
                                }
                            />
                        </Field>
                        <Field
                            id="card-person"
                            label={t('Held by (optional)')}
                            error={errors.person_id}
                        >
                            <Combobox
                                id="card-person"
                                value={form.data.person_id}
                                clearable
                                clearLabel={t('Nobody in particular')}
                                placeholder={t('Choose a person')}
                                onChange={(v) => form.setData('person_id', v)}
                                options={options.persons.map((p) => ({
                                    value: String(p.id),
                                    label: p.name,
                                }))}
                            />
                        </Field>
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

function Field({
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
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}

Cards.layout = {
    breadcrumbs: [{ title: 'Cards', href: cardRoutes.index() }],
};
