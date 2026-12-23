import { describe, expect, it } from 'vite-plus/test';
import {
    fieldCurrency,
    freeKey,
    isFilledIn,
    keyFromLabel,
    renameField,
    renameInFormula,
    type RuleField,
} from './posting-rules';

const field = (over: Partial<RuleField>): RuleField => ({
    key: 'a',
    label: 'A',
    kind: 'amount',
    required: true,
    currency: '',
    help: '',
    ...over,
});

describe('keyFromLabel', () => {
    it('makes a name usable in formulas, in any alphabet', () => {
        expect(keyFromLabel('Market rate, %', [])).toBe('market_rate');
        expect(keyFromLabel('Комісія банку', [])).toBe('комісія_банку');
        expect(keyFromLabel('2nd fee', [])).toBe('nd_fee');
        expect(keyFromLabel('???', [])).toBe('field');
    });
    it('keeps names apart and within the limit', () => {
        expect(keyFromLabel('Fee', ['fee', 'fee_2'])).toBe('fee_3');
        expect(keyFromLabel('x'.repeat(80), []).length).toBeLessThanOrEqual(40);
        expect(freeKey('Fee', ['fee'])).toBe('Fee');
        expect(freeKey('x'.repeat(40), ['x'.repeat(40)])).toHaveLength(39);
    });
});

describe('renaming a field', () => {
    it('changes whole names only', () => {
        expect(
            renameInFormula('fee + bank_fee - fee2 * fee', 'fee', 'cost'),
        ).toBe('cost + bank_fee - fee2 * cost');
    });
    it('follows it through the rule', () => {
        const next = renameField(
            {
                description: 'Sold {sold} from {from}',
                fields: [
                    field({ key: 'from', kind: 'account' }),
                    field({ key: 'sold', currency: '@from' }),
                ],
                lines: [
                    {
                        side: 'credit',
                        account: '@from',
                        amount: 'sold',
                        currency: '@from',
                        rate: '',
                        counterparty: '',
                        description: '{from}',
                    },
                ],
            },
            'from',
            'source',
        );
        expect(next.description).toBe('Sold {sold} from {source}');
        expect(next.fields.map((f) => [f.key, f.currency])).toEqual([
            ['source', ''],
            ['sold', '@source'],
        ]);
        expect(next.lines[0]).toMatchObject({
            account: '@source',
            currency: '@source',
            amount: 'sold',
            description: '{source}',
        });
    });
});

describe('the form', () => {
    const accounts = [{ id: 7, currency: 'USD' }];
    const fields = [
        field({ key: 'acc', kind: 'account' }),
        field({ key: 'cur', kind: 'currency' }),
        field({ key: 'fee', required: false }),
    ];
    it('knows the currency of an amount', () => {
        const of = (currency: string, values = {}) =>
            fieldCurrency(field({ currency }), fields, values, accounts, 'EUR');
        expect(of('')).toBe('EUR');
        expect(of('GBP')).toBe('GBP');
        expect(of('@acc')).toBeNull();
        expect(of('@acc', { acc: '7' })).toBe('USD');
        expect(of('@cur', { cur: 'PLN' })).toBe('PLN');
    });
    it('is filled in without its optional fields', () => {
        expect(isFilledIn(fields, { acc: '7', cur: ' ' })).toBe(false);
        expect(isFilledIn(fields, { acc: '7', cur: 'PLN' })).toBe(true);
    });
});
