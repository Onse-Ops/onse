export type RuleField = {
    key: string;
    label: string;
    kind:
        | 'amount'
        | 'number'
        | 'currency'
        | 'account'
        | 'counterparty'
        | 'text';
    required: boolean;
    /** Of an amount: '' = the books' currency, a code, or '@key' of a field. */
    currency: string;
    help: string;
};

export type RuleLine = {
    side: 'debit' | 'credit' | 'balance';
    /** An account's id, 'group:ID', or '@key' of an account field. */
    account: string;
    amount: string;
    currency: string;
    rate: string;
    counterparty: string;
    description: string;
};

export type RuleDefinition = {
    description: string;
    fields: RuleField[];
    lines: RuleLine[];
};

const MAX_KEY = 40;

/** A field's name in formulas, made from its label: "Market rate" → market_rate. */
export function keyFromLabel(label: string, taken: string[]): string {
    return freeKey(
        label
            .toLowerCase()
            .replace(/[^\p{L}\p{N}]+/gu, '_')
            .replace(/^[^\p{L}]+|_+$/gu, '')
            .slice(0, MAX_KEY - 3)
            .replace(/_+$/, '') || 'field',
        taken,
    );
}

/** The name itself, or with a number when another field has it already. */
export function freeKey(name: string, taken: string[]): string {
    const base = name.slice(0, MAX_KEY - 3);
    let key = name;
    for (let n = 2; taken.includes(key); n++) {
        key = `${base}_${n}`;
    }

    return key;
}

/** Rename a field in a formula, leaving longer names that contain it alone. */
export function renameInFormula(
    formula: string,
    from: string,
    to: string,
): string {
    return formula.replace(/\p{L}[\p{L}\p{N}_]*/gu, (name) =>
        name === from ? to : name,
    );
}

/** Rename a field everywhere the rule mentions it. */
export function renameField(
    definition: RuleDefinition,
    from: string,
    to: string,
): RuleDefinition {
    if (from === to || from === '') {
        return definition;
    }
    const ref = (v: string) => (v === `@${from}` ? `@${to}` : v);
    const text = (v: string) => v.replaceAll(`{${from}}`, `{${to}}`);

    return {
        description: text(definition.description),
        fields: definition.fields.map((f) => ({
            ...f,
            key: f.key === from ? to : f.key,
            currency: ref(f.currency),
        })),
        lines: definition.lines.map((l) => ({
            ...l,
            account: ref(l.account),
            currency: ref(l.currency),
            counterparty: ref(l.counterparty),
            amount: renameInFormula(l.amount, from, to),
            rate: renameInFormula(l.rate, from, to),
            description: text(l.description),
        })),
    };
}

/** The currency an amount is typed in, when it is known yet. */
export function fieldCurrency(
    field: RuleField,
    fields: RuleField[],
    values: Record<string, string>,
    accounts: { id: number; currency: string }[],
    books: string,
): string | null {
    if (field.currency === '') {
        return books;
    }
    if (!field.currency.startsWith('@')) {
        return field.currency;
    }
    const source = fields.find((f) => f.key === field.currency.slice(1));
    const value = source ? (values[source.key] ?? '') : '';

    return source?.kind === 'account'
        ? (accounts.find((a) => String(a.id) === value)?.currency ?? null)
        : value || null;
}

/** Whether every required field has something in it. */
export function isFilledIn(
    fields: RuleField[],
    values: Record<string, string>,
): boolean {
    return fields.every(
        (f) => !f.required || (values[f.key] ?? '').trim() !== '',
    );
}
