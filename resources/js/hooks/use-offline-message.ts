import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';
import { useTrans } from '@/hooks/use-trans';

/** Without a connection a tap does nothing by itself: say so, keep the page. */
export function useOfflineMessage(): void {
    const { t } = useTrans();
    const message = t('No connection. What you entered is still here.');

    useEffect(
        () =>
            router.on('networkError', (event) => {
                // Inertia fires this also for an error after the server has
                // answered, when the work may be saved. Never prevent the
                // event: a failed prefetch would then block its link.
                const { error } = event.detail as {
                    error?: { code?: string };
                };
                if (error?.code === 'ERR_NETWORK') {
                    toast.error(message, { id: 'offline' });
                }
            }),
        [message],
    );
}
