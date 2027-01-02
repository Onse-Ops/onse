import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import {
    ArrowLeftRight,
    Banknote,
    Building2,
    Contact,
    FileSignature,
    FileSpreadsheet,
    Inbox,
    LayoutGrid,
    Receipt,
    Settings2,
    Handshake,
    UserRound,
    History,
    Wallet,
} from 'lucide-react';
import { dashboard, portal } from '@/routes';
import activity from '@/routes/activity';
import apiTokens from '@/routes/api-tokens';
import roles from '@/routes/admin/roles';
import integrations from '@/routes/admin/integrations';
import ssoMappings from '@/routes/admin/sso-mappings';
import users from '@/routes/admin/users';
import budgets from '@/routes/budgets';
import equity from '@/routes/equity';
import bankInbox from '@/routes/finance/bank-inbox';
import documentTypes from '@/routes/document-types';
import drafts from '@/routes/finance/drafts';
import categories from '@/routes/finance/categories';
import chart from '@/routes/finance/chart';
import counterparties from '@/routes/finance/counterparties';
import exchangeRates from '@/routes/finance/exchange-rates';
import bills from '@/routes/finance/bills';
import invoices from '@/routes/finance/invoices';
import moneyAccounts from '@/routes/finance/money-accounts';
import payments from '@/routes/finance/payments';
import periods from '@/routes/finance/periods';
import reversals from '@/routes/finance/reversals';
import { forecast } from '@/routes/finance';
import commitments from '@/routes/finance/commitments';
import cards from '@/routes/finance/cards';
import postingRules from '@/routes/finance/rules';
import reports from '@/routes/finance/reports';
import financeSettings from '@/routes/finance/settings';
import transactions from '@/routes/finance/transactions';
import wallets from '@/routes/finance/wallets';
import bankRules from '@/routes/finance/bank-rules';
import walletRules from '@/routes/finance/wallets/rules';
import complianceSettings from '@/routes/compliance/settings';
import modulesRoutes from '@/routes/modules';
import { structure } from '@/routes/holding';
import entities from '@/routes/holding/entities';
import entityFields from '@/routes/holding/fields';
import entityGroups from '@/routes/holding/groups';
import payroll from '@/routes/payroll';
import agreements from '@/routes/people/agreements';
import templates from '@/routes/people/templates';
import persons from '@/routes/persons';
import { calendar } from '@/routes/people';
import pnl from '@/routes/pnl';
import { toUrl } from '@/lib/utils';

type Href = NonNullable<InertiaLinkProps['href']>;

/** One screen; shown as a tab inside its section. */
export type NavPage = {
    title: string;
    href: Href;
    group?: string;
    /**
     * Names the tab for pages whose URL can't (a bill opens under
     * /finance/invoices/…); the page sends it as the `navTab` prop.
     */
    tab?: string;
    /** Items waiting on this screen (Inbox tabs). */
    badge?: number;
};

/** What waits in each Inbox tab (shared prop `inboxCounts`). */
export type InboxCounts = Partial<
    Record<'bank' | 'wallets' | 'payments' | 'drafts', number>
>;

/** One sidebar entry: a job to be done, with its related screens as tabs. */
export type NavSection = {
    key: string;
    title: string;
    icon: LucideIcon;
    pages: NavPage[];
    badge?: number;
};

export type NavSectionGroup = { label: string | null; sections: NavSection[] };

type Can = Record<string, boolean | undefined>;

/** Shared prop `modules`: what the owner has turned off is false. */
export type ModuleFlags = Record<string, boolean | undefined>;

/**
 * The whole navigation in one place (navigation only; every endpoint
 * authorises itself). Sections without a permitted page disappear.
 */
/**
 * Where a sidebar entry leads: its first screen, or for the Inbox the first
 * tab with something waiting.
 */
export function sectionHref(section: NavSection): Href {
    return (section.pages.find((p) => (p.badge ?? 0) > 0) ?? section.pages[0])
        .href;
}

