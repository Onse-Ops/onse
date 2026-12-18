import { useForm } from '@inertiajs/react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { CountrySelect } from '@/components/country-select';
import InputError from '@/components/input-error';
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
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import counterparties from '@/routes/finance/counterparties';

export type CounterpartyDetails = {
    id: number;
    name: string;
    kind: string;
    taxId: string | null;
    address: string | null;
    country: string | null;
    email: string | null;
    website: string | null;
    login: string | null;
    notes: string | null;
};

/** Add a counterparty, or edit one (finance.post). */
export function CounterpartyDialog({
    kinds,
    countries,
    counterparty,
    trigger,
}: {
    kinds: { value: string; label: string }[];
    countries: string[];
    counterparty?: CounterpartyDetails;
    trigger: ReactNode;
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        name: counterparty?.name ?? '',
        kind: counterparty?.kind ?? 'vendor',
        tax_id: counterparty?.taxId ?? '',
        address: counterparty?.address ?? '',
        country: counterparty?.country ?? '',
        email: counterparty?.email ?? '',
        website: counterparty?.website ?? '',
        login: counterparty?.login ?? '',
        notes: counterparty?.notes ?? '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                if (!counterparty) form.reset();
            },
        };
        if (counterparty) {
            form.put(counterparties.update.url(counterparty.id), options);
        } else {
            form.post(counterparties.store.url(), options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {counterparty
                                ? counterparty.name
                                : t('Add counterparty')}
                        </DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="cp-name">{t('Name')}</Label>
                            <Input
                                id="cp-name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                required
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-kind">{t('Kind')}</Label>
                            <NativeSelect
                                id="cp-kind"
                                value={form.data.kind}
                                onChange={(e) =>
                                    form.setData('kind', e.target.value)
                                }
                            >
                                {kinds.map((k) => (
                                    <option key={k.value} value={k.value}>
                                        {k.label}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-country">{t('Country')}</Label>
                            <CountrySelect
                                id="cp-country"
                                codes={countries}
                                value={form.data.country}
                                onChange={(v) => form.setData('country', v)}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-tax">{t('Tax or VAT ID')}</Label>
                            <Input
                                id="cp-tax"
                                value={form.data.tax_id}
                                onChange={(e) =>
                                    form.setData('tax_id', e.target.value)
                                }
                            />
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="cp-address">
                                {t('Billing address')}
                            </Label>
                            <Textarea
                                id="cp-address"
                                rows={2}
                                value={form.data.address}
                                onChange={(e) =>
                                    form.setData('address', e.target.value)
                                }
                            />
                            <InputError message={form.errors.address} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-email">
                                {t('Email address')}
                            </Label>
                            <Input
                                id="cp-email"
                                type="email"
                                value={form.data.email}
                                onChange={(e) =>
                                    form.setData('email', e.target.value)
                                }
                            />
                            <InputError message={form.errors.email} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-website">{t('Website')}</Label>
                            <Input
                                id="cp-website"
                                inputMode="url"
                                placeholder="figma.com"
                                value={form.data.website}
                                onChange={(e) =>
                                    form.setData('website', e.target.value)
                                }
                            />
                            <InputError message={form.errors.website} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cp-login">{t('Login')}</Label>
                            <Input
                                id="cp-login"
                                autoComplete="off"
                                placeholder={t(
                                    'Email or username used on their site',
                                )}
                                value={form.data.login}
                                onChange={(e) =>
                                    form.setData('login', e.target.value)
                                }
                            />
                            <InputError message={form.errors.login} />
                        </div>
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
