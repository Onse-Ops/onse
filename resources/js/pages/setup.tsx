import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { PasswordLinkCard } from '@/components/admin/password-link-card';
import { AmountInput, CurrencyPicker } from '@/components/finance/pickers';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import setup from '@/routes/setup';

type Option = { value: string; label: string };
type RoleOption = { id: number; label: string; description: string | null };

type Props = {
    steps: string[];
    step: string;
    next: string | null;
    books: { name: string; currency: string } | null;
    currencies: string[];
    types: Option[];
    accounts: { name: string; currency: string }[];
    crypto: boolean;
    roles: RoleOption[];
    people: { id: number; name: string; email: string; roles: string[] }[];
    mailWorks: boolean;
};

/** A new instance's first questions, one step at a time. */
export default function Setup(props: Props) {
    const { t } = useTrans();
    const { steps, step } = props;
    const at = steps.indexOf(step);

    return (
        <>
            <Head title={t('Set up')} />
            <div className="mx-auto flex w-full max-w-2xl flex-col gap-6 p-4 md:p-8">
                <div className="grid gap-2">
                    <p className="text-sm text-muted-foreground">
                        {t('Step :n of :total', {
                            n: at + 1,
                            total: steps.length,
                        })}
                    </p>
                    <div className="flex gap-1.5" aria-hidden>
                        {steps.map((s, i) => (
                            <span
                                key={s}
                                className={cn(
                                    'h-1 flex-1 rounded-full',
                                    i <= at ? 'bg-primary' : 'bg-muted',
                                )}
                            />
                        ))}
                    </div>
                </div>
                {step === 'books' && <BooksStep {...props} />}
                {step === 'accounts' && <AccountsStep {...props} />}
                {step === 'crypto' && <CryptoStep {...props} />}
                {step === 'people' && <PeopleStep {...props} />}
            </div>
        </>
    );
}

function Intro({ title, children }: { title: string; children: ReactNode }) {
    return (
        <div>
            <h1 className="text-2xl font-semibold tracking-[-0.02em]">
                {title}
            </h1>
            <p className="mt-1 text-sm text-muted-foreground">{children}</p>
        </div>
    );
}

/** Go on without answering; after the last step setup is over. */
function Skip({ next }: { next: string | null }) {
    const { t } = useTrans();

    return next === null ? (
        <Button
            type="button"
            variant="ghost"
            onClick={() => router.post(setup.finish().url)}
        >
            {t('Skip')}
        </Button>
    ) : (
        <Button type="button" variant="ghost" asChild>
            <Link href={setup.show(next).url}>{t('Skip')}</Link>
        </Button>
    );
}

function BooksStep({ currencies }: Props) {
    const { t, locale } = useTrans();
    const { locales } = usePage().props;
    const form = useForm({ name: t('Our home'), currency: 'EUR', locale });

    return (
        <form
            onSubmit={(e: FormEvent) => {
                e.preventDefault();
                form.post(setup.books().url);
            }}
            className="grid gap-6"
        >
            <Intro title={t('Let’s set up your household')}>
                {t(
                    'Four short questions. Everything except the main currency can be changed later.',
                )}
            </Intro>
            <div className="grid gap-4 surface p-5">
                <div className="grid gap-2">
                    <Label htmlFor="name">{t('Name')}</Label>
                    <Input
                        id="name"
                        autoFocus
                        required
                        maxLength={255}
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                    />
                    <InputError message={form.errors.name} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="currency">{t('Main currency')}</Label>
                    <CurrencyPicker
                        id="currency"
                        currencies={currencies}
                        value={form.data.currency}
                        onChange={(v) => form.setData('currency', v)}
                    />
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'The one you think in. Accounts can be in any currency.',
                        )}
                    </p>
                    <InputError message={form.errors.currency} />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="locale">
                        {t('Language of the categories')}
                    </Label>
                    <NativeSelect
                        id="locale"
                        value={form.data.locale}
                        onChange={(e) => form.setData('locale', e.target.value)}
                    >
                        {Object.entries(locales).map(([code, label]) => (
                            <option key={code} value={code}>
                                {label}
                            </option>
                        ))}
                    </NativeSelect>
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'Groceries, rent and the rest are written once, the same for everyone. Each person still chooses the language of the app.',
                        )}
                    </p>
                    <InputError message={form.errors.locale} />
                </div>
            </div>
            <div className="flex justify-end">
                <Button type="submit" disabled={form.processing}>
                    {t('Continue')}
                </Button>
            </div>
        </form>
    );
}

