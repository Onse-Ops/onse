import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import wallets from '@/routes/finance/wallets';
import { Combobox } from '@/components/ui/combobox';

type Chain = {
    key: string;
    name: string;
    family: string;
    native: string;
    tokens: string[];
};

type Props = {
    wallet: {
        id: number;
        entityId: number;
        chain: string;
        address: string;
        label: string;
        custodian: string;
        syncFrom: string;
        isActive: boolean;
        tokens: string[];
    } | null;
    defaults: { entityId: number | null; syncFrom: string };
    entities: { id: number; code: string; name: string }[];
    chains: Chain[];
    /** Edit only: why the wallet can't change entity, or null when it can. */
    moveBlocker?: string | null;
};

export default function WalletForm({
    wallet,
    defaults,
    entities,
    chains,
    moveBlocker,
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        entity_id: String(
            wallet?.entityId ?? defaults.entityId ?? entities[0]?.id ?? '',
        ),
        chain: wallet?.chain ?? chains[0]?.key ?? 'tron',
        address: wallet?.address ?? '',
        label: wallet?.label ?? '',
        custodian: wallet?.custodian ?? 'self',
        sync_from: wallet?.syncFrom ?? defaults.syncFrom,
        is_active: wallet?.isActive ?? true,
        tokens:
            wallet?.tokens.filter((tk) => tk !== 'native') ??
            chains[0]?.tokens ??
            [],
    });
    const chain = chains.find((c) => c.key === form.data.chain);
    const locked = !!wallet;
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (wallet) {
            form.put(wallets.update.url(wallet.id));
        } else {
            form.post(wallets.store.url());
        }
    };

    return (
        <>
            <Head title={wallet ? wallet.label : t('Add wallet')} />
            <form
                onSubmit={submit}
                className="flex max-w-3xl flex-col gap-6 p-4"
            >
                <PageHeader
                    title={wallet ? wallet.label : t('Add wallet')}
                    description={t(
                        'Read-only: only the public address is stored. Never enter a private key or seed phrase.',
                    )}
                />

                <Card>
                    <CardContent className="grid gap-4 pt-6 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="entity_id">{t('Entity')}</Label>
                            <Combobox
                                id="entity_id"
                                value={
                                    form.data.entity_id == null
                                        ? ''
                                        : String(form.data.entity_id)
                                }
                                disabled={locked}
                                onChange={(v) => form.setData('entity_id', v)}
                                options={entities.map((e) => ({
                                    value: String(e.id),
                                    label: e.name,
                                    hint: e.code,
                                }))}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="chain">{t('Network')}</Label>
                            <NativeSelect
                                id="chain"
                                value={form.data.chain}
                                disabled={locked}
                                onChange={(e) => {
                                    const next = chains.find(
                                        (c) => c.key === e.target.value,
                                    );
                                    form.setData((d) => ({
                                        ...d,
                                        chain: e.target.value,
                                        tokens: next?.tokens ?? [],
                                    }));
                                }}
                            >
                                {chains.map((c) => (
                                    <option key={c.key} value={c.key}>
                                        {c.name}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="address">{t('Address')}</Label>
                            <Input
                                id="address"
                                className="font-mono"
                                value={form.data.address}
                                disabled={locked}
                                onChange={(e) =>
                                    form.setData('address', e.target.value)
                                }
                                placeholder={
                                    chain?.family === 'tron' ? 'T…' : '0x…'
                                }
                                autoComplete="off"
                                spellCheck={false}
                                required
                            />
                            <InputError message={errors.address} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="label">{t('Name')}</Label>
                            <Input
                                id="label"
                                value={form.data.label}
                                onChange={(e) =>
                                    form.setData('label', e.target.value)
                                }
                                required
                                placeholder={t('e.g. Treasury')}
                            />
                            <InputError message={errors.label} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="custodian">{t('Custody')}</Label>
                            <NativeSelect
                                id="custodian"
                                value={form.data.custodian}
                                onChange={(e) =>
                                    form.setData('custodian', e.target.value)
                                }
                            >
                                <option value="self">
                                    {t('Self-custody')}
                                </option>
                                <option value="exchange">
                                    {t('Exchange deposit address')}
                                </option>
                                <option value="multisig">
                                    {t('Multisig')}
                                </option>
                            </NativeSelect>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="sync_from">
                                {t('Import transfers from')}
                            </Label>
                            <Input
                                id="sync_from"
                                type="date"
                                value={form.data.sync_from}
                                max={wallet?.syncFrom}
                                onChange={(e) =>
                                    form.setData('sync_from', e.target.value)
                                }
                            />
                            <p className="text-xs text-pretty text-muted-foreground">
                                {wallet
                                    ? t(
                                          'Move it earlier to import older history on the next sync. Transfers already imported are not duplicated.',
                                      )
                                    : t(
                                          'Earlier funds can be booked as an opening balance after the first sync.',
                                      )}
                            </p>
                            <InputError message={errors.sync_from} />
                        </div>
                        {wallet && (
                            <label className="flex items-center gap-2 self-end pb-2 text-sm">
                                <Checkbox
                                    checked={form.data.is_active}
                                    onCheckedChange={(v) =>
                                        form.setData('is_active', v === true)
                                    }
                                />
                                {t('Sync automatically')}
                            </label>
                        )}
                    </CardContent>
                </Card>

                {chain && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Assets to track')}</CardTitle>
                            <CardDescription>
                                {t(
                                    ':native is always tracked: network fees are paid in it. Each asset gets its own money account.',
                                    { native: chain.native },
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="flex flex-wrap gap-4">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox checked disabled />
                                {chain.native}
                            </label>
                            {chain.tokens.map((tk) => (
                                <label
                                    key={tk}
                                    className="flex items-center gap-2 text-sm"
                                >
                                    <Checkbox
                                        checked={form.data.tokens.includes(tk)}
                                        disabled={
                                            locked && wallet.tokens.includes(tk)
                                        }
                                        onCheckedChange={(v) =>
                                            form.setData(
                                                'tokens',
                                                v === true
                                                    ? [...form.data.tokens, tk]
                                                    : form.data.tokens.filter(
                                                          (x) => x !== tk,
                                                      ),
                                            )
                                        }
                                    />
                                    {tk}
                                </label>
                            ))}
                        </CardContent>
                    </Card>
                )}

                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {wallet ? t('Save') : t('Add wallet')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={wallets.index()}>{t('Cancel')}</Link>
                    </Button>
                </div>
            </form>
            {wallet && (
                <MoveWallet
                    wallet={wallet}
                    entities={entities}
                    blocker={moveBlocker ?? null}
                />
            )}
        </>
    );
}

/** Fix a wallet added under the wrong entity, before anything is booked. */
function MoveWallet({
    wallet,
    entities,
    blocker,
}: {
    wallet: { id: number; entityId: number; label: string };
    entities: Props['entities'];
    blocker: string | null;
}) {
    const { t } = useTrans();
    const form = useForm({ entity_id: '' });
    const targets = entities.filter((e) => e.id !== wallet.entityId);
    const target = targets.find((e) => String(e.id) === form.data.entity_id);

    if (targets.length === 0) {
        return null;
    }

    return (
        <div className="flex max-w-3xl flex-col gap-3 px-4 pb-6">
            <Card>
                <CardContent className="grid gap-4 pt-6">
                    <div className="grid gap-1">
                        <h2 className="font-medium">
                            {t('Move to another entity')}
                        </h2>
                        <p className="text-sm text-pretty text-muted-foreground">
                            {t(
                                'For a wallet added under the wrong entity. Its imported transfers move with it; this works only while nothing of it is booked.',
                            )}
                        </p>
                    </div>
                    {blocker ? (
                        <p className="text-sm text-muted-foreground">
                            {blocker}
                        </p>
                    ) : (
                        <div className="flex flex-wrap items-end gap-2">
                            <div className="grid min-w-64 flex-1 gap-2">
                                <Label htmlFor="move_entity_id">
                                    {t('New entity')}
                                </Label>
                                <Combobox
                                    id="move_entity_id"
                                    value={form.data.entity_id}
                                    onChange={(v) =>
                                        form.setData('entity_id', v)
                                    }
                                    options={targets.map((e) => ({
                                        value: String(e.id),
                                        label: e.name,
                                        hint: e.code,
                                    }))}
                                />
                            </div>
                            <ConfirmButton
                                variant="outline"
                                tone="positive"
                                title={t('Move :wallet to :entity?', {
                                    wallet: wallet.label,
                                    entity: target?.name ?? '',
                                })}
                                description={t(
                                    'The wallet, its asset accounts and its imported transfers move to the new entity.',
                                )}
                                confirmLabel={t('Move wallet')}
                                onConfirm={() =>
                                    form.post(wallets.move.url(wallet.id))
                                }
                            >
                                {t('Move wallet')}
                            </ConfirmButton>
                        </div>
                    )}
                    <InputError message={form.errors.entity_id} />
                </CardContent>
            </Card>
        </div>
    );
}

WalletForm.layout = {
    breadcrumbs: [{ title: 'Crypto wallets', href: wallets.index() }],
};
