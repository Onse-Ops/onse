import { describe, expect, it } from 'vite-plus/test';
import {
    buildNavigation,
    locate,
    phoneSections,
    sectionHref,
} from './navigation';

const t = (k: string) => k;
const all = new Proxy({}, { get: () => true }) as Record<string, boolean>;

describe('navigation', () => {
    it('keeps the sidebar short for a full-access user', () => {
        const nav = buildNavigation(t, all, 3);
        const entries = nav.main.flatMap((g) => g.sections);
        expect(entries.length).toBeLessThanOrEqual(12);
        expect(nav.footer.map((s) => s.key)).toEqual(['settings']);
        expect(
            nav.main.map((g) => [g.label, g.sections.map((s) => s.key)]),
        ).toEqual([
            [null, ['dashboard', 'inbox', 'activity']],
            ['Money', ['transactions', 'invoices', 'accounts']],
            ['Finance', ['reports']],
            ['People', ['people', 'payroll']],
            ['Company', ['entities', 'counterparties', 'agreements']],
        ]);
        expect(entries.find((s) => s.key === 'inbox')?.badge).toBe(3);
    });

    it('counts per Inbox tab and opens the first tab with something waiting', () => {
        const inbox = (counts: Record<string, number>) =>
            buildNavigation(t, all, 6, 0, counts)
                .main.flatMap((g) => g.sections)
                .find((s) => s.key === 'inbox')!;

        const busy = inbox({ bank: 0, wallets: 6, payments: 0, drafts: 0 });
        expect(busy.pages.map((p) => p.badge)).toEqual([0, 6, 0, 0]);
        expect(sectionHref(busy)).toEqual(busy.pages[1].href);

        // Nothing waiting: the first tab, as before.
        const quiet = inbox({});
        expect(sectionHref(quiet)).toEqual(quiet.pages[0].href);
    });

    it('offers the modules screen to owners only', () => {
        const titles = (can: Record<string, boolean>) =>
            buildNavigation(t, can, 0).footer.flatMap((s) =>
                s.pages.map((p) => p.title),
            );
        expect(titles({ owner: true })).toContain('Modules');
        expect(
            titles({ 'settings.manage': true, 'users.manage': true }),
        ).not.toContain('Modules');
    });

    it('leaves out modules that are off', () => {
        const nav = (modules: Record<string, boolean>, can = all) =>
            buildNavigation(t, can, 0, 0, {}, modules);
        const titles = (modules: Record<string, boolean>) =>
            nav(modules)
                .main.flatMap((g) => g.sections)
                .flatMap((s) => s.pages.map((p) => `${s.key}: ${p.title}`));
        const gone = (key: string) => {
            const left = titles({ [key]: false });
            return titles({}).filter((p) => !left.includes(p));
        };

        expect(gone('invoicing')).toEqual([
            'invoices: Sales invoices',
            'invoices: Bills',
            'invoices: Settings',
        ]);
        expect(gone('structure')).toEqual([
            'entities: Structure',
            'entities: Entity groups',
        ]);
        expect(gone('employment')).toEqual(['people: Calendar']);
        expect(gone('accounting')).toEqual([
            'transactions: Posting rules',
            'reports: Trial balance',
        ]);
        const setup = (modules: Record<string, boolean>) =>
            nav(modules)
                .footer.flatMap((s) => s.pages)
                .map((p) => p.title);
        expect(
            setup({}).filter((p) => !setup({ accounting: false }).includes(p)),
        ).toEqual(['Chart of accounts', 'P&L structure', 'Accounting periods']);
        expect(setup({ accounting: false })).toContain('Categories');
        // can.payments is false then too (the server sends both).
        const left = nav({ commitments: false }, {
            'finance.view': true,
        } as Record<string, boolean>);
        const pages = left.main.flatMap((g) =>
            g.sections.flatMap((s) => s.pages.map((p) => p.title)),
        );
        for (const title of [
            'Payments',
            'Payments calendar',
            'Commitments',
            'Cards',
        ]) {
            expect(pages).not.toContain(title);
        }
        expect(pages).toContain('Bank lines');
    });

    it('locates the longest matching page', () => {
        const nav = buildNavigation(t, all, 0);
        const sections = [
            ...nav.main.flatMap((g) => g.sections),
            ...nav.footer,
        ];

        expect(locate(sections, '/finance/bills')?.page.tab).toBe('bills');
        expect(
            locate(sections, '/finance/invoices/settings')?.section.key,
        ).toBe('invoices');
        // A bill opens under /finance/invoices/…; the page names its tab.
        expect(locate(sections, '/finance/invoices/12')?.page.tab).toBe(
            'sales',
        );
        expect(
            locate(sections, '/finance/invoices/12', 'bills')?.page.tab,
        ).toBe('bills');
        expect(
            locate(sections, '/finance/invoices/create', 'bills')?.section.key,
        ).toBe('invoices');
        // An unknown tab never moves the page out of its section.
        expect(
            locate(sections, '/finance/transactions/12', 'bills')?.page.title,
        ).toBe('All');
        // Counterparties and agreements are company records now.
        expect(locate(sections, '/finance/counterparties/7')?.section.key).toBe(
            'counterparties',
        );
        expect(locate(sections, '/people/agreements/3')?.section.key).toBe(
            'agreements',
        );
        // Planning is a tab of the reports.
        expect(locate(sections, '/budgets/2')?.section.key).toBe('reports');
        expect(locate(sections, '/equity')?.section.key).toBe('entities');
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

    it('puts the calendar under People, or in the portal for employees', () => {
        const staff = buildNavigation(t, all, 0, 2);
        const people = staff.main
            .flatMap((g) => g.sections)
            .find((s) => s.key === 'people');
        expect(people?.pages.map((p) => p.title)).toEqual([
            'People',
            'Calendar',
        ]);
        expect(people?.badge).toBe(2);

        const employee = buildNavigation(t, { calendar: true }, 0, 1);
        const portalEntry = employee.main
            .flatMap((g) => g.sections)
            .find((s) => s.key === 'portal');
        expect(portalEntry?.pages.map((p) => p.title)).toEqual([
            'My portal',
            'Calendar',
            'My activity',
        ]);
        expect(portalEntry?.badge).toBe(1);

        // Staff who don't read people still reach it.
        const finance = buildNavigation(
            t,
            { 'finance.view': true, calendar: true },
            0,
        );
        expect(
            finance.main
                .flatMap((g) => g.sections)
                .find((s) => s.key === 'people')?.pages[0].title,
        ).toBe('Calendar');
    });

    it('leads whoever looks after a commitment to the payments calendar', () => {
        const titles = (can: Record<string, boolean>, key: string) =>
            buildNavigation(t, can, 0)
                .main.flatMap((g) => g.sections)
                .find((s) => s.key === key)
                ?.pages.map((p) => p.title);

        expect(titles({ payments: true }, 'portal')).toContain(
            'Payments calendar',
        );
        expect(
            titles({ 'people.view': true, payments: true }, 'payments'),
        ).toEqual(['Payments calendar']);
        // The count shows once: on the inbox when there is one.
        const badges = (can: Record<string, boolean>) =>
            buildNavigation(t, can, 4)
                .main.flatMap((g) => g.sections)
                .filter((s) => s.badge)
                .map((s) => s.key);
        expect(badges({ 'people.view': true, payments: true })).toEqual([
            'payments',
        ]);
        expect(badges({ 'wallets.view': true, payments: true })).toEqual([
            'inbox',
        ]);
        expect(
            titles({ 'wallets.view': true, payments: true }, 'inbox'),
        ).toEqual(['Wallet transfers', 'Payments']);
        // With finance access it is a tab of Transactions.
        expect(
            titles({ 'finance.view': true, payments: true }, 'payments'),
        ).toBeUndefined();
    });

    it('gives employees their portal instead of an empty menu', () => {
        const nav = buildNavigation(t, {}, 0);
        expect(nav.main.flatMap((g) => g.sections).map((s) => s.key)).toEqual([
            'dashboard',
            'portal',
        ]);
        expect(nav.footer).toEqual([]);
    });

    it('fills the bottom bar of a phone with what each person has', () => {
        const keys = (can: Record<string, boolean>, modules = {}) =>
            phoneSections(buildNavigation(t, can, 0, 0, {}, modules)).map(
                (s) => s.key,
            );

        expect(keys(all)).toEqual(['dashboard', 'transactions', 'inbox']);
        // No finance: the first places they do have.
        expect(keys({ 'people.view': true, 'payroll.view': true })).toEqual([
            'dashboard',
            'activity',
            'people',
        ]);
        expect(keys({})).toEqual(['dashboard', 'portal']);
    });
});
