import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Plus, Trash2, X } from 'lucide-react';
import {
    useMemo,
    useRef,
    useState,
    type FormEvent,
    type ReactNode,
} from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { EntryPreview } from '@/components/finance/entry-preview';
import { AmountInput, EntityPicker } from '@/components/finance/pickers';
import { RuleFields } from '@/components/finance/rule-fields';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Combobox, type ComboboxOption } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDateTime } from '@/lib/format';
import {
    isFilledIn,
    freeKey,
    keyFromLabel,
    renameField,
    type RuleDefinition,
    type RuleField,
    type RuleLine,
} from '@/lib/posting-rules';
import rulesRoutes from '@/routes/finance/rules';

type OfEntity = { id: number; entityId: number };
type Props = {
    rule: {
        id: number;
        entity_id: number;
        name: string;
        description: string | null;
        is_active: boolean;
        approval_limit: string | null;
        version: number;
        definition: RuleDefinition;
        user_ids: number[];
        hasEntries: boolean;
        versions: { version: number; by: string | null; at: string | null }[];
    } | null;
    /** An entry recorded by hand, as a rule to finish. */
    start: {
        name: string;
        description: string;
        definition: RuleDefinition;
        values: Record<string, string>;
        date: string;
    } | null;
    defaultEntityId: number | null;
    readyMade: {
        key: string;
        name: string;
        description: string;
        definition: RuleDefinition;
    }[];
    entities: { id: number; code: string; name: string; currency: string }[];
    accounts: (OfEntity & {
        code: string;
        label: string;
        type: string;
        currency: string | null;
    })[];
    groups: (OfEntity & { label: string; currencies: string[] })[];
    moneyAccounts: (OfEntity & { name: string; currency: string })[];
    counterparties: { id: number; name: string }[];
    currencies: string[];
    users: { id: number; name: string }[];
};

type Approval = 'never' | 'always' | 'above';

const newLine = (side: RuleLine['side']): RuleLine => ({
    side,
    account: '',
    amount: '',
    currency: '',
    rate: '',
    counterparty: '',
    description: '',
});

const newField = (): RuleField => ({
    key: '',
    label: '',
    kind: 'amount',
    required: true,
    currency: '',
    help: '',
});

const blank: RuleDefinition = {
    description: '',
    fields: [newField()],
    lines: [newLine('debit'), newLine('credit')],
};

const isZeroText = (v: string) => /^0*(?:[.,]0*)?$/.test(v);

