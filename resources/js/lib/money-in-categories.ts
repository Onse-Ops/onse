type Category = { id: number; entityId: number; label: string; type: string };

/**
 * What money received can be booked to: income first, then the spending
 * categories it may be a refund of. Balance-sheet categories are in both
 * lists already, so only real costs are added.
 */
export function moneyInCategories<T extends Category>(
    income: T[],
    expense: T[],
): T[] {
    return [...income, ...expense.filter((c) => c.type === 'expense')];
}
