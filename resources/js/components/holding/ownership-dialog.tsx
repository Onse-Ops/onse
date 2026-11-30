import { useForm } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';
import InputError from '@/components/input-error';
import { PersonPicker, type PersonOption } from '@/components/person-picker';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useTrans } from '@/hooks/use-trans';
import { todayLocal } from '@/lib/intl';
import entities from '@/routes/holding/entities';

export type Shareholding = {
    id: number;
    percentage: string;
    shareClass: string | null;
    shares: number | null;
    effectiveFrom: string;
    effectiveTo: string | null;
    notes: string | null;
    owner: {
        kind: 'entity' | 'person';
        id: number;
        name: string | null;
        code: string | null;
    };
};

export function OwnershipDialog({
    entityId,
    ownerEntities,
    shareholding,
    trigger,
}: {
    entityId: number;
    ownerEntities: { id: number; code: string; name: string }[];
    shareholding?: Shareholding;
    trigger: ReactNode;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const [kind, setKind] = useState<'entity' | 'person'>(
        shareholding?.owner.kind ?? 'person',
    );
    const [person, setPerson] = useState<PersonOption | null>(
        shareholding?.owner.kind === 'person'
            ? { id: shareholding.owner.id, name: shareholding.owner.name ?? '' }
            : null,
    );

    const form = useForm({
        owner_entity_id:
            shareholding?.owner.kind === 'entity'
                ? String(shareholding.owner.id)
                : '',
        percentage: shareholding ? String(Number(shareholding.percentage)) : '',
        share_class: shareholding?.shareClass ?? '',
        shares: shareholding?.shares ? String(shareholding.shares) : '',
        effective_from: shareholding?.effectiveFrom ?? todayLocal(),
        effective_to: shareholding?.effectiveTo ?? '',
        notes: shareholding?.notes ?? '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            owner_entity_id:
                kind === 'entity' && data.owner_entity_id
                    ? Number(data.owner_entity_id)
                    : null,
            owner_person_id: kind === 'person' ? (person?.id ?? null) : null,
            shares: data.shares ? Number(data.shares) : null,
            effective_to: data.effective_to || null,
        }));
        const options = {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        };
        if (shareholding) {
            form.put(
                entities.ownerships.update.url({
                    entity: entityId,
                    ownership: shareholding.id,
                }),
                options,
            );
        } else {
            form.post(entities.ownerships.store.url(entityId), options);
        }
    };

    const errors = form.errors as Record<string, string | undefined>;

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {shareholding
                                ? t('Edit shareholding')
                                : t('Add shareholder')}
                        </DialogTitle>
                    </DialogHeader>

                    <ToggleGroup
                        type="single"
                        variant="outline"
                        value={kind}
                        onValueChange={(v) =>
                            v && setKind(v as 'entity' | 'person')
                        }
                        disabled={!!shareholding}
                    >
                        <ToggleGroupItem value="person">
                            {t('Person')}
                        </ToggleGroupItem>
                        <ToggleGroupItem value="entity">
                            {t('Entity')}
                        </ToggleGroupItem>
                    </ToggleGroup>

                    {kind === 'person' ? (
                        <div className="grid gap-2">
                            <Label htmlFor="owner_person">
                                {t('Shareholder')}
                            </Label>
                            <PersonPicker
                                id="owner_person"
                                value={person}
                                onChange={setPerson}
                            />
                            <InputError
                                message={errors.owner_person_id ?? errors.owner}
                            />
                        </div>
                    ) : (
                        <div className="grid gap-2">
                            <Label htmlFor="owner_entity_id">
                                {t('Shareholder')}
                            </Label>
                            <NativeSelect
                                id="owner_entity_id"
                                value={form.data.owner_entity_id}
                                onChange={(e) =>
                                    form.setData(
                                        'owner_entity_id',
                                        e.target.value,
                                    )
                                }
                            >
                                <option value="">
                                    {t('Choose an entity')}
                                </option>
                                {shareholding?.owner.kind === 'entity' &&
                                    !ownerEntities.some(
                                        (e) => e.id === shareholding.owner.id,
                                    ) && (
                                        <option value={shareholding.owner.id}>
                                            {t('Restricted entity')}
                                        </option>
                                    )}
                                {ownerEntities.map((e) => (
                                    <option key={e.id} value={e.id}>
                                        {e.code} — {e.name}
                                    </option>
                                ))}
                            </NativeSelect>
                            <InputError
                                message={errors.owner_entity_id ?? errors.owner}
                            />
                        </div>
                    )}

                    <div className="grid gap-4 sm:grid-cols-3">
                        <div className="grid gap-2">
                            <Label htmlFor="percentage">{t('Share, %')}</Label>
                            <Input
                                id="percentage"
                                inputMode="decimal"
                                value={form.data.percentage}
                                onChange={(e) =>
                                    form.setData('percentage', e.target.value)
                                }
                                required
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="share_class">
                                {t('Share class')}
                            </Label>
                            <Input
                                id="share_class"
                                value={form.data.share_class}
                                onChange={(e) =>
                                    form.setData('share_class', e.target.value)
                                }
                                placeholder={t('Ordinary')}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="shares">
                                {t('Number of shares')}
                            </Label>
                            <Input
                                id="shares"
                                inputMode="numeric"
                                value={form.data.shares}
                                onChange={(e) =>
                                    form.setData('shares', e.target.value)
                                }
                            />
                        </div>
                    </div>
                    <InputError message={errors.percentage ?? errors.shares} />

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="effective_from">{t('From')}</Label>
                            <Input
                                id="effective_from"
                                type="date"
                                value={form.data.effective_from}
                                onChange={(e) =>
                                    form.setData(
                                        'effective_from',
                                        e.target.value,
                                    )
                                }
                                required
                            />
                            <InputError message={errors.effective_from} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="effective_to">
                                {t('Until (leave empty if current)')}
                            </Label>
                            <Input
                                id="effective_to"
                                type="date"
                                value={form.data.effective_to}
                                onChange={(e) =>
                                    form.setData('effective_to', e.target.value)
                                }
                            />
                            <InputError message={errors.effective_to} />
                        </div>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="notes">{t('Notes')}</Label>
                        <Input
                            id="notes"
                            value={form.data.notes}
                            onChange={(e) =>
                                form.setData('notes', e.target.value)
                            }
                        />
                    </div>

                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