export default function PostingRuleForm(props: Props) {
    const { t, locale } = useTrans();
    const { rule, start, entities } = props;
    const form = useForm({
        entity_id: String(
            rule?.entity_id ??
                (entities.some((e) => e.id === props.defaultEntityId)
                    ? props.defaultEntityId
                    : (entities[0]?.id ?? '')),
        ),
        name: rule?.name ?? start?.name ?? '',
        description: rule?.description ?? start?.description ?? '',
        is_active: rule?.is_active ?? true,
        approval: (rule?.approval_limit == null
            ? 'never'
            : isZeroText(rule.approval_limit)
              ? 'always'
              : 'above') as Approval,
        approval_limit:
            rule?.approval_limit && !isZeroText(rule.approval_limit)
                ? rule.approval_limit
                : '',
        user_ids: rule?.user_ids ?? ([] as number[]),
        definition: rule?.definition ?? start?.definition ?? blank,
    });
    const d = form.data;
    const def = d.definition;
    const errors = form.errors as Record<string, string | undefined>;
    const [sample, setSample] = useState<Record<string, string>>(
        start?.values ?? {},
    );
    const [sampleDate, setSampleDate] = useState(
        start?.date ?? new Date().toLocaleDateString('en-CA'),
    );
    // Fields named by hand keep their name when the label changes.
    const named = useRef(
        new Set((rule ?? start)?.definition.fields.map((f) => f.key) ?? []),
    );

    const entity = entities.find((e) => String(e.id) === d.entity_id);
    const books = entity?.currency ?? '';
    const ofEntity = <T extends OfEntity>(list: T[]) =>
        list.filter((x) => String(x.entityId) === d.entity_id);
    const moneyAccounts = ofEntity(props.moneyAccounts);

    const setDef = (change: (d: RuleDefinition) => RuleDefinition) =>
        form.setData((x) => ({ ...x, definition: change(x.definition) }));
    const setLine = (i: number, next: Partial<RuleLine>) =>
        setDef((x) => ({
            ...x,
            lines: x.lines.map((l, n) => (n === i ? { ...l, ...next } : l)),
        }));
    const setField = (i: number, next: Partial<RuleField>) =>
        setDef((x) => ({
            ...x,
            fields: x.fields.map((f, n) => (n === i ? { ...f, ...next } : f)),
        }));
    const move = <T,>(list: T[], i: number, by: -1 | 1): T[] => {
        const next = [...list];
        [next[i], next[i + by]] = [next[i + by], next[i]];

        return next;
    };

    const othersKeys = (i: number) =>
        def.fields.filter((_, n) => n !== i).map((f) => f.key);
    /** Names stay unique, so every mention keeps meaning its own field. */
    const rename = (i: number, key: string) => {
        const old = def.fields[i].key;
        if (key === old) {
            return;
        }
        setDef((x) => renameField(x, old, key));
        setSample(({ [old]: value, ...rest }) =>
            value === undefined ? rest : { ...rest, [key]: value },
        );
    };
    // A name being typed; formulas follow once it is finished, as a half-typed
    // one may be empty or another field's.
    const [typedKey, setTypedKey] = useState<{ i: number; key: string }>();
    const finishKey = () => {
        if (!typedKey) {
            return;
        }
        const { i, key } = typedKey;
        setTypedKey(undefined);
        if (key !== '' && key !== def.fields[i].key) {
            const free = freeKey(key, othersKeys(i));
            named.current.delete(def.fields[i].key);
            named.current.add(free);
            rename(i, free);
        }
    };
    const relabel = (i: number, label: string) => {
        const f = def.fields[i];
        setField(i, { label });
        if (!named.current.has(f.key)) {
            rename(i, keyFromLabel(label, othersKeys(i)));
        }
    };

    const use = (ready: Props['readyMade'][number]) => {
        named.current = new Set(ready.definition.fields.map((f) => f.key));
        setSample({});
        form.setData((x) => ({
            ...x,
            name: ready.name,
            description: ready.description,
            definition: {
                ...ready.definition,
                lines: ready.definition.lines.map((l) => ({
                    ...l,
                    account: l.account.startsWith('code:')
                        ? String(
                              ofEntity(props.accounts).find(
                                  (a) => a.code === l.account.slice(5),
                              )?.id ?? '',
                          )
                        : l.account,
                })),
            },
        }));
    };

    /** Accounts belong to a company: another one means choosing them again. */
    const pickEntity = (v: string) => {
        setSample({});
        form.setData((x) => ({
            ...x,
            entity_id: v,
            definition: {
                ...x.definition,
                lines: x.definition.lines.map((l) => ({
                    ...l,
                    account: l.account.startsWith('@') ? l.account : '',
                })),
            },
        }));
    };

    const labelOf = (f: RuleField) => f.label || f.key;
    const fieldsOf = (...kinds: RuleField['kind'][]) =>
        def.fields.filter((f) => kinds.includes(f.kind) && f.key);
    const accountOptions: ComboboxOption[] = useMemo(
        () => {
            const types: Record<string, string> = {
                asset: t('Assets'),
                liability: t('Liabilities'),
                equity: t('Equity'),
                revenue: t('Income'),
                expense: t('Expenses'),
            };

            return [
                ...fieldsOf('account').map((f) => ({
                    value: `@${f.key}`,
                    label: labelOf(f),
                    hint: t('from the form'),
                    group: t('Chosen in the form'),
                })),
                ...ofEntity(props.groups).map((g) => ({
                    value: `group:${g.id}`,
                    label: g.label,
                    hint: g.currencies.join(', '),
                    group: t('The account in the line’s currency'),
                })),
                ...ofEntity(props.accounts).map((a) => ({
                    value: String(a.id),
                    label: a.label,
                    hint: a.currency ?? undefined,
                    group: types[a.type],
                })),
            ];
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [def.fields, d.entity_id, t],
    );
    const currencyOptions = (empty: string): ReactNode => (
        <>
            <option value="">{empty}</option>
            {fieldsOf('currency', 'account').map((f) => (
                <option key={f.key} value={`@${f.key}`}>
                    {t('as in “:field”', { field: labelOf(f) })}
                </option>
            ))}
            {props.currencies.map((c) => (
                <option key={c} value={c}>
                    {c}
                </option>
            ))}
        </>
    );
    const numbers = fieldsOf('amount', 'number');

    const place = (key: string): string | null => {
        const [, line] = /^definition\.lines\.(\d+)/.exec(key) ?? [];
        if (line !== undefined) {
            return t('Line :n', { n: Number(line) + 1 });
        }
        const [, index] = /^definition\.fields\.(\d+)/.exec(key) ?? [];

        return index !== undefined
            ? labelOf(def.fields[Number(index)]) ||
                  t('Field :n', { n: Number(index) + 1 })
            : null;
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform(({ approval, ...x }) => ({
            ...x,
            entity_id: Number(x.entity_id),
            approval_limit:
                approval === 'never'
                    ? null
                    : approval === 'always'
                      ? '0'
                      : x.approval_limit,
            version: rule?.version ?? null,
        }));
        if (rule) {
            form.put(rulesRoutes.update.url(rule.id), { preserveScroll: true });
        } else {
            form.post(rulesRoutes.store.url(), { preserveScroll: true });
        }
    };

    return (
        <>
            <Head title={rule ? rule.name : t('New posting rule')} />
            <form
                onSubmit={submit}
                className="flex max-w-5xl flex-col gap-6 p-4"
            >
                <PageHeader
                    title={rule ? rule.name : t('New posting rule')}
                    description={
                        rule
                            ? t(
                                  'Changes apply to new entries. Recorded ones stay as they are.',
                              )
                            : t(
                                  'Say what the form asks for, then which accounts it goes to.',
                              )
                    }
                    actions={
                        rule &&
                        !rule.hasEntries && (
                            <ConfirmButton
                                title={t('Delete this rule?')}
                                description={t('This cannot be undone.')}
                                confirmLabel={t('Delete')}
                                onConfirm={() =>
                                    action.delete(
                                        rulesRoutes.destroy.url(rule.id),
                                    )
                                }
                            >
                                <Trash2 />
                                {t('Delete')}
                            </ConfirmButton>
                        )
                    }
                />

                {!rule && !start && props.readyMade.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('Start with a ready-made rule')}
                            </CardTitle>
                            <CardDescription>
                                {t(
                                    'It fills in the form below; change anything you like. Or write your own.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-2 sm:grid-cols-3">
                            {props.readyMade.map((r) => (
                                <button
                                    key={r.key}
                                    type="button"
                                    onClick={() => use(r)}
                                    className="rounded-md border p-3 text-start text-sm outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50"
                                >
                                    <span className="font-medium">
                                        {r.name}
                                    </span>
                                    <span className="mt-1 block text-xs text-muted-foreground">
                                        {r.description}
                                    </span>
                                </button>
                            ))}
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        <F
                            id="r-entity"
                            label={t('Entity')}
                            error={errors.entity_id}
                        >
                            <EntityPicker
                                id="r-entity"
                                entities={entities}
                                value={d.entity_id}
                                disabled={!!rule || !!start}
                                onChange={pickEntity}
                            />
                        </F>
                        <F id="r-name" label={t('Name')} error={errors.name}>
                            <Input
                                id="r-name"
                                required
                                maxLength={255}
                                value={d.name}
                                placeholder={t(
                                    'e.g. Currency swap for a client',
                                )}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                            />
                        </F>
                        <div className="sm:col-span-2">
                            <F
                                id="r-desc"
                                label={t('When to use it (optional)')}
                                error={errors.description}
                            >
                                <Textarea
                                    id="r-desc"
                                    rows={2}
                                    maxLength={1000}
                                    value={d.description}
                                    onChange={(e) =>
                                        form.setData(
                                            'description',
                                            e.target.value,
                                        )
                                    }
                                />
                            </F>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('What the form asks for')}</CardTitle>
                        <CardDescription>
                            {t('The date and a description are always there.')}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        {def.fields.map((f, i) => (
                            <div
                                key={i}
                                className="grid gap-3 rounded-md border p-3 sm:grid-cols-12"
                            >
                                <div className="sm:col-span-4">
                                    <F
                                        id={`f-label-${i}`}
                                        label={t('Label')}
                                        error={
                                            errors[
                                                `definition.fields.${i}.label`
                                            ]
                                        }
                                    >
                                        <Input
                                            id={`f-label-${i}`}
                                            required
                                            maxLength={100}
                                            value={f.label}
                                            onChange={(e) =>
                                                relabel(i, e.target.value)
                                            }
                                        />
                                    </F>
                                </div>
                                <div className="sm:col-span-3">
                                    <F
                                        id={`f-key-${i}`}
                                        label={t('Name in formulas')}
                                        error={
                                            errors[`definition.fields.${i}.key`]
                                        }
                                    >
                                        <Input
                                            id={`f-key-${i}`}
                                            required
                                            maxLength={40}
                                            className="font-mono text-sm"
                                            value={
                                                typedKey?.i === i
                                                    ? typedKey.key
                                                    : f.key
                                            }
                                            onChange={(e) =>
                                                setTypedKey({
                                                    i,
                                                    key: e.target.value.replace(
                                                        /[^\p{L}\p{N}_]/gu,
                                                        '',
                                                    ),
                                                })
                                            }
                                            onBlur={finishKey}
                                            onKeyDown={(e) => {
                                                if (e.key === 'Enter') {
                                                    e.preventDefault();
                                                    finishKey();
                                                }
                                            }}
                                        />
                                    </F>
                                </div>
                                <div className="sm:col-span-3">
                                    <F
                                        id={`f-kind-${i}`}
                                        label={t('Kind')}
                                        error={
                                            errors[
                                                `definition.fields.${i}.kind`
                                            ]
                                        }
                                    >
                                        <NativeSelect
                                            id={`f-kind-${i}`}
                                            value={f.kind}
                                            onChange={(e) => {
                                                setField(i, {
                                                    kind: e.target
                                                        .value as RuleField['kind'],
                                                    currency: '',
                                                });
                                                setSample((s) => ({
                                                    ...s,
                                                    [f.key]: '',
                                                }));
                                            }}
                                        >
                                            <option value="amount">
                                                {t('Amount of money')}
                                            </option>
                                            <option value="number">
                                                {t('Number or rate')}
                                            </option>
                                            <option value="account">
                                                {t('Bank or cash account')}
                                            </option>
                                            <option value="currency">
                                                {t('Currency')}
                                            </option>
                                            <option value="counterparty">
                                                {t('Counterparty')}
                                            </option>
                                            <option value="text">
                                                {t('Text')}
                                            </option>
                                        </NativeSelect>
                                    </F>
                                </div>
                                <div className="flex items-end justify-end gap-1 sm:col-span-2">
                                    <RowButtons
                                        i={i}
                                        count={def.fields.length}
                                        min={1}
                                        name={labelOf(f) || String(i + 1)}
                                        onMove={(by) =>
                                            setDef((x) => ({
                                                ...x,
                                                fields: move(x.fields, i, by),
                                            }))
                                        }
                                        onRemove={() =>
                                            setDef((x) => ({
                                                ...x,
                                                fields: x.fields.filter(
                                                    (_, n) => n !== i,
                                                ),
                                            }))
                                        }
                                    />
                                </div>
                                {f.kind === 'amount' && (
                                    <div className="sm:col-span-4">
                                        <F
                                            id={`f-cur-${i}`}
                                            label={t('Currency')}
                                            error={
                                                errors[
                                                    `definition.fields.${i}.currency`
                                                ]
                                            }
                                        >
                                            <NativeSelect
                                                id={`f-cur-${i}`}
                                                value={f.currency}
                                                onChange={(e) =>
                                                    setField(i, {
                                                        currency:
                                                            e.target.value,
                                                    })
                                                }
                                            >
                                                {currencyOptions(
                                                    t(
                                                        'Books’ currency (:currency)',
                                                        { currency: books },
                                                    ),
                                                )}
                                            </NativeSelect>
                                        </F>
                                    </div>
                                )}
                                <div
                                    className={
                                        f.kind === 'amount'
                                            ? 'sm:col-span-6'
                                            : 'sm:col-span-10'
                                    }
                                >
                                    <F
                                        id={`f-help-${i}`}
                                        label={t(
                                            'Hint under the field (optional)',
                                        )}
                                    >
                                        <Input
                                            id={`f-help-${i}`}
                                            maxLength={255}
                                            value={f.help}
                                            onChange={(e) =>
                                                setField(i, {
                                                    help: e.target.value,
                                                })
                                            }
                                        />
                                    </F>
                                </div>
                                <label className="flex items-center gap-2 self-end pb-2 text-sm sm:col-span-2">
                                    <Checkbox
                                        checked={f.required}
                                        onCheckedChange={(v) =>
                                            setField(i, {
                                                required: v === true,
                                            })
                                        }
                                    />
                                    {t('Required')}
                                </label>
                            </div>
                        ))}
                        <InputError message={errors['definition.fields']} />
                        <Button
                            type="button"
                            variant="outline"
                            className="justify-self-start"
                            onClick={() =>
                                setDef((x) => ({
                                    ...x,
                                    fields: [...x.fields, newField()],
                                }))
                            }
                        >
                            <Plus />
                            {t('Add a field')}
                        </Button>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('What gets booked')}</CardTitle>
                        <CardDescription>
                            {t(
                                'An amount is a field or a formula with + - * / and ( ). Lines that come to zero are left out.',
                            )}
                            {numbers.length > 0 && (
                                <span className="mt-1 flex flex-wrap items-center gap-1">
                                    {t('You can use:')}
                                    {numbers.map((f) => (
                                        <Badge
                                            key={f.key}
                                            variant="secondary"
                                            className="font-mono"
                                        >
                                            {f.key}
                                        </Badge>
                                    ))}
                                </span>
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        {def.lines.map((l, i) => (
                            <LineEditor
                                key={i}
                                line={l}
                                i={i}
                                errors={errors}
                                accountOptions={accountOptions}
                                currencyOptions={currencyOptions(
                                    t('Same as the amount'),
                                )}
                                books={books}
                                counterparties={fieldsOf('counterparty').map(
                                    (f) => ({ key: f.key, label: labelOf(f) }),
                                )}
                                onChange={(next) => setLine(i, next)}
                                buttons={
                                    <RowButtons
                                        i={i}
                                        count={def.lines.length}
                                        min={2}
                                        name={t('Line :n', { n: i + 1 })}
                                        onMove={(by) =>
                                            setDef((x) => ({
                                                ...x,
                                                lines: move(x.lines, i, by),
                                            }))
                                        }
                                        onRemove={() =>
                                            setDef((x) => ({
                                                ...x,
                                                lines: x.lines.filter(
                                                    (_, n) => n !== i,
                                                ),
                                            }))
                                        }
                                    />
                                }
                            />
                        ))}
                        <InputError
                            message={
                                errors['definition.lines'] ?? errors.definition
                            }
                        />
                        <Button
                            type="button"
                            variant="outline"
                            className="justify-self-start"
                            onClick={() =>
                                setDef((x) => ({
                                    ...x,
                                    lines: [...x.lines, newLine('credit')],
                                }))
                            }
                        >
                            <Plus />
                            {t('Add line')}
                        </Button>
                        <F
                            id="r-text"
                            label={t('Description of the entry (optional)')}
                            error={errors['definition.description']}
                        >
                            <Input
                                id="r-text"
                                maxLength={255}
                                value={def.description}
                                placeholder={d.name}
                                onChange={(e) =>
                                    setDef((x) => ({
                                        ...x,
                                        description: e.target.value,
                                    }))
                                }
                            />
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Put a field’s name in braces to include what was entered, e.g. :example.',
                                    {
                                        example: `{${def.fields[0]?.key || 'amount'}}`,
                                    },
                                )}
                            </p>
                        </F>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Try it')}</CardTitle>
                        <CardDescription>
                            {t(
                                'Enter an example to see the entry. Nothing is saved.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-6">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <F id="s-date" label={t('Date')}>
                                <Input
                                    id="s-date"
                                    type="date"
                                    value={sampleDate}
                                    onChange={(e) =>
                                        setSampleDate(e.target.value)
                                    }
                                />
                            </F>
                        </div>
                        <RuleFields
                            idPrefix="s"
                            fields={def.fields}
                            values={sample}
                            onChange={(k, v) =>
                                setSample((s) => ({ ...s, [k]: v }))
                            }
                            moneyAccounts={moneyAccounts}
                            counterparties={props.counterparties}
                            currencies={props.currencies}
                            books={books}
                        />
                        <EntryPreview
                            url={rulesRoutes.preview.url()}
                            payload={{
                                entity_id: Number(d.entity_id),
                                name: d.name,
                                definition: def,
                                values: sample,
                                date: sampleDate,
                            }}
                            ready={
                                !!d.entity_id &&
                                !!sampleDate &&
                                isFilledIn(def.fields, sample)
                            }
                            waiting={t('Fill in the example to see the entry.')}
                            explain={place}
                        />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Who can use it')}</CardTitle>
                        <CardDescription>
                            {t(
                                'Everyone who records transactions in this company can. Share it with others, and what they send waits as a draft for finance.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        <F
                            id="r-users"
                            label={t('Also share with')}
                            error={
                                errors.user_ids ??
                                Object.entries(errors).find(([k]) =>
                                    k.startsWith('user_ids.'),
                                )?.[1]
                            }
                        >
                            <Combobox
                                id="r-users"
                                value=""
                                placeholder={t('Add a person')}
                                onChange={(v) =>
                                    v &&
                                    form.setData('user_ids', [
                                        ...d.user_ids,
                                        Number(v),
                                    ])
                                }
                                options={props.users
                                    .filter((u) => !d.user_ids.includes(u.id))
                                    .map((u) => ({
                                        value: String(u.id),
                                        label: u.name,
                                    }))}
                            />
                            <div className="flex flex-wrap gap-1">
                                {d.user_ids.map((id) => {
                                    const name =
                                        props.users.find((u) => u.id === id)
                                            ?.name ?? '';

                                    return (
                                        <Badge key={id} variant="secondary">
                                            {name}
                                            <button
                                                type="button"
                                                aria-label={t('Remove :name', {
                                                    name,
                                                })}
                                                onClick={() =>
                                                    form.setData(
                                                        'user_ids',
                                                        d.user_ids.filter(
                                                            (x) => x !== id,
                                                        ),
                                                    )
                                                }
                                            >
                                                <X className="size-3" />
                                            </button>
                                        </Badge>
                                    );
                                })}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'They find it in My portal. They see only the form, with the names of accounts and counterparties it lets them choose.',
                                )}
                            </p>
                        </F>
                        <div className="grid content-start gap-4">
                            <F
                                id="r-approval"
                                label={t('A second person approves')}
                            >
                                <NativeSelect
                                    id="r-approval"
                                    value={d.approval}
                                    onChange={(e) =>
                                        form.setData(
                                            'approval',
                                            e.target.value as Approval,
                                        )
                                    }
                                >
                                    <option value="never">
                                        {t('Only above the company’s limit')}
                                    </option>
                                    <option value="above">
                                        {t('Entries above an amount')}
                                    </option>
                                    <option value="always">
                                        {t('Every entry')}
                                    </option>
                                </NativeSelect>
                            </F>
                            {d.approval === 'above' && (
                                <F
                                    id="r-limit"
                                    label={t('Amount')}
                                    error={errors.approval_limit}
                                >
                                    <AmountInput
                                        id="r-limit"
                                        required
                                        value={d.approval_limit}
                                        currency={books}
                                        onChange={(v) =>
                                            form.setData('approval_limit', v)
                                        }
                                    />
                                </F>
                            )}
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={d.is_active}
                                    onCheckedChange={(v) =>
                                        form.setData('is_active', v === true)
                                    }
                                />
                                {t('On: it can be used for new entries')}
                            </label>
                        </div>
                    </CardContent>
                </Card>

                <InputError message={errors.rule} />
                <div className="flex flex-wrap gap-2">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {rule ? t('Save') : t('Add rule')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={rulesRoutes.index()}>{t('Cancel')}</Link>
                    </Button>
                </div>
                {Object.keys(errors).length > 0 && (
                    <p className="text-sm text-destructive" role="alert">
                        {t('Not saved yet: check the marked fields above.')}
                    </p>
                )}

                {rule && rule.versions.length > 1 && (
                    <div className="text-xs text-muted-foreground">
                        <p className="font-medium">{t('Versions')}</p>
                        <ul>
                            {rule.versions.map((v) => (
                                <li key={v.version}>
                                    {t('Version :n', { n: v.version })} ·{' '}
                                    {v.by ?? t('System')} ·{' '}
                                    {formatDateTime(v.at, locale)}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </form>
        </>
    );
}

function LineEditor({
    line: l,
    i,
    errors,
    accountOptions,
    currencyOptions,
    books,
    counterparties,
    onChange,
    buttons,
}: {
    line: RuleLine;
    i: number;
    errors: Record<string, string | undefined>;
    accountOptions: ComboboxOption[];
    currencyOptions: ReactNode;
    books: string;
    counterparties: { key: string; label: string }[];
    onChange: (next: Partial<RuleLine>) => void;
    buttons: ReactNode;
}) {
    const { t } = useTrans();
    const [more, setMore] = useState(
        !!(l.currency || l.rate || l.counterparty || l.description),
    );
    const error = (name: string) => errors[`definition.lines.${i}.${name}`];
    const open =
        more || ['currency', 'rate', 'counterparty', 'description'].some(error);
    const balance = l.side === 'balance';

    return (
        <div className="grid gap-3 rounded-md border p-3 sm:grid-cols-12">
            <div className="sm:col-span-2">
                <F id={`l-side-${i}`} label={t('Side')} error={error('side')}>
                    <NativeSelect
                        id={`l-side-${i}`}
                        value={l.side}
                        onChange={(e) =>
                            onChange({
                                side: e.target.value as RuleLine['side'],
                            })
                        }
                    >
                        <option value="debit">{t('Debit')}</option>
                        <option value="credit">{t('Credit')}</option>
                        <option value="balance">{t('What is left')}</option>
                    </NativeSelect>
                </F>
            </div>
            <div className="sm:col-span-5">
                <F
                    id={`l-account-${i}`}
                    label={t('Account')}
                    error={error('account')}
                >
                    <Combobox
                        id={`l-account-${i}`}
                        value={l.account}
                        onChange={(v) => onChange({ account: v })}
                        options={accountOptions}
                        placeholder={t('Choose an account')}
                    />
                </F>
            </div>
            <div className="sm:col-span-3">
                {balance ? (
                    <p className="pt-6 text-xs text-muted-foreground">
                        {t(
                            'The difference between the other lines, in :currency, on the side that needs it.',
                            { currency: books },
                        )}
                    </p>
                ) : (
                    <F
                        id={`l-amount-${i}`}
                        label={t('Amount')}
                        error={error('amount')}
                    >
                        <Input
                            id={`l-amount-${i}`}
                            className="font-mono text-sm"
                            maxLength={200}
                            autoComplete="off"
                            value={l.amount}
                            placeholder="sold - fee"
                            onChange={(e) =>
                                onChange({ amount: e.target.value })
                            }
                        />
                    </F>
                )}
            </div>
            <div className="flex items-end justify-end gap-1 sm:col-span-2">
                {buttons}
            </div>
            {!open && (
                <button
                    type="button"
                    className="justify-self-start text-start text-xs text-muted-foreground underline underline-offset-2 hover:text-foreground sm:col-span-12 pointer-coarse:min-h-11"
                    onClick={() => setMore(true)}
                >
                    {balance
                        ? t('Counterparty, description')
                        : t('Currency, rate, counterparty, description')}
                </button>
            )}
            {open && (
                <>
                    {!balance && (
                        <>
                            <div className="sm:col-span-3">
                                <F
                                    id={`l-cur-${i}`}
                                    label={t('Currency')}
                                    error={error('currency')}
                                >
                                    <NativeSelect
                                        id={`l-cur-${i}`}
                                        value={l.currency}
                                        onChange={(e) =>
                                            onChange({
                                                currency: e.target.value,
                                            })
                                        }
                                    >
                                        {currencyOptions}
                                    </NativeSelect>
                                </F>
                            </div>
                            <div className="sm:col-span-3">
                                <F
                                    id={`l-rate-${i}`}
                                    label={t('Rate to :currency', {
                                        currency: books,
                                    })}
                                    error={error('rate')}
                                >
                                    <Input
                                        id={`l-rate-${i}`}
                                        className="font-mono text-sm"
                                        maxLength={200}
                                        autoComplete="off"
                                        value={l.rate}
                                        placeholder={t('Stored rate')}
                                        onChange={(e) =>
                                            onChange({ rate: e.target.value })
                                        }
                                    />
                                </F>
                            </div>
                        </>
                    )}
                    {counterparties.length > 0 && (
                        <div className="sm:col-span-3">
                            <F
                                id={`l-cp-${i}`}
                                label={t('Counterparty')}
                                error={error('counterparty')}
                            >
                                <NativeSelect
                                    id={`l-cp-${i}`}
                                    value={l.counterparty}
                                    onChange={(e) =>
                                        onChange({
                                            counterparty: e.target.value,
                                        })
                                    }
                                >
                                    <option value="">{t('None')}</option>
                                    {counterparties.map((c) => (
                                        <option key={c.key} value={`@${c.key}`}>
                                            {c.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </F>
                        </div>
                    )}
                    <div className="sm:col-span-3">
                        <F
                            id={`l-desc-${i}`}
                            label={t('Line description')}
                            error={error('description')}
                        >
                            <Input
                                id={`l-desc-${i}`}
                                maxLength={255}
                                value={l.description}
                                onChange={(e) =>
                                    onChange({ description: e.target.value })
                                }
                            />
                        </F>
                    </div>
                </>
            )}
        </div>
    );
}

function RowButtons({
    i,
    count,
    min,
    name,
    onMove,
    onRemove,
}: {
    i: number;
    count: number;
    min: number;
    name: string;
    onMove: (by: -1 | 1) => void;
    onRemove: () => void;
}) {
    const { t } = useTrans();

    return (
        <>
            <Button
                type="button"
                size="icon"
                variant="ghost"
                disabled={i === 0}
                aria-label={t('Move :name up', { name })}
                onClick={() => onMove(-1)}
            >
                <ArrowUp />
            </Button>
            <Button
                type="button"
                size="icon"
                variant="ghost"
                disabled={i === count - 1}
                aria-label={t('Move :name down', { name })}
                onClick={() => onMove(1)}
            >
                <ArrowDown />
            </Button>
            <Button
                type="button"
                size="icon"
                variant="ghost"
                disabled={count <= min}
                aria-label={t('Remove :name', { name })}
                onClick={onRemove}
            >
                <Trash2 />
            </Button>
        </>
    );
}

function F({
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

PostingRuleForm.layout = {
    breadcrumbs: [{ title: 'Posting rules', href: rulesRoutes.index() }],
};
