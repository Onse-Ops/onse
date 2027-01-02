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
                event.preventDefault();
                toast.error(message, { id: 'offline' });
            }),
        [message],
    );
}
