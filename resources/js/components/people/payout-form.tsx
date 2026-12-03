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
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import portalRoutes from '@/routes/portal';

/** Networks we pay on (PayoutNetworks::KEYS on the server). */
export const PAYOUT_NETWORKS = [
    { value: 'tron', label: 'TRON' },
    { value: 'ethereum', label: 'Ethereum' },
] as const;

/** Stored key → name; older free-text entries ("TRC20", "ETH"…) map too. */
export function payoutNetwork(value: string | null | undefined): string {
    const key = networkKey(value);

    return PAYOUT_NETWORKS.find((n) => n.value === key)?.label ?? value ?? '';
}

function networkKey(value: string | null | undefined): string {
    const v = (value ?? '')
        .trim()
        .toLowerCase()
        .replace(/[^a-z0-9]/g, '');
    if (['tron', 'trx', 'trc20'].includes(v)) {
        return 'tron';
    }
    if (['ethereum', 'eth', 'erc20'].includes(v)) {
        return 'ethereum';
    }

    return '';
}

/** Guess the network from the address shape, while none is chosen. */
function detectNetwork(address: string): string {
    const a = address.trim();
    if (/^T[1-9A-HJ-NP-Za-km-z]{33}$/.test(a)) {
        return 'tron';
    }
    if (/^0x[0-9a-fA-F]{40}$/.test(a)) {
        return 'ethereum';
    }

    return '';
}

/** What the companies the person works for can pay with. */
export type PayoutOptions = { networks: string[]; bank: boolean };

/**
 * The person proposes payout details; HR approves them before use. Only
 * the ways their companies can pay are offered.
 */
export function PayoutForm({
    current,
    options,
    onSaved,
    submitLabel,
}: {
    current: Record<string, string | null> | null;
    options: PayoutOptions;
    onSaved?: () => void;
    submitLabel?: string;
}) {
    const { t } = useTrans();
    const networks = PAYOUT_NETWORKS.filter((n) =>
        options.networks.includes(n.value),
    );
    const allowed = (key: string) =>
        networks.some((n) => n.value === key) ? key : '';
    const crypto = networks.length > 0;
    const form = useForm({
        iban: current?.iban ?? '',
        bank_name: current?.bank_name ?? '',
        crypto_address: current?.crypto_address ?? '',
        crypto_network: allowed(
            networkKey(current?.crypto_network) ||
                detectNetwork(current?.crypto_address ?? '') ||
                (networks.length === 1 ? networks[0].value : ''),
        ),
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        // Only what is shown is sent: details for a way no company pays
        // any more stay as they are.
        form.transform((d) => ({
            ...(options.bank ? { iban: d.iban, bank_name: d.bank_name } : {}),
            ...(crypto
                ? {
                      crypto_address: d.crypto_address,
                      crypto_network: d.crypto_network,
                  }
                : {}),
        }));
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
                {!options.bank && !crypto ? (
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'The companies you work for have no way to pay set up yet. The people team will let you know.',
                        )}
                    </p>
                ) : (
                    <form
                        onSubmit={submit}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {options.bank && (
                            <>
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
                                    <Label htmlFor="bank_name">
                                        {t('Bank')}
                                    </Label>
                                    <Input
                                        id="bank_name"
                                        value={form.data.bank_name}
                                        onChange={(e) =>
                                            form.setData(
                                                'bank_name',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </>
                        )}
                        {crypto && (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="crypto_address">
                                        {t('Crypto address')}
                                    </Label>
                                    <Input
                                        id="crypto_address"
                                        className="font-mono"
                                        value={form.data.crypto_address}
                                        onChange={(e) => {
                                            const address = e.target.value;
                                            form.setData((d) => ({
                                                ...d,
                                                crypto_address: address,
                                                crypto_network:
                                                    allowed(
                                                        detectNetwork(address),
                                                    ) || d.crypto_network,
                                            }));
                                        }}
                                    />
                                    <InputError
                                        message={form.errors.crypto_address}
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="crypto_network">
                                        {t('Network')}
                                    </Label>
                                    <NativeSelect
                                        id="crypto_network"
                                        value={form.data.crypto_network}
                                        onChange={(e) =>
                                            form.setData(
                                                'crypto_network',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="">
                                            {t('Choose a network')}
                                        </option>
                                        {networks.map((n) => (
                                            <option
                                                key={n.value}
                                                value={n.value}
                                            >
                                                {n.label}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                    <InputError
                                        message={form.errors.crypto_network}
                                    />
                                </div>
                            </>
                        )}
                        <div className="sm:col-span-2">
                            <Button type="submit" disabled={form.processing}>
                                {submitLabel ?? t('Send for approval')}
                            </Button>
                        </div>
                    </form>
                )}
            </CardContent>
        </Card>
    );
}