type AccountRow = {
    name: string;
    type: string;
    currency_code: string;
    balance: string;
    rate: string;
};

function AccountsStep({ books, currencies, types, accounts, next }: Props) {
    const { t } = useTrans();
    const main = books?.currency ?? 'EUR';
    const empty = (): AccountRow => ({
        name: '',
        type: types[0]?.value ?? 'bank',
        currency_code: main,
        balance: '',
        rate: '',
    });
    const form = useForm({ accounts: [empty()] });
    const errors = form.errors as Record<string, string | undefined>;
    const rows = form.data.accounts;
    const change = (i: number, part: Partial<AccountRow>) =>
        form.setData(
            'accounts',
            rows.map((r, n) => (n === i ? { ...r, ...part } : r)),
        );

    return (
        <form
            onSubmit={(e: FormEvent) => {
                e.preventDefault();
                form.post(setup.accounts().url, { preserveScroll: true });
            }}
            className="grid gap-6"
        >
            <Intro title={t('Where is your money?')}>
                {t(
                    'Bank accounts, cards and cash, with what is there today. For a credit card, enter what you owe with a minus.',
                )}
            </Intro>
            {accounts.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    {t('Already added: :names', {
                        names: accounts
                            .map((a) => `${a.name} (${a.currency})`)
                            .join(', '),
                    })}
                </p>
            )}
            <div className="grid gap-3">
                {rows.map((row, i) => {
                    const error = (key: string) =>
                        errors[`accounts.${i}.${key}`];
                    const askRate =
                        row.currency_code !== main &&
                        (!!error('rate') || row.rate !== '');

                    return (
                        <fieldset
                            key={i}
                            className="grid gap-4 surface p-4 sm:grid-cols-2"
                        >
                            <legend className="sr-only">
                                {t('Account :n', { n: i + 1 })}
                            </legend>
                            <div className="grid content-start gap-2">
                                <Label htmlFor={`name-${i}`}>{t('Name')}</Label>
                                <Input
                                    id={`name-${i}`}
                                    required
                                    maxLength={120}
                                    placeholder={t('e.g. Family card')}
                                    value={row.name}
                                    onChange={(e) =>
                                        change(i, { name: e.target.value })
                                    }
                                />
                                <InputError message={error('name')} />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label htmlFor={`type-${i}`}>{t('Type')}</Label>
                                <NativeSelect
                                    id={`type-${i}`}
                                    value={row.type}
                                    onChange={(e) =>
                                        change(i, { type: e.target.value })
                                    }
                                >
                                    {types.map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                                <InputError message={error('type')} />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label htmlFor={`currency-${i}`}>
                                    {t('Currency')}
                                </Label>
                                <CurrencyPicker
                                    id={`currency-${i}`}
                                    currencies={currencies}
                                    value={row.currency_code}
                                    onChange={(v) =>
                                        change(i, {
                                            currency_code: v,
                                            rate: '',
                                        })
                                    }
                                />
                                <InputError message={error('currency_code')} />
                            </div>
                            <div className="grid content-start gap-2">
                                <Label htmlFor={`balance-${i}`}>
                                    {t('Balance today')}
                                </Label>
                                <AmountInput
                                    id={`balance-${i}`}
                                    negative
                                    currency={row.currency_code}
                                    value={row.balance}
                                    onChange={(v) => change(i, { balance: v })}
                                />
                                <InputError message={error('balance')} />
                            </div>
                            {askRate && (
                                <div className="grid gap-2 sm:col-span-2">
                                    <Label htmlFor={`rate-${i}`}>
                                        {t('How much is 1 :from in :to?', {
                                            from: row.currency_code,
                                            to: main,
                                        })}
                                    </Label>
                                    <AmountInput
                                        id={`rate-${i}`}
                                        currency={main}
                                        value={row.rate}
                                        onChange={(v) => change(i, { rate: v })}
                                    />
                                    <InputError message={error('rate')} />
                                </div>
                            )}
                            {rows.length > 1 && (
                                <div className="sm:col-span-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => {
                                            form.clearErrors();
                                            form.setData(
                                                'accounts',
                                                rows.filter((_, n) => n !== i),
                                            );
                                        }}
                                    >
                                        <Trash2 />
                                        {t('Remove')}
                                    </Button>
                                </div>
                            )}
                        </fieldset>
                    );
                })}
                <Button
                    type="button"
                    variant="outline"
                    className="justify-self-start"
                    disabled={rows.length >= 30}
                    onClick={() => form.setData('accounts', [...rows, empty()])}
                >
                    <Plus />
                    {t('Add another')}
                </Button>
                <InputError message={errors.accounts} />
            </div>
            <div className="flex justify-end gap-2">
                <Skip next={next} />
                <Button type="submit" disabled={form.processing}>
                    {t('Continue')}
                </Button>
            </div>
        </form>
    );
}

