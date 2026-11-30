import { router } from '@inertiajs/react';
import { useTrans } from '@/hooks/use-trans';
import { Combobox } from '@/components/ui/combobox';

/** Switch the entity of a per-entity finance page (keeps other query params). */
export function EntityPicker({
    entities,
    value,
    url,
    query = {},
}: {
    entities: { id: number; code: string; name: string }[];
    value: number;
    url: string;
    query?: Record<string, string | number | null | undefined>;
}) {
    const { t } = useTrans();

    return (
        <Combobox
            aria-label={t('Entity')}
            className="w-56"
            value={String(value)}
            options={entities.map((e) => ({
                value: String(e.id),
                label: e.name,
                hint: e.code,
            }))}
            onChange={(v) =>
                router.get(
                    url,
                    {
                        ...Object.fromEntries(
                            Object.entries(query).filter(
                                ([, q]) =>
                                    q !== null && q !== undefined && q !== '',
                            ),
                        ),
                        entity: v,
                    },
                    { preserveState: true },
                )
            }
        />
    );
}
