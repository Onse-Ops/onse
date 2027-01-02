import { usePage } from '@inertiajs/react';
import { useTrans } from '@/hooks/use-trans';
import { buildNavigation, type InboxCounts } from '@/lib/navigation';

/** The navigation of whoever is signed in, with what waits for them. */
export function useNavigation() {
    const { t } = useTrans();
    const { auth, modules, inboxCount, inboxCounts, timeOffCount } = usePage<{
        inboxCount?: number;
        inboxCounts?: InboxCounts;
        timeOffCount?: number;
    }>().props;

    return buildNavigation(
        t,
        auth.can,
        inboxCount ?? 0,
        timeOffCount ?? 0,
        inboxCounts,
        modules,
    );
}
