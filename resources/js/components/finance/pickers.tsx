import { useState, type FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import { currencyName } from '@/lib/intl';
import { cn } from '@/lib/utils';
import counterpartiesRoutes from '@/routes/finance/counterparties';

type Common = {
    id?: string;
    value: string;
    onChange: (value: string) => void;
    disabled?: boolean;
    'aria-label'?: string;
};

export function EntityPicker({
    entities,
    ...props
}: Common & { entities: { id: number; code: string; name: string }[] }) {
    const { t } = useTrans();

    return (
        <Combobox
            {...props}
            placeholder={t('Choose an entity')}
            options={entities.map((e) => ({
                value: String(e.id),
                label: e.name,
                hint: e.code,
            }))}
        />
    );
}

export function MoneyAccountPicker({
    accounts,
    ...props
}: Common & {
    accounts: { id: number; name: string; currency: string; type?: string }[];
    /** For an optional account: adds a choice that clears it. */
    clearable?: boolean;
}) {
    const { t } = useTrans();

    return (
        <Combobox
            {...props}
            placeholder={t('Choose an account')}
            options={accounts.map((a) => ({
                value: String(a.id),
                label: a.name,
                hint: a.currency,
            }))}
        />
    );
}

/**
 * Income/expense categories plus balance-sheet accounts (owner money, loans,
 * dividends…), grouped by kind when the server sends each account's `type`.
 */
export function CategoryPicker({
    categories,
    moneyIn = false,
    ...props
}: Common & {
    categories: { id: number; label: string; type?: string }[];
    /** For money received: spending categories in the list are refunds. */
    moneyIn?: boolean;
}) {
    const { t } = useTrans();
    const groups: Record<string, string> = {
        revenue: t('Income'),
        expense: moneyIn ? t('Refund of an earlier cost') : t('Expenses'),
        equity: t('Owners and equity'),
        liability: t('Loans and liabilities'),
        asset: t('Assets and receivables'),
    };

    return (
        <Combobox
            {...props}
            placeholder={t('Choose a category')}
            options={categories.map((c) => ({
                value: String(c.id),
                label: c.label,
                group: c.type ? groups[c.type] : undefined,
            }))}
        />
    );
}

/** Searchable currency list: type a code or a name ("euro", "USDT"). */
export function CurrencyPicker({
    currencies,
    ...props
}: Common & { currencies: string[]; className?: string }) {
    const { t, locale } = useTrans();

    return (
        <Combobox
            {...props}
            placeholder={t('Choose a currency')}
            searchPlaceholder={t('Search by code or name…')}
            options={currencies.map((code) => ({
                value: code,
                label: code,
                hint: currencyName(code, locale),
            }))}
        />
    );
}

export type CounterpartyOption = { id: number; name: string };

/**
 * Search counterparties, or add a new one on the spot (name, website, the
 * login used on their site) without leaving the form.
 */
export function CounterpartyPicker({
    counterparties,
    onCreated,
    ...props
}: Common & {
    counterparties: CounterpartyOption[];
    /** To keep a new one when the picker itself goes away. */
    onCreated?: (counterparty: CounterpartyOption) => void;
}) {
    const { t } = useTrans();
    const [added, setAdded] = useState<CounterpartyOption[]>([]);
    const [draft, setDraft] = useState<string | null>(null);
    const all = [
        ...counterparties,
        ...added.filter((a) => !counterparties.some((c) => c.id === a.id)),
    ];

    return (
        <>
            <Combobox
                {...props}
                clearable
                placeholder={t('None')}
                searchPlaceholder={t('Search or add a counterparty…')}
                options={all.map((c) => ({
                    value: String(c.id),
                    label: c.name,
                }))}
                onCreate={(name) => setDraft(name)}
                createLabel={(name) =>
                    t('Add “:name” as a new counterparty', { name })
                }
            />
            <QuickCounterpartyDialog
                name={draft}
                onClose={() => setDraft(null)}
                onCreated={(c) => {
                    setAdded((list) => [...list, c]);
                    onCreated?.(c);
                    props.onChange(String(c.id));
                    setDraft(null);
                }}
            />
        </>
    );
}

function csrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function QuickCounterpartyDialog({
    name,
    onClose,
    onCreated,
}: {
    name: string | null;
    onClose: () => void;
    onCreated: (c: CounterpartyOption) => void;
}) {
    const { t } = useTrans();
    const [data, setData] = useState({
        name: '',
        kind: 'vendor',
        website: '',
        login: '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [lastName, setLastName] = useState<string | null>(null);
    // Prefill from what was typed in the search each time the dialog opens.
    if (name !== null && name !== lastName) {
        setLastName(name);
        setData({ name, kind: 'vendor', website: '', login: '' });
        setErrors({});
    }

    const submit = async (e: FormEvent) => {
        e.preventDefault();
        e.stopPropagation(); // the dialog sits inside another form
        setBusy(true);
        try {
            const response = await fetch(counterpartiesRoutes.store.url(), {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify(data),
            });
            if (response.status === 422) {
                const body = (await response.json()) as {
                    errors?: Record<string, string[]>;
                };
                setErrors(
                    Object.fromEntries(
                        Object.entries(body.errors ?? {}).map(([k, v]) => [
                            k,
                            v[0],
                        ]),
                    ),
                );

                return;
            }
            if (!response.ok) {
                setErrors({
                    name: t(
                        'Unable to save. Check your connection and try again.',
                    ),
                });

                return;
            }
            onCreated((await response.json()) as CounterpartyOption);
            setLastName(null);
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog
            open={name !== null}
            onOpenChange={(o) => {
                if (!o) {
                    onClose();
                    setLastName(null);
                }
            }}
        >
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('New counterparty')}</DialogTitle>
                        <DialogDescription>
                            {t(
                                'More details can be added later under Settings → Counterparties.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="qcp-name">{t('Name')}</Label>
                            <Input
                                id="qcp-name"
                                value={data.name}
                                onChange={(e) =>
                                    setData({ ...data, name: e.target.value })
                                }
                                required
                                autoFocus
                            />
                            <InputError message={errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="qcp-kind">{t('Kind')}</Label>
                            <NativeSelect
                                id="qcp-kind"
                                value={data.kind}
                                onChange={(e) =>
                                    setData({ ...data, kind: e.target.value })
                                }
                            >
                                <option value="vendor">{t('Vendor')}</option>
                                <option value="customer">
                                    {t('Customer')}
                                </option>
                                <option value="both">
                                    {t('Vendor and customer')}
                                </option>
                                <option value="other">{t('Other')}</option>
                            </NativeSelect>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="qcp-website">{t('Website')}</Label>
                            <Input
                                id="qcp-website"
                                inputMode="url"
                                placeholder="figma.com"
                                value={data.website}
                                onChange={(e) =>
                                    setData({
                                        ...data,
                                        website: e.target.value,
                                    })
                                }
                            />
                            <InputError message={errors.website} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="qcp-login">{t('Login')}</Label>
                            <Input
                                id="qcp-login"
                                autoComplete="off"
                                placeholder={t(
                                    'Email or username used on their site',
                                )}
                                value={data.login}
                                onChange={(e) =>
                                    setData({ ...data, login: e.target.value })
                                }
                            />
                            <InputError message={errors.login} />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={busy}>
                            {t('Add counterparty')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Amount with the account's currency shown in the field. */
export function AmountInput({
    id,
    value,
    onChange,
    currency,
    disabled,
    className,
    negative = false,
    ...rest
}: {
    id?: string;
    /** May be below zero: a keyboard with a minus (phones' number pads have none). */
    negative?: boolean;
    value: string;
    onChange: (v: string) => void;
    currency?: string | null;
    disabled?: boolean;
    className?: string;
    required?: boolean;
    autoFocus?: boolean;
    placeholder?: string;
    'aria-label'?: string;
}) {
    return (
        <div className={cn('relative', className)}>
            <Input
                id={id}
                inputMode={negative ? 'text' : 'decimal'}
                autoComplete="off"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                disabled={disabled}
                className={cn('tabular-nums', currency && 'pe-16')}
                {...rest}
                placeholder={rest.placeholder ?? '0.00'}
            />
            {currency && (
                <span className="pointer-events-none absolute inset-y-0 end-3 flex items-center text-sm text-muted-foreground">
                    {currency}
                </span>
            )}
        </div>
    );
}
