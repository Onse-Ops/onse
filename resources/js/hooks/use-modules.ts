import { usePage } from '@inertiajs/react';

/**
 * Which modules are on (App\Modules\Module), to leave out parts of a shared
 * page and links to screens that are gone. A key the server doesn't send
 * counts as on. Display only: the server refuses on its own.
 */
export function useModules(): (key: string) => boolean {
    const { modules } = usePage().props;

    return (key) => modules?.[key] !== false;
}

/**
 * Whether anything reads a company's registration details (legal name,
 * registration and tax numbers): invoices, contracts, payroll, KYC and the
 * ownership records. With all of those off they are left out of the page.
 */
export function useRegistrationDetails(): boolean {
    const on = useModules();

    return [
        'invoicing',
        'agreements',
        'payroll',
        'compliance',
        'structure',
    ].some(on);
}
