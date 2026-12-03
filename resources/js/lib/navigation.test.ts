import { describe, expect, it } from 'vite-plus/test';
import { buildNavigation, locate } from './navigation';

const t = (k: string) => k;
const all = new Proxy({}, { get: () => true }) as Record<string, boolean>;

describe('navigation', () => {
    it('keeps the sidebar short for a full-access user', () => {
        const nav = buildNavigation(t, all, 3);
        const entries = nav.main.flatMap((g) => g.sections);
        expect(entries.length).toBeLessThanOrEqual(12);
        expect(nav.footer.map((s) => s.key)).toEqual(['settings']);
        expect(entries.find((s) => s.key === 'inbox')?.badge).toBe(3);
    });

    it('locates the longest matching page', () => {
        const nav = buildNavigation(t, all, 0);
        const sections = [
            ...nav.main.flatMap((g) => g.sections),
            ...nav.footer,
        ];

        // Invoices are tabs of Transactions; bills have their own path.
        expect(locate(sections, '/finance/bills')?.page.href).toBeDefined();
        expect(
            locate(sections, '/finance/invoices/settings')?.section.key,
        ).toBe('transactions');
        expect(locate(sections, '/finance/wallets/inbox')?.section.key).toBe(
            'inbox',
        );
        expect(locate(sections, '/finance/wallets/3/edit')?.section.key).toBe(
            'accounts',
        );
        expect(locate(sections, '/pnl/structure')?.section.key).toBe(
            'settings',
        );
        expect(locate(sections, '/pnl/drill')?.page.title).toBe('P&L');
        expect(locate(sections, '/finance/transactions/12')?.section.key).toBe(
            'transactions',
        );
        expect(locate(sections, '/nowhere')).toBeNull();
    });

    it('gives employees their portal instead of an empty menu', () => {
        const nav = buildNavigation(t, {}, 0);
        expect(nav.main.flatMap((g) => g.sections).map((s) => s.key)).toEqual([
            'dashboard',
            'portal',
        ]);
        expect(nav.footer).toEqual([]);
    });
});
