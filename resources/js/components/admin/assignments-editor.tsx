import { Plus, Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import { Combobox } from '@/components/ui/combobox';

export type Assignment = { role_id: number; entity_id: number | null };
export type RoleOption = {
    id: number;
    name: string;
    label: string;
    isOwner: boolean;
};
export type EntityOption = { id: number; code: string; name: string };

/**
 * Edits a list of (role, scope) pairs. Scope "All entities" = global.
 */
export function AssignmentsEditor({
    value,
    onChange,
    roles,
    entities,
}: {
    value: Assignment[];
    onChange: (value: Assignment[]) => void;
    roles: RoleOption[];
    entities: EntityOption[];
}) {
    const { t } = useTrans();

    const update = (index: number, patch: Partial<Assignment>) => {
        onChange(value.map((a, i) => (i === index ? { ...a, ...patch } : a)));
    };

    const add = () => {
        const fallback = roles.find((r) => !r.isOwner) ?? roles[0];
        if (fallback) {
            onChange([...value, { role_id: fallback.id, entity_id: null }]);
        }
    };

    return (
        <div className="space-y-2">
            {value.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    {t('No roles granted in the app.')}
                </p>
            )}
            {value.map((assignment, index) => {
                const role = roles.find((r) => r.id === assignment.role_id);

                return (
                    <div key={index} className="flex gap-2">
                        <NativeSelect
                            aria-label={t('Role')}
                            value={assignment.role_id}
                            onChange={(e) => {
                                const next = roles.find(
                                    (r) => r.id === Number(e.target.value),
                                );
                                update(index, {
                                    role_id: Number(e.target.value),
                                    // Owner is global-only.
                                    ...(next?.isOwner
                                        ? { entity_id: null }
                                        : {}),
                                });
                            }}
                        >
                            {roles.map((r) => (
                                <option key={r.id} value={r.id}>
                                    {r.label}
                                </option>
                            ))}
                        </NativeSelect>
                        <Combobox
                            aria-label={t('Scope')}
                            value={String(assignment.entity_id ?? '')}
                            disabled={role?.isOwner}
                            onChange={(v) =>
                                update(index, {
                                    entity_id: v ? Number(v) : null,
                                })
                            }
                            clearable
                            clearLabel={t('All entities')}
                            placeholder={t('All entities')}
                            options={entities.map((entity) => ({
                                value: String(entity.id),
                                label: `${entity.code} — ${entity.name}`,
                            }))}
                        />
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            aria-label={t('Remove role')}
                            onClick={() =>
                                onChange(value.filter((_, i) => i !== index))
                            }
                        >
                            <Trash2 />
                        </Button>
                    </div>
                );
            })}
            <Button type="button" variant="outline" size="sm" onClick={add}>
                <Plus />
                {t('Add role')}
            </Button>
        </div>
    );
}
