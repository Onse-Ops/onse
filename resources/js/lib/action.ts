import { router } from '@inertiajs/react';
import { toast } from 'sonner';

type Options = NonNullable<Parameters<typeof router.post>[2]>;
type Payload = Parameters<typeof router.post>[1];
type Errors = Record<string, string>;

/**
 * One-click actions (delete, archive, approve…) outside a form. A refusal
 * from the server comes back as validation errors that no field on the page
 * shows, so they are toasted instead of failing silently.
 */
function withErrors(options: Options = {}): Options {
    return {
        preserveScroll: true,
        ...options,
        onError: (errors: Errors) => {
            const first = Object.values(errors)[0];
            if (first) {
                toast.error(first);
            }
            options.onError?.(errors);
        },
    };
}

export const action = {
    post: (url: string, data: Payload = {}, options?: Options) =>
        router.post(url, data, withErrors(options)),
    put: (url: string, data: Payload = {}, options?: Options) =>
        router.put(url, data, withErrors(options)),
    patch: (url: string, data: Payload = {}, options?: Options) =>
        router.patch(url, data, withErrors(options)),
    delete: (url: string, options?: Options) =>
        router.delete(
            url,
            withErrors(options) as Parameters<typeof router.delete>[1],
        ),
};