export function buildNavigation(
    t: (key: string) => string,
    can: Can,
    inboxCount: number,
    timeOffCount = 0,
    inboxCounts: InboxCounts = {},
    modules: ModuleFlags = {},
): { main: NavSectionGroup[]; footer: NavSection[] } {
    // Only for modules without permissions of their own: the permissions of
    // the others are already false in `can`.
    const on = (module: string) => modules[module] !== false;
    const pages = (...list: (NavPage | false)[]) =>
        list.filter((p): p is NavPage => p !== false);
    const section = (
        key: string,
        title: string,
        icon: LucideIcon,
        list: NavPage[],
        badge?: number,
    ): NavSection[] =>
        list.length > 0 ? [{ key, title, icon, pages: list, badge }] : [];

    const work: NavSection[] = [
        ...section(
            'inbox',
            t('Inbox'),
            Inbox,
            pages(
                !!can['finance.view'] && {
                    title: t('Bank lines'),
                    href: bankInbox.index(),
                    badge: inboxCounts.bank,
                },
                !!can['wallets.view'] && {
                    title: t('Wallet transfers'),
                    href: wallets.inbox(),
                    badge: inboxCounts.wallets,
                },
                // Its badge counts payments too, also for a wallet user without finance access.
                !!(
                    (can['finance.view'] && on('commitments')) ||
                    (can['wallets.view'] && can['payments'])
                ) && {
                    title: t('Payments'),
                    href: payments.waiting(),
                    badge: inboxCounts.payments,
                },
                !!can['finance.view'] && {
                    title: t('Drafts'),
                    href: drafts.index(),
                    badge: inboxCounts.drafts,
                },
            ),
            inboxCount,
        ),
    ];

    const paymentsPage: NavPage = {
        title: t('Payments calendar'),
        href: payments.index(),
    };
    const money: NavSection[] = [
        ...section(
            'transactions',
            t('Transactions'),
            ArrowLeftRight,
            pages(
                !!can['finance.view'] && {
                    title: t('All'),
                    href: transactions.index(),
                },
                !!can['finance.view'] && on('commitments') && paymentsPage,
                !!can['finance.view'] &&
                    on('commitments') && {
                        title: t('Commitments'),
                        href: commitments.index(),
                    },
                !!can['finance.view'] &&
                    on('accounting') && {
                        title: t('Posting rules'),
                        href: postingRules.index(),
                    },
                !!can['finance.view'] && {
                    title: t('Reversals'),
                    href: reversals.index(),
                },
            ),
        ),
        ...section(
            'invoices',
            t('Invoices'),
            Receipt,
            pages(
                !!can['finance.view'] &&
                    on('invoicing') && {
                        title: t('Sales invoices'),
                        href: invoices.index(),
                        tab: 'sales',
                    },
                !!can['finance.view'] &&
                    on('invoicing') && {
                        title: t('Bills'),
                        href: bills.index(),
                        tab: 'bills',
                    },
                !!can['finance.post'] &&
                    on('invoicing') && {
                        title: t('Settings'),
                        href: invoices.settings(),
                    },
            ),
        ),
        ...section(
            'accounts',
            t('Accounts'),
            Wallet,
            pages(
                !!can['finance.view'] && {
                    title: t('Bank and cash'),
                    href: moneyAccounts.index(),
                },
                !!can['finance.post'] && {
                    title: t('Bank rules'),
                    href: bankRules.index(),
                },
                !!can['finance.view'] &&
                    on('commitments') && {
                        title: t('Cards'),
                        href: cards.index(),
                    },
                !!can['wallets.view'] && {
                    title: t('Crypto wallets'),
                    href: wallets.index(),
                },
                !!can['wallets.view'] && {
                    title: t('Wallet rules'),
                    href: walletRules.index(),
                },
            ),
        ),
    ];

    const finance: NavSection[] = [
        ...section(
            'reports',
            t('Reports'),
            FileSpreadsheet,
            pages(
                !!can['finance.view'] && { title: t('P&L'), href: pnl.index() },
                !!can['reports.consolidated'] && {
                    title: t('P&L by entity'),
                    href: pnl.matrix(),
                },
                !!can['finance.view'] && {
                    title: t('Categories'),
                    href: reports.categories(),
                },
                !!can['finance.view'] && {
                    title: t('Funding'),
                    href: reports.funding(),
                },
                !!can['finance.view'] && {
                    title: t('Debts'),
                    href: reports.debts(),
                },
                !!can['finance.view'] && {
                    title: t('Net worth'),
                    href: reports.netWorth(),
                },
                !!can['finance.view'] &&
                    on('accounting') && {
                        title: t('Trial balance'),
                        href: reports.trialBalance(),
                    },
                !!can['finance.view'] && {
                    title: t('Account statement'),
                    href: reports.statement(),
                },
                // Planning sits with the reports it is compared to.
                !!can['budget.view'] && {
                    title: t('Budgets'),
                    href: budgets.index(),
                },
                !!can['finance.view'] && {
                    title: t('Forecast'),
                    href: forecast(),
                },
            ),
        ),
    ];

    // Everyone with a person record has the calendar; for portal-only
    // employees it sits in their portal entry (see `home`).
    const calendarPage: NavPage = { title: t('Calendar'), href: calendar() };
    const people: NavSection[] = [
        ...section(
            'people',
            t('People'),
            Contact,
            pages(
                !!can['people.view'] && {
                    title: t('People'),
                    href: persons.index(),
                },
                !!can['people.view'] && on('employment') && calendarPage,
            ),
            timeOffCount || undefined,
        ),
        ...section(
            'payroll',
            t('Payroll'),
            Banknote,
            pages(
                !!can['payroll.view'] && {
                    title: t('Payroll'),
                    href: payroll.index(),
                },
            ),
        ),
    ];

    const company: NavSection[] = [
        ...section(
            'entities',
            t('Entities'),
            Building2,
            pages(
                !!can['entities.view'] && {
                    title: t('Entities'),
                    href: entities.index(),
                },
                !!can['entities.view'] &&
                    on('structure') && {
                        title: t('Structure'),
                        href: structure(),
                    },
                !!can['equity.view'] && {
                    title: t('Equity'),
                    href: equity.index(),
                },
                !!can['entities.manage:global'] &&
                    on('structure') && {
                        title: t('Entity groups'),
                        href: entityGroups.index(),
                    },
            ),
        ),
        // Who we deal with: vendors and customers, with their money and papers.
        ...section(
            'counterparties',
            t('Counterparties'),
            Handshake,
            pages(
                !!(can['finance.view'] || can['agreements.manage']) && {
                    title: t('Counterparties'),
                    href: counterparties.index(),
                },
            ),
        ),
        // Contracts of our companies, with people and with counterparties.
        ...section(
            'agreements',
            t('Agreements'),
            FileSignature,
            pages(
                !!can['agreements.manage'] && {
                    title: t('Agreements'),
                    href: agreements.index(),
                },
                !!can['agreements.manage'] && {
                    title: t('Templates'),
                    href: templates.index(),
                },
            ),
        ),
    ];

    // Setup that is touched rarely lives behind one entry.
    const footer: NavSection[] = section(
        'settings',
        t('Settings'),
        Settings2,
        pages(
            !!can['users.manage'] && {
                title: t('Users'),
                href: users.index(),
                group: 'access',
            },
            !!can['users.manage'] && {
                title: t('Roles'),
                href: roles.index(),
                group: 'access',
            },
            !!can['users.manage'] && {
                title: t('SSO mappings'),
                href: ssoMappings.index(),
                group: 'access',
            },
            !!can['settings.manage'] && {
                title: t('Integrations'),
                href: integrations.index(),
                group: 'access',
            },
            // Staff only: portal-only employees keep an empty footer (their
            // personal settings still list it).
            Object.values(can).some(Boolean) && {
                title: t('AI assistant (MCP)'),
                href: apiTokens.index(),
                group: 'access',
            },
            !!can['owner'] && {
                title: t('Modules'),
                href: modulesRoutes.index(),
                group: 'company',
            },
            !!can['entities.manage:global'] && {
                title: t('Company fields'),
                href: entityFields.index(),
                group: 'company',
            },
            !!can['settings.manage'] && {
                title: t('Document types'),
                href: documentTypes.index(),
                group: 'company',
            },
            !!can['compliance.manage:global'] && {
                title: t('Compliance'),
                href: complianceSettings.edit(),
                group: 'company',
            },
            !!can['finance.view'] && {
                title: t('Categories'),
                href: categories.index(),
                group: 'books',
            },
            !!can['finance.view'] &&
                on('accounting') && {
                    title: t('Chart of accounts'),
                    href: chart.index(),
                    group: 'books',
                },
            !!can['finance.view'] &&
                on('accounting') && {
                    title: t('P&L structure'),
                    href: pnl.structure(),
                    group: 'books',
                },
            !!can['finance.view'] &&
                on('accounting') && {
                    title: t('Accounting periods'),
                    href: periods.index(),
                    group: 'books',
                },
            !!can['finance.view'] && {
                title: t('Exchange rates'),
                href: exchangeRates.index(),
                group: 'books',
            },
            !!can['settings.manage'] && {
                title: t('Finance settings'),
                href: financeSettings.edit(),
                group: 'books',
            },
        ),
    );

    const staff =
        [...work, ...money, ...finance, ...people, ...company].length > 0;
    // Staff who don't read people still reach their own calendar.
    if (staff && !can['people.view'] && can['calendar']) {
        people.unshift({
            key: 'people',
            title: t('People'),
            icon: Contact,
            pages: [calendarPage],
            badge: timeOffCount || undefined,
        });
    }
    // So do staff who look after a commitment without reading finances.
    if (staff && !can['finance.view'] && can['payments']) {
        money.unshift({
            key: 'payments',
            title: t('Payments calendar'),
            icon: ArrowLeftRight,
            // With an inbox the count is there.
            badge: work.length > 0 ? undefined : inboxCount || undefined,
            pages: [paymentsPage],
        });
    }
    const home: NavSection[] = [
        {
            key: 'dashboard',
            title: t('Dashboard'),
            icon: LayoutGrid,
            pages: [{ title: t('Dashboard'), href: dashboard() }],
        },
        ...work,
        // Staff read the activity of their areas; employees find theirs in the portal.
        ...(staff || can['audit.view']
            ? [
                  {
                      key: 'activity',
                      title: t('Activity'),
                      icon: History,
                      pages: [{ title: t('Activity'), href: activity.index() }],
                  },
              ]
            : []),
        // Employees without other screens get their portal up front; staff find it in the user menu.
        ...(staff
            ? []
            : [
                  {
                      key: 'portal',
                      title: t('My portal'),
                      icon: UserRound,
                      badge: timeOffCount || undefined,
                      pages: [
                          { title: t('My portal'), href: portal() },
                          ...(can['calendar'] ? [calendarPage] : []),
                          ...(can['payments'] ? [paymentsPage] : []),
                          { title: t('My activity'), href: activity.index() },
                      ],
                  },
              ]),
    ];

    return {
        main: [
            { label: null, sections: home },
            { label: t('Money'), sections: money },
            { label: t('Finance'), sections: finance },
            { label: t('People'), sections: people },
            { label: t('Company'), sections: company },
        ].filter((g) => g.sections.length > 0),
        footer,
    };
}

