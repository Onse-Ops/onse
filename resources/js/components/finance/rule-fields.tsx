import InputError from '@/components/input-error';
import {
    AmountInput,
    CounterpartyPicker,
    CurrencyPicker,
    MoneyAccountPicker,
    type CounterpartyOption,
} from '@/components/finance/pickers';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import { fieldCurrency, type RuleField } from '@/lib/posting-rules';

/** What a posting rule asks for, as a form (recording, and trying a rule). */
export function RuleFields({
    fields,
    values,
    onChange,
    errors = {},
    moneyAccounts,
    counterparties,
    currencies,
    books,
    canAddCounterparty = true,
    idPrefix = 'v',
}: {
    fields: RuleField[];
    values: Record<string, string>;
    onChange: (key: string, value: string) => void;
    /** Keyed "values.KEY", as the server names them. */
    errors?: Record<string, string | undefined>;
    moneyAccounts: { id: number; name: string; currency: string }[];
    counterparties: CounterpartyOption[];
    currencies: string[];
    /** The currency the company's books are in. */
    books: string;
    /** Adding a counterparty needs finance access. */
    canAddCounterparty?: boolean;
    idPrefix?: string;
}) {
    const { t } = useTrans();

    return (
        <div className="grid items-start gap-4 sm:grid-cols-2">
            {fields.map((f, i) => {
                const id = `${idPrefix}-${i}`;
                const common = {
                    id,
                    value: values[f.key] ?? '',
                    onChange: (v: string) => onChange(f.key, v),
                };

                return (
                    <div key={i} className="grid gap-2">
                        <Label htmlFor={id}>
                            {f.label || f.key}
                            {!f.required && (
                                <span className="font-normal text-muted-foreground">
                                    {' '}
                                    {t('(optional)')}
                                </span>
                            )}
                        </Label>
                        {f.kind === 'amount' && (
                            <AmountInput
                                {...common}
                                currency={fieldCurrency(
                                    f,
                                    fields,
                                    values,
                                    moneyAccounts,
                                    books,
                                )}
                            />
                        )}
                        {f.kind === 'number' && (
                            <AmountInput {...common} placeholder="0" />
                        )}
                        {f.kind === 'currency' && (
                            <CurrencyPicker
                                {...common}
                                currencies={currencies}
                            />
                        )}
                        {f.kind === 'account' && (
                            <MoneyAccountPicker
                                {...common}
                                accounts={moneyAccounts}
                                clearable={!f.required}
                            />
                        )}
                        {f.kind === 'counterparty' &&
                            (canAddCounterparty ? (
                                <CounterpartyPicker
                                    {...common}
                                    counterparties={counterparties}
                                />
                            ) : (
                                <Combobox
                                    {...common}
                                    clearable
                                    placeholder={t('None')}
                                    options={counterparties.map((c) => ({
                                        value: String(c.id),
                                        label: c.name,
                                    }))}
                                />
                            ))}
                        {f.kind === 'text' && (
                            <Input
                                id={id}
                                value={common.value}
                                maxLength={255}
                                onChange={(e) =>
                                    common.onChange(e.target.value)
                                }
                            />
                        )}
                        {f.help && (
                            <p className="text-xs text-muted-foreground">
                                {f.help}
                            </p>
                        )}
                        <InputError message={errors[`values.${f.key}`]} />
                    </div>
                );
            })}
        </div>
    );
}
