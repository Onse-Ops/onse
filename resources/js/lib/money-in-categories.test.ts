import { describe, expect, it } from 'vite-plus/test';
import { moneyInCategories } from './money-in-categories';

const c = (id: number, type: string) => ({
    id,
    entityId: 1,
    label: `c${id}`,
    type,
});

describe('moneyInCategories', () => {
    it('adds costs after income, without repeating the balance sheet', () => {
        const income = [c(1, 'revenue'), c(3, 'equity')];
        const expense = [c(2, 'expense'), c(3, 'equity')];

        expect(moneyInCategories(income, expense).map((x) => x.id)).toEqual([
            1, 3, 2,
        ]);
    });
});
