/** Locale-aware date-time for tables ("27 Nov 2026, 14:05"). */
export function formatDateTime(
    iso: string | null | undefined,
    locale: string,
): string {
    if (!iso) {
        return '—';
    }

    return new Intl.DateTimeFormat(locale === 'uk' ? 'uk-UA' : 'en-GB', {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(new Date(iso));
}
