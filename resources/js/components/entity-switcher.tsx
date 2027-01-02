import { router, usePage } from '@inertiajs/react';
import { Building2 } from 'lucide-react';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import { update } from '@/routes/current-entity';
import { Combobox } from '@/components/ui/combobox';

type Switcher = {
    current: number | null;
    entities: { id: number; code: string; name: string }[];
} | null;

/**
 * Header filter: "All entities" or one entity. A viewing filter only; the
 * server re-checks access on every request.
 */
export function EntitySwitcher({
    className,
    onSwitched,
}: {
    className?: string;
    onSwitched?: () => void;
}) {
    const { t } = useTrans();
    const switcher = usePage().props.entitySwitcher as Switcher;

    if (!switcher || switcher.entities.length === 0) {
        return null;
    }

    return (
        <div className={cn('flex items-center gap-2', className)}>
            <Building2
                className="hidden size-4 shrink-0 text-muted-foreground sm:block"
                aria-hidden
            />
            <Combobox
                className={cn('h-8', className ?? 'w-40 sm:w-60')}
                aria-label={t('Entity')}
                value={
                    switcher.current === null ? '' : String(switcher.current)
                }
                clearable
                clearLabel={t('All entities')}
                placeholder={t('All entities')}
                options={switcher.entities.map((e) => ({
                    value: String(e.id),
                    label: e.name,
                    hint: e.code,
                }))}
                onChange={(v) =>
                    router.put(
                        update().url,
                        { entity_id: v ? Number(v) : null },
                        { preserveScroll: true, onSuccess: onSwitched },
                    )
                }
            />
        </div>
    );
}
