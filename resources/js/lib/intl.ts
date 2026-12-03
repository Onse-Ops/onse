/** Interface language → Intl locale (dates, numbers, country names). */
const TAGS: Record<string, string> = {
    en: 'en-GB',
    uk: 'uk-UA',
    ru: 'ru-RU',
    pt: 'pt-PT',
};

export function localeTag(locale: string): string {
    return TAGS[locale] ?? 'en-GB';
}

const tag = localeTag;

/** Browser-provided display names, so no country/currency name tables ship. */
const cache = new Map<string, Intl.DisplayNames>();

function names(locale: string, type: 'region' | 'currency'): Intl.DisplayNames {
    const key = `${locale}:${type}`;
    let dn = cache.get(key);
    if (!dn) {
        dn = new Intl.DisplayNames([tag(locale)], { type });
        cache.set(key, dn);
    }

    return dn;
}

export function countryName(
    code: string | null | undefined,
    locale: string,
): string {
    if (!code) {
        return '—';
    }

    try {
        return names(locale, 'region').of(code) ?? code;
    } catch {
        return code;
    }
}

export function currencyName(code: string, locale: string): string {
    try {
        return names(locale, 'currency').of(code) ?? code;
    } catch {
        return code;
    }
}

export function formatDate(
    iso: string | null | undefined,
    locale: string,
): string {
    if (!iso) {
        return '—';
    }

    // Formats the calendar day in UTC so it never shifts. Accepts a date
    // ("2026-11-05") or a timestamp ("2026-11-05T12:00:00+00:00", its day
    // as written); anything unparsable is shown as is instead of throwing.
    const day = /^\d{4}-\d{2}-\d{2}/.exec(iso)?.[0];
    const date = day ? new Date(`${day}T00:00:00Z`) : new Date(Number.NaN);
    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat(tag(locale), {
        dateStyle: 'medium',
        timeZone: 'UTC',
    }).format(date);
}

export function monthName(month: number, locale: string): string {
    return new Intl.DateTimeFormat(tag(locale), {
        month: 'long',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(2000, month - 1, 1)));
}

/** "51.0000" → "51%", "33.3333" → "33.3333%" */
export function formatPercent(value: string | number, locale: string): string {
    return `${new Intl.NumberFormat(tag(locale), { maximumFractionDigits: 4 }).format(Number(value))}%`;
}

/** Today as YYYY-MM-DD in the user's own time zone (not UTC). */
export function todayLocal(now: Date = new Date()): string {
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

/** "2026-11" → "November 2026" (raw value back if it is not a month). */
export function formatMonth(period: string, locale: string): string {
    const m = /^(\d{4})-(\d{2})$/.exec(period);
    if (!m) {
        return period;
    }

    return new Intl.DateTimeFormat(tag(locale), {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, 1)));
}
