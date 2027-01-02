import { Camera, ChevronDown, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import {
    AmountInput,
    CategoryPicker,
    type CounterpartyOption,
    CounterpartyPicker,
    EntityPicker,
    MoneyAccountPicker,
} from '@/components/finance/pickers';
import { RateField } from '@/components/finance/rate-field';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { formatDate } from '@/lib/intl';
import { moneyInCategories } from '@/lib/money-in-categories';
import { shrinkPhoto } from '@/lib/shrink-photo';
import { cn } from '@/lib/utils';
import type {
    CategoryOption,
    EntityOption,
    FormApi,
    Habits,
    MoneyAccountOption,
    TxForm,
} from '@/pages/finance/transactions/form';

const CHIPS = 6;

/** "6100 · Groceries" → "Groceries" */
export const categoryName = (label: string): string =>
    label.replace(/^\S+ · /, '');

/**
 * Expense or income on a phone: the amount, what for, and a photo. The books,
 * account and date are filled in and folded into one line.
 */
export function PhoneCashflow({
    type,
    entry,
    form,
    errors,
    suggestion,
    accountFor,
    usual,
    canAttach = false,
    entities,
    moneyAccounts,
    expenseCategories,
    incomeCategories,
    counterparties,
    onCounterpartyAdded,
    onPreparing,
}: {
    type: string;
    entry: unknown;
    form: FormApi;
    errors: Record<string, string | undefined>;
    /** The description used when none is typed. */
    suggestion: string;
    accountFor: (entityId: string) => string;
    usual?: Habits | null;
    canAttach?: boolean;
    entities: EntityOption[];
    moneyAccounts: MoneyAccountOption[];
    expenseCategories: CategoryOption[];
    incomeCategories: CategoryOption[];
    counterparties: CounterpartyOption[];
    onCounterpartyAdded: (counterparty: CounterpartyOption) => void;
    /** While a photo is made smaller, the form can't be sent. */
    onPreparing: (busy: boolean) => void;
}) {
    const { t, locale } = useTrans();
    const [opened, setOpened] = useState(false);
    const data = form.data;
    const here = (o: { entityId: number }) =>
        String(o.entityId) === data.entity_id;
    const entity = entities.find((e) => String(e.id) === data.entity_id);
    const accounts = moneyAccounts.filter(here);
    const account = accounts.find(
        (a) => String(a.id) === data.money_account_id,
    );
    const categories = (
        type === 'expense'
            ? expenseCategories
            : moneyInCategories(incomeCategories, expenseCategories)
    ).filter(here);
    const chips = (usual?.categories[data.entity_id] ?? [])
        .flatMap((id) => categories.find((c) => c.id === id) ?? [])
        .slice(0, CHIPS);
    // Never hide what is missing or wrong.
    const open =
        opened ||
        !account ||
        [
            'entity_id',
            'money_account_id',
            'date',
            'counterparty_id',
            'rate',
        ].some((k) => errors[k]);

    return (
        <div className="grid gap-5">
            <div className="grid gap-2">
                <Label htmlFor="amount">{t('Amount')}</Label>
                <AmountInput
                    id="amount"
                    className="[&_input]:h-14 [&_input]:text-2xl"
                    currency={account?.currency}
                    value={data.amount}
                    onChange={(v) => form.setData('amount', v)}
                    autoFocus={!entry}
                    required
                />
                <InputError message={errors.amount} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="category_id">{t('Category')}</Label>
                {chips.length > 0 && (
                    <div className="flex flex-wrap gap-2">
                        {chips.map((c) => {
                            const chosen = String(c.id) === data.category_id;

                            return (
                                <Button
                                    key={c.id}
                                    type="button"
                                    variant={chosen ? 'default' : 'outline'}
                                    aria-pressed={chosen}
                                    onClick={() =>
                                        form.setData(
                                            'category_id',
                                            String(c.id),
                                        )
                                    }
                                >
                                    {categoryName(c.label)}
                                </Button>
                            );
                        })}
                    </div>
                )}
                <CategoryPicker
                    id="category_id"
                    categories={categories}
                    moneyIn={type !== 'expense'}
                    value={data.category_id}
                    onChange={(v) => form.setData('category_id', v)}
                />
                <InputError message={errors.category_id} />
            </div>

            <div className="grid gap-2">
                <Label htmlFor="description">{t('Description')}</Label>
                <Input
                    id="description"
                    value={data.description}
                    onChange={(e) =>
                        form.setData('description', e.target.value)
                    }
                    maxLength={500}
                    placeholder={suggestion || t('What was it for?')}
                />
                <InputError message={errors.description} />
            </div>

            {!entry && canAttach && (
                <Receipts
                    onBusy={onPreparing}
                    files={data.files}
                    onChange={(update) =>
                        form.setData((d: TxForm) => ({
                            ...d,
                            files: update(d.files),
                        }))
                    }
                    error={
                        errors.files ??
                        Object.entries(errors).find(([k]) =>
                            k.startsWith('files.'),
                        )?.[1]
                    }
                />
            )}

            <div className="rounded-lg border">
                <button
                    type="button"
                    aria-expanded={open}
                    onClick={() => setOpened(!open)}
                    className="flex min-h-12 w-full items-center gap-2 px-3 py-2 text-start text-sm"
                >
                    <span className="min-w-0 flex-1">
                        <span className="block">
                            {account?.name ?? t('Choose an account')}
                        </span>
                        <span className="block text-xs text-muted-foreground">
                            {[entity?.name, formatDate(data.date, locale)]
                                .filter(Boolean)
                                .join(' · ')}
                        </span>
                    </span>
                    <ChevronDown
                        className={cn(
                            'size-4 shrink-0 text-muted-foreground transition-transform',
                            open && 'rotate-180',
                        )}
                    />
                </button>
                {open && (
                    <div className="grid gap-4 border-t p-3">
                        {entities.length > 1 && (
                            <div className="grid gap-2">
                                <Label htmlFor="entity_id">{t('Entity')}</Label>
                                <EntityPicker
                                    id="entity_id"
                                    entities={entities}
                                    value={data.entity_id}
                                    disabled={!!entry}
                                    onChange={(v) =>
                                        form.setData((d: TxForm) => ({
                                            ...d,
                                            entity_id: v,
                                            money_account_id: accountFor(v),
                                            category_id: '',
                                            rate: '',
                                        }))
                                    }
                                />
                            </div>
                        )}
                        <InputError message={errors.entity_id} />
                        <div className="grid gap-2">
                            <Label htmlFor="money_account_id">
                                {type === 'expense'
                                    ? t('Paid from')
                                    : t('Received into')}
                            </Label>
                            <MoneyAccountPicker
                                id="money_account_id"
                                accounts={accounts}
                                value={data.money_account_id}
                                onChange={(v) =>
                                    form.setData((d: TxForm) => ({
                                        ...d,
                                        money_account_id: v,
                                        rate: '',
                                    }))
                                }
                            />
                            <InputError message={errors.money_account_id} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="date">{t('Date')}</Label>
                            <Input
                                id="date"
                                type="date"
                                value={data.date}
                                onChange={(e) =>
                                    form.setData('date', e.target.value)
                                }
                                required
                            />
                            <InputError message={errors.date} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="counterparty_id">
                                {t('Counterparty')}
                            </Label>
                            <CounterpartyPicker
                                id="counterparty_id"
                                counterparties={counterparties}
                                onCreated={onCounterpartyAdded}
                                value={data.counterparty_id}
                                onChange={(v) =>
                                    form.setData('counterparty_id', v)
                                }
                            />
                            <InputError message={errors.counterparty_id} />
                        </div>
                        <RateField
                            id="rate"
                            from={account?.currency ?? null}
                            to={entity?.currency ?? null}
                            date={data.date}
                            value={data.rate}
                            onChange={(v) => form.setData('rate', v)}
                            error={errors.rate}
                        />
                    </div>
                )}
            </div>
        </div>
    );
}

function Receipts({
    files,
    onChange,
    onBusy,
    error,
}: {
    files: File[];
    onChange: (update: (files: File[]) => File[]) => void;
    onBusy: (busy: boolean) => void;
    error?: string;
}) {
    const { t } = useTrans();
    const input = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState(false);

    const add = async (list: FileList | null) => {
        const picked = Array.from(list ?? []);
        setBusy(true);
        onBusy(true);
        const small = await Promise.all(picked.map(shrinkPhoto));
        onChange((files) => [...files, ...small]);
        setBusy(false);
        onBusy(false);
    };

    return (
        <div className="grid gap-2">
            {/* No `capture`: the phone then offers the camera and the library. */}
            <input
                ref={input}
                type="file"
                accept="image/jpeg,image/png,image/webp,.pdf"
                multiple
                hidden
                onChange={(e) => {
                    void add(e.target.files);
                }}
                onClick={(e) => {
                    // The same photo can be picked again after removing it.
                    e.currentTarget.value = '';
                }}
            />
            {files.map((file, i) => (
                <div key={i} className="flex items-center gap-3 text-sm">
                    <Thumbnail file={file} />
                    <span className="min-w-0 flex-1 truncate">{file.name}</span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label={t('Remove')}
                        onClick={() =>
                            onChange((files) => files.filter((f) => f !== file))
                        }
                    >
                        <X />
                    </Button>
                </div>
            ))}
            <Button
                type="button"
                variant="outline"
                disabled={busy}
                onClick={() => input.current?.click()}
            >
                {busy ? <Spinner /> : <Camera />}
                {t('Add a receipt')}
            </Button>
            <InputError message={error} />
        </div>
    );
}

function Thumbnail({ file }: { file: File }) {
    const [url, setUrl] = useState<string | null>(null);
    useEffect(() => {
        if (!file.type.startsWith('image/')) {
            return;
        }
        const made = URL.createObjectURL(file);
        setUrl(made);

        return () => URL.revokeObjectURL(made);
    }, [file]);

    return url ? (
        <img src={url} alt="" className="size-11 rounded-md object-cover" />
    ) : null;
}
