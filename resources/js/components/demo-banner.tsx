import { usePage } from '@inertiajs/react';
import { FlaskConical } from 'lucide-react';
import { useTrans } from '@/hooks/use-trans';

/** Shown on a public demo instance (DEMO_MODE=true) above every page. */
export function DemoBanner() {
    const { demo } = usePage().props;
    const { t } = useTrans();

    if (!demo) {
        return null;
    }

    return (
        <div
            role="note"
            className="flex items-center gap-2 border-b bg-amber-50 px-4 py-2 text-sm text-amber-950 dark:bg-amber-950/40 dark:text-amber-100"
        >
            <FlaskConical className="size-4 shrink-0" aria-hidden />
            <p className="text-pretty">
                {t(
                    'Demo: anyone can see what you enter, and everything resets every night. Don’t enter real data.',
                )}
            </p>
        </div>
    );
}
