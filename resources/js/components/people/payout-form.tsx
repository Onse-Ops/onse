import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';
import portalRoutes from '@/routes/portal';

/** The person proposes payout details; HR approves them before use. */
export function PayoutForm({
    current,
    onSaved,
    submitLabel,
}: {
    current: Record<string, string | null> | null;
    onSaved?: () => void;
    submitLabel?: string;
}) {
    const { t } = useTrans();
    const form = useForm({
        iban: current?.iban ?? '',
        bank_name: current?.bank_name ?? '',
        crypto_address: current?.crypto_address ?? '',
        crypto_network: current?.crypto_network ?? '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(portalRoutes.payout.url(), {
            preserveScroll: true,
            onSuccess: () => onSaved?.(),
        });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Change payout details')}</CardTitle>
                <CardDescription>
                    {t(
                        'HR confirms the change before it is used for payments.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <Label htmlFor="iban">IBAN</Label>
                        <Input
                            id="iban"
                            className="font-mono"
                            value={form.data.iban}
                            onChange={(e) =>
                                form.setData('iban', e.target.value)
                            }
                        />
                        <InputError message={form.errors.iban} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="bank_name">{t('Bank')}</Label>
                        <Input
                            id="bank_name"
                            value={form.data.bank_name}
                            onChange={(e) =>
                                form.setData('bank_name', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="crypto_address">
                            {t('Crypto address')}
                        </Label>
                        <Input
                            id="crypto_address"
                            className="font-mono"
                            value={form.data.crypto_address}
                            onChange={(e) =>
                                form.setData('crypto_address', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="crypto_network">{t('Network')}</Label>
                        <Input
                            id="crypto_network"
                            value={form.data.crypto_network}
                            onChange={(e) =>
                                form.setData('crypto_network', e.target.value)
                            }
                            placeholder="TRON, Ethereum…"
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <Button type="submit" disabled={form.processing}>
                            {submitLabel ?? t('Send for approval')}
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}
