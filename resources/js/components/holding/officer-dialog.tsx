import { useForm } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';
import InputError from '@/components/input-error';
import { PersonPicker, type PersonOption } from '@/components/person-picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { useTrans } from '@/hooks/use-trans';
import { todayLocal } from '@/lib/intl';
import entities from '@/routes/holding/entities';

export type Officer = {
    id: number;
    person: { id: number; name: string };
    role: string;
    roleLabel: string;
    title: string | null;
    canSign: boolean;
    effectiveFrom: string;
    effectiveTo: string | null;
    notes: string | null;
    isActive: boolean;
};

export function OfficerDialog({
    entityId,
    roles,
    officer,
    trigger,
}: {
    entityId: number;
    roles: { value: string; label: string }[];
    officer?: Officer;
    trigger: ReactNode;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const [person, setPerson] = useState<PersonOption | null>(
        officer ? officer.person : null,
    );

    const form = useForm({
        role: officer?.role ?? roles[0]?.value ?? 'director',
        title: officer?.title ?? '',
        can_sign: officer?.canSign ?? false,
        effective_from: officer?.effectiveFrom ?? todayLocal(),
        effective_to: officer?.effectiveTo ?? '',
        notes: officer?.notes ?? '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            person_id: person?.id ?? null,
            effective_to: data.effective_to || null,
        }));
        const options = {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        };
        if (officer) {
            form.put(
                entities.officers.update.url({
                    entity: entityId,
                    officer: officer.id,
                }),
                options,
            );
        } else {
            form.post(entities.officers.store.url(entityId), options);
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
                            {officer ? t('Edit officer') : t('Add officer')}
                        </DialogTitle>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="officer_person">{t('Person')}</Label>
                        <PersonPicker
                            id="officer_person"
                            value={person}
                            onChange={setPerson}
                        />
                        <InputError message={errors.person_id} />
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="role">{t('Role')}</Label>
                            <NativeSelect
                                id="role"
                                value={form.data.role}
                                onChange={(e) =>
                                    form.setData('role', e.target.value)
                                }
                            >
                                {roles.map((r) => (
                                    <option key={r.value} value={r.value}>
                                        {r.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="title">{t('Title')}</Label>
                            <Input
                                id="title"
                                value={form.data.title}
                                onChange={(e) =>
                                    form.setData('title', e.target.value)
                                }
                            />
                        </div>
                    </div>

                    <label className="flex items-center gap-3">
                        <Checkbox
                            checked={form.data.can_sign}
                            onCheckedChange={(v) =>
                                form.setData('can_sign', v === true)
                            }
                        />
                        <span className="text-sm">
                            {t('Can sign on behalf of the entity')}
                        </span>
                    </label>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="officer_from">{t('From')}</Label>
                            <Input
                                id="officer_from"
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
                            <Label htmlFor="officer_to">
                                {t('Until (leave empty if current)')}
                            </Label>
                            <Input
                                id="officer_to"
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
                        <Label htmlFor="officer_notes">{t('Notes')}</Label>
                        <Input
                            id="officer_notes"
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
