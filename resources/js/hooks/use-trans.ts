import { usePage } from '@inertiajs/react';
import { interpolate, type Replacements } from '@/lib/interpolate';

/**
 * Translate UI strings. Keys are the English source text (Laravel JSON
 * translations), so English needs no file and a missing translation falls
 * back to English. Placeholders use Laravel's `:name` syntax.
 *
 *   const { t } = useTrans();
 *   t('Users');
 *   t('Password link sent to :email.', { email });
 */
export function useTrans() {
    const { translations, locale } = usePage().props;

    function t(key: string, replacements?: Replacements): string {
        return interpolate(translations?.[key] ?? key, replacements);
    }

    return { t, locale };
}