function CryptoStep({ crypto, next }: Props) {
    const { t } = useTrans();
    const form = useForm({ crypto });
    const choose = (value: boolean) => {
        form.transform(() => ({ crypto: value }));
        form.post(setup.crypto().url);
    };

    return (
        <div className="grid gap-6">
            <Intro title={t('Do you hold crypto?')}>
                {t(
                    'Wallets are followed by their public address. Nobody can move the money from here.',
                )}
            </Intro>
            <div className="grid gap-3 sm:grid-cols-2">
                <Button
                    type="button"
                    size="lg"
                    variant={crypto ? 'default' : 'outline'}
                    disabled={form.processing}
                    onClick={() => choose(true)}
                >
                    {t('Yes, follow wallets')}
                </Button>
                <Button
                    type="button"
                    size="lg"
                    variant="outline"
                    disabled={form.processing}
                    onClick={() => choose(false)}
                >
                    {t('No')}
                </Button>
            </div>
            <InputError
                message={(form.errors as Record<string, string>).module}
            />
            <div className="flex justify-end">
                <Skip next={next} />
            </div>
        </div>
    );
}

function PeopleStep({ roles, people, mailWorks }: Props) {
    const { t } = useTrans();
    const form = useForm({ name: '', email: '', role_id: roles[0]?.id ?? 0 });

    return (
        <div className="grid gap-6">
            <Intro title={t('Who else uses it?')}>
                {mailWorks
                    ? t('They get an email with a link to set their password.')
                    : t(
                          'Email is not set up here, so you get a link to send them yourself.',
                      )}
            </Intro>
            <PasswordLinkCard />
            {people.length > 0 && (
                <ul className="divide-y surface px-4">
                    {people.map((p) => (
                        <li
                            key={p.id}
                            className="flex flex-wrap justify-between gap-2 py-3 text-sm"
                        >
                            <span>
                                {p.name}{' '}
                                <span className="text-muted-foreground">
                                    {p.email}
                                </span>
                            </span>
                            <span className="text-muted-foreground">
                                {p.roles.join(', ')}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            <form
                onSubmit={(e: FormEvent) => {
                    e.preventDefault();
                    form.post(setup.people().url, {
                        preserveScroll: true,
                        onSuccess: () => form.reset(),
                    });
                }}
                className="grid gap-4 surface p-5 sm:grid-cols-2"
            >
                <div className="grid content-start gap-2">
                    <Label htmlFor="name">{t('Name')}</Label>
                    <Input
                        id="name"
                        required
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                    />
                    <InputError message={form.errors.name} />
                </div>
                <div className="grid content-start gap-2">
                    <Label htmlFor="email">{t('Email address')}</Label>
                    <Input
                        id="email"
                        type="email"
                        required
                        value={form.data.email}
                        onChange={(e) => form.setData('email', e.target.value)}
                    />
                    <InputError message={form.errors.email} />
                </div>
                <fieldset className="grid gap-2 sm:col-span-2">
                    <legend className="mb-2 text-sm font-medium">
                        {t('What they can do')}
                    </legend>
                    {roles.map((r) => (
                        <label
                            key={r.id}
                            className="flex cursor-pointer gap-3 rounded-lg border p-3 text-sm has-checked:border-primary"
                        >
                            <input
                                type="radio"
                                name="role_id"
                                className="mt-0.5 accent-primary"
                                checked={form.data.role_id === r.id}
                                onChange={() => form.setData('role_id', r.id)}
                            />
                            <span>
                                <span className="font-medium">{r.label}</span>
                                <span className="block text-muted-foreground">
                                    {r.description}
                                </span>
                            </span>
                        </label>
                    ))}
                    <InputError message={form.errors.role_id} />
                </fieldset>
                <div className="sm:col-span-2">
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={form.processing}
                    >
                        <Plus />
                        {t('Add')}
                    </Button>
                </div>
            </form>
            <p className="text-xs text-muted-foreground">
                {t(
                    'You see everything here, private books included, and so does anyone who runs the server.',
                )}
            </p>
            <div className="flex justify-end">
                <Button
                    type="button"
                    onClick={() => router.post(setup.finish().url)}
                >
                    {t('Finish')}
                </Button>
            </div>
        </div>
    );
}

Setup.layout = {
    breadcrumbs: [{ title: 'Set up', href: dashboard() }],
};
