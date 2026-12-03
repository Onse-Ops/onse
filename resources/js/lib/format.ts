import { localeTag } from '@/lib/intl';

/** Locale-aware date-time for tables ("27 Nov 2026, 14:05"). */
export function formatDateTime(
    iso: string | null | undefined,
    locale: string,
): string {
    if (!iso) {
        return '—';
    }

    return new Intl.DateTimeFormat(localeTag(locale), {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(new Date(iso));
}
