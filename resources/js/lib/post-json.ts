/** Laravel's XSRF cookie, sent back as a header (as Inertia does). */
function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export type JsonResult<T> =
    | { ok: true; data: T }
    /** Validation messages by field (the first of each); empty = it failed otherwise. */
    | { ok: false; errors: Record<string, string> };

/** POST for a page that stays as it is (a preview), outside Inertia's visits. */
export async function postJson<T>(
    url: string,
    body: unknown,
    signal?: AbortSignal,
): Promise<JsonResult<T>> {
    const response = await fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrfToken(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify(body),
        signal,
    });
    if (response.ok) {
        return { ok: true, data: (await response.json()) as T };
    }
    const failed = (await response.json().catch(() => null)) as {
        errors?: Record<string, string[]>;
    } | null;

    return {
        ok: false,
        errors: Object.fromEntries(
            Object.entries(failed?.errors ?? {}).map(([k, v]) => [k, v[0]]),
        ),
    };
}
