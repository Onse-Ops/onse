export type Replacements = Record<string, string | number>;

/**
 * Laravel-style `:name` placeholders. One pass over the original text, so
 * `:to` never eats the start of `:total` and inserted values are never
 * substituted again. Unknown placeholders are left as-is.
 */
export function interpolate(text: string, replacements?: Replacements): string {
    if (!replacements) {
        return text;
    }

    return text.replace(/:([A-Za-z_]\w*)/g, (match, key: string) =>
        key in replacements ? String(replacements[key]) : match,
    );
}
