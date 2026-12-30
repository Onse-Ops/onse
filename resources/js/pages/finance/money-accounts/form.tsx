import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Trash2 } from 'lucide-react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { action as act } from '@/lib/action';
import { RateField } from '@/components/finance/rate-field';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { todayLocal } from '@/lib/intl';
import moneyAccounts from '@/routes/finance/money-accounts';
import wallets from '@/routes/finance/wallets';
import { Combobox } from '@/components/ui/combobox';
import { AmountInput, CurrencyPicker } from '@/components/finance/pickers';

type Props = {
    account: {
        id: number;
        entityId: number;
        name: string;
        type: string;
        currency: string;
        institution: string | null;
        identifier: string | null;
        personId: number | null;
        notes: string | null;
        currencyEditable: boolean;
        /** Types it may still switch to (just its own once used). */
        types: string[];
        deletable: boolean;
        /** A wallet's account: its name comes from the wallet label. */
        wallet: { id: number; label: string; editable: boolean } | null;
    } | null;
    defaults: { entityId: number | null };
    entities: {
        id: number;
        code: string;
        name: string;
        functional_currency: string;
    }[];
    types: { value: string; label: string }[];
    currencies: { code: string; name: string; kind: string }[];
    persons: { id: number; name: string }[];
};

export default function MoneyAccountForm({
    account,
    defaults,
    entities,
    types,
    currencies,
    persons,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        entity_id: String(
            account?.entityId ?? defaults.entityId ?? entities[0]?.id ?? '',
        ),
        name: account?.name ?? '',
        type: account?.type ?? 'bank',
        currency_code:
            account?.currency ??
            entities.find((e) => String(e.id) === String(defaults.entityId))
                ?.functional_currency ??
            'EUR',
        institution: account?.institution ?? '',
        identifier: account?.identifier ?? '',
        person_id: account?.personId ? String(account.personId) : '',
        notes: account?.notes ?? '',
        opening_balance: '',
        opening_date: todayLocal(),
        opening_rate: '',
    });
    const entity = entities.find((e) => String(e.id) === form.data.entity_id);
    const locked = !!account;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            person_id:
                d.type === 'personal' && d.person_id
                    ? Number(d.person_id)
                    : null,
            opening_balance: d.opening_balance || null,
            opening_date: d.opening_balance ? d.opening_date : null,
            opening_rate: d.opening_rate || null,
        }));
        if (account) {
            form.put(moneyAccounts.update.url(account.id));
        } else {
            form.post(moneyAccounts.store.url());
        }
    };

    const errors = form.errors as Record<string, string | undefined>;
    const title = account ? account.name : t('Add account');

    return (
        <>
            <Head title={title} />
            <form
                onSubmit={submit}
                className="flex max-w-3xl flex-col gap-6 p-4"
            >
                <PageHeader title={title} />

                <Card>
                    <CardContent className="grid gap-4 pt-6 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="entity_id">{t('Entity')}</Label>
                            <Combobox
                                id="entity_id"
                                value={
                                    form.data.entity_id == null
                                        ? ''
                                        : String(form.data.entity_id)
                                }
                                disabled={locked}
                                onChange={(v) => form.setData('entity_id', v)}
                                options={entities.map((e) => ({
                                    value: String(e.id),
                                    label: e.name,
                                    hint: e.code,
                                }))}
                            />
                            <InputError message={errors.entity_id} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="name">{t('Name')}</Label>
                            <Input
                                id="name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                readOnly={!!account?.wallet}
                                required
                                placeholder={t('e.g. Revolut EUR')}
                            />
                            {account?.wallet && (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'Named after the wallet “:wallet”. Rename the wallet to change it.',
                                        { wallet: account.wallet.label },
                                    )}{' '}
                                    {account.wallet.editable && (
                                        <Link
                                            href={wallets.edit(
                                                account.wallet.id,
                                            )}
                                            className="underline underline-offset-4 hover:text-foreground"
                                        >
                                            {t('Edit wallet')}
                                        </Link>
                                    )}
                                </p>
                            )}
                            <InputError message={errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="type">{t('Type')}</Label>
                            <NativeSelect
                                id="type"
                                value={form.data.type}
                                disabled={
                                    locked && (account?.types.length ?? 0) < 2
                                }
                                onChange={(e) =>
                                    form.setData('type', e.target.value)
                                }
                            >
                                {types
                                    .filter(
                                        (ty) =>
                                            !account ||
                                            account.types.includes(ty.value),
                                    )
                                    .map((ty) => (
                                        <option key={ty.value} value={ty.value}>
                                            {ty.label}
                                        </option>
                                    ))}
                            </NativeSelect>
                            <InputError message={errors.type} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="currency_code">
                                {t('Currency')}
                            </Label>
                            <CurrencyPicker
                                id="currency_code"
                                currencies={currencies.map((c) => c.code)}
                                value={form.data.currency_code}
                                disabled={locked && !account?.currencyEditable}
                                onChange={(v) =>
                                    form.setData('currency_code', v)
                                }
                            />
                            <InputError message={errors.currency_code} />
                        </div>
                        {form.data.type === 'personal' && (
                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="person_id">
                                    {t('Whose money')}
                                </Label>
                                <Combobox
                                    id="person_id"
                                    value={
                                        form.data.person_id == null
                                            ? ''
                                            : String(form.data.person_id)
                                    }
                                    disabled={locked}
                                    onChange={(v) =>
                                        form.setData('person_id', v)
                                    }
                                    clearable
                                    clearLabel={t('Choose a person')}
                                    placeholder={t('Choose a person')}
                                    options={persons.map((p) => ({
                                        value: String(p.id),
                                        label: p.name,
                                    }))}
                                />
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'Expenses paid from this account are money the company owes this person.',
                                    )}
                                </p>
                                <InputError message={errors.person_id} />
                            </div>
                        )}
                        <div className="grid gap-2">
                            <Label htmlFor="institution">
                                {t('Bank or provider')}
                            </Label>
                            <Input
                                id="institution"
                                value={form.data.institution}
                                onChange={(e) =>
                                    form.setData('institution', e.target.value)
                                }
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="identifier">
                                {t('IBAN, card or address')}
                            </Label>
                            <Input
                                id="identifier"
                                className="font-mono"
                                value={form.data.identifier}
                                onChange={(e) =>
                                    form.setData('identifier', e.target.value)
                                }
                            />
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="notes">{t('Notes')}</Label>
                            <Textarea
                                id="notes"
                                rows={2}
                                value={form.data.notes}
                                onChange={(e) =>
                                    form.setData('notes', e.target.value)
                                }
                            />
                        </div>
                        {locked && (
                            <p className="text-xs text-muted-foreground sm:col-span-2">
                                {account?.deletable
                                    ? t(
                                          'Nothing is booked to this account yet, so its type and currency can still change, or it can be deleted.',
                                      )
                                    : t(
                                          'Entity, type and currency cannot change once an account is used. To use another currency, archive it and open a new account.',
                                      )}
                            </p>
                        )}
                    </CardContent>
                </Card>

                {!account && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Opening balance')}</CardTitle>
                            <CardDescription>
                                {t(
                                    'What the account held on the day you start recording. Leave empty for a new account.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4 sm:grid-cols-3">
                            <div className="grid gap-2">
                                <Label htmlFor="opening_balance">
                                    {t('Amount')}
                                </Label>
                                <AmountInput
                                    id="opening_balance"
                                    currency={form.data.currency_code}
                                    value={form.data.opening_balance}
                                    onChange={(v) =>
                                        form.setData('opening_balance', v)
                                    }
                                />
                                <InputError message={errors.opening_balance} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="opening_date">
                                    {t('As of')}
                                </Label>
                                <Input
                                    id="opening_date"
                                    type="date"
                                    value={form.data.opening_date}
                                    onChange={(e) =>
                                        form.setData(
                                            'opening_date',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={errors.opening_date ?? errors.date}
                                />
                            </div>
                            {form.data.opening_balance && (
                                <RateField
                                    id="opening_rate"
                                    from={form.data.currency_code}
                                    to={entity?.functional_currency ?? null}
                                    date={form.data.opening_date}
                                    value={form.data.opening_rate}
                                    onChange={(v) =>
                                        form.setData('opening_rate', v)
                                    }
                                    error={errors.opening_rate}
                                />
                            )}
                        </CardContent>
                    </Card>
                )}

                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {account ? t('Save') : t('Create account')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={moneyAccounts.index()}>{t('Cancel')}</Link>
                    </Button>
                    {account?.deletable && (
                        <div className="ml-auto">
                            <ConfirmButton
                                variant="ghost"
                                title={t('Delete this account?')}
                                description={t(
                                    'Nothing is booked to it, so it is removed for good, with its account in the chart.',
                                )}
                                confirmLabel={t('Delete')}
                                onConfirm={() =>
                                    act.delete(
                                        moneyAccounts.destroy.url(account.id),
                                    )
                                }
                            >
                                <Trash2 />
                                {t('Delete')}
                            </ConfirmButton>
                        </div>
                    )}
                </div>
            </form>
        </>
    );
}

MoneyAccountForm.layout = {
    breadcrumbs: [{ title: 'Money accounts', href: moneyAccounts.index() }],
};