/**
 * The places in the bottom bar of a phone, next to the menu: what is used
 * most, or for someone without those the first ones they have.
 */
export function phoneSections(nav: { main: NavSectionGroup[] }): NavSection[] {
    const all = nav.main.flatMap((g) => g.sections);
    const usual = ['dashboard', 'transactions', 'inbox'].flatMap((key) =>
        all.filter((s) => s.key === key),
    );

    return [...usual, ...all.filter((s) => !usual.includes(s))].slice(0, 3);
}

export function pathOf(href: Href): string {
    const url = toUrl(href);

    return url.startsWith('http') ? new URL(url).pathname : url.split('?')[0];
}

/**
 * The section and page the current path belongs to: the longest page path
 * that prefixes it (so /finance/wallets/inbox is the inbox, not wallets),
 * or the section's page named by `tab` when the page sends one.
 */
export function locate(
    sections: NavSection[],
    currentPath: string,
    tab?: string | null,
): { section: NavSection; page: NavPage } | null {
    let best: { section: NavSection; page: NavPage; length: number } | null =
        null;
    for (const section of sections) {
        for (const page of section.pages) {
            const path = pathOf(page.href);
            const matches =
                currentPath === path ||
                currentPath.startsWith(path.endsWith('/') ? path : `${path}/`);
            if (matches && (best === null || path.length > best.length)) {
                best = { section, page, length: path.length };
            }
        }
    }

    if (best === null) {
        return null;
    }
    // A page that knows its tab (a bill under /finance/invoices/12) picks it.
    const named = tab ? best.section.pages.find((p) => p.tab === tab) : null;

    return { section: best.section, page: named ?? best.page };
}
