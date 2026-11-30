import { Head, useForm } from '@inertiajs/react';
import { Copy, KeyRound, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import type { EntityOption } from '@/components/admin/assignments-editor';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDateTime } from '@/lib/format';
import integrationsRoutes from '@/routes/admin/integrations';

type Ability = { value: string; label: string; allEntities: boolean };

type Integration = {
    id: number;
    name: string;
    abilities: string[];
    entityIds: number[] | null;
    entities: string[] | null;
    createdBy: string | null;
    createdAt: string | null;
    revokedAt: string | null;
    lastUsedAt: string | null;
    expiresAt: string | null;
};

type Props = {
    integrations: Integration[];
    abilities: Ability[];
    entities: EntityOption[];
    apiUrl: string;
    plainToken: { id: number; token: string } | null;
};

const EXPIRY = [30, 90, 365, 730];

export default function Integrations({
    integrations,
    abilities,
    entities,
    apiUrl,
    plainToken,
}: Props) {
    const { t, locale } = useTrans();
    const tokenFor = plainToken
        ? integrations.find((i) => i.id === plainToken.id)
        : undefined;

    return (
        <>
            <Head title={t('Integrations')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Integrations')}
                    description={t(
                        'Tokens for external services (banks, payment providers, scripts) that send data to the REST API. Each acts as itself, limited to the entities and actions you choose.',
                    )}
                    actions={
                        <IntegrationDialog
                            abilities={abilities}
                            entities={entities}
                        />
                    }
                />

                <div className="rounded-md border p-3 text-sm">
                    <div className="text-muted-foreground">
                        {t('API address')}
                    </div>
                    <code className="break-all">{apiUrl}</code>
                    <div className="mt-1 text-xs text-muted-foreground">
                        {t(
                            'Send the token as "Authorization: Bearer <token>". Endpoints and examples: docs/api.md.',
                        )}
                    </div>
                </div>

                {plainToken && (
                    <Alert>
                        <AlertDescription className="space-y-2">
                            <p>
                                {t(
                                    'Token for :name. Copy it now: it is shown only once.',
                                    { name: tokenFor?.name ?? '' },
                                )}
                            </p>
                            <div className="flex items-center gap-2">
                                <code className="rounded bg-muted px-2 py-1 text-xs break-all">
                                    {plainToken.token}
                                </code>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="outline"
                                    aria-label={t('Copy')}
                                    onClick={() =>
                                        void navigator.clipboard.writeText(
                                            plainToken.token,
                                        )
                                    }
                                >
                                    <Copy />
                                </Button>
                            </div>
                        </AlertDescription>
                    </Alert>
                )}

                <ul className="divide-y surface text-sm">
                    {integrations.length === 0 && (
                        <li className="p-6 text-center text-muted-foreground">
                            {t(
                                'No integrations yet. Create one for each service that sends data.',
                            )}
                        </li>
                    )}
                    {integrations.map((i) => (
                        <li
                            key={i.id}
                            className="flex flex-wrap items-start justify-between gap-3 p-4"
                        >
                            <div className="min-w-0 space-y-1">
                                <div className="flex items-center gap-2">
                                    <span className="font-medium">
                                        {i.name}
                                    </span>
                                    {i.revokedAt && (
                                        <Badge variant="secondary">
                                            {t('Revoked')}
                                        </Badge>
                                    )}
                                </div>
                                <div className="flex flex-wrap gap-1">
                                    {i.abilities.map((a) => (
                                        <Badge key={a} variant="outline">
                                            {abilities.find(
                                                (x) => x.value === a,
                                            )?.label ?? a}
                                        </Badge>
                                    ))}
                                </div>
                                <div className="text-xs text-muted-foreground">
                                    {i.entities
                                        ? i.entities.join(', ')
                                        : t('All entities')}
                                    {' · '}
                                    {i.lastUsedAt
                                        ? t('Last used :date', {
                                              date: formatDateTime(
                                                  i.lastUsedAt,
                                                  locale,
                                              ),
                                          })
                                        : t('Never used')}
                                    {!i.revokedAt &&
                                        i.expiresAt &&
                                        ` · ${t('expires :date', { date: formatDateTime(i.expiresAt, locale) })}`}
                                    {i.createdBy &&
                                        ` · ${t('set up by :name', { name: i.createdBy })}`}
                                </div>
                            </div>
                            {!i.revokedAt && (
                                <div className="flex items-center gap-1">
                                    <IntegrationDialog
                                        integration={i}
                                        abilities={abilities}
                                        entities={entities}
                                    />
                                    <RotateDialog integration={i} />
                                    <ConfirmButton
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t('Revoke')}
                                        title={t('Revoke :name?', {
                                            name: i.name,
                                        })}
                                        description={t(
                                            'Its token stops working at once. What it already sent stays.',
                                        )}
                                        confirmLabel={t('Revoke')}
                                        onConfirm={() =>
                                            action.delete(
                                                integrationsRoutes.destroy.url(
                                                    i.id,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2 />
                                    </ConfirmButton>
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            </div>
        </>
    );
}

function IntegrationDialog({
    integration,
    abilities,
    entities,
}: {
    integration?: Integration;
    abilities: Ability[];
    entities: EntityOption[];
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({
        name: integration?.name ?? '',
        abilities: integration?.abilities ?? ([] as string[]),
        all_entities: integration ? integration.entityIds === null : true,
        entity_ids: integration?.entityIds ?? ([] as number[]),
        expires_in_days: '365',
    });
    const needsAll = form.data.abilities.some(
        (a) => abilities.find((x) => x.value === a)?.allEntities,
    );

    const toggle = <T,>(list: T[], value: T, on: boolean): T[] =>
        on ? [...list, value] : list.filter((x) => x !== value);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            all_entities: d.all_entities || needsAll,
        }));
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                setOpen(false);
                if (!integration) {
                    form.reset();
                }
            },
        };
        if (integration) {
            form.put(integrationsRoutes.update.url(integration.id), options);
        } else {
            form.post(integrationsRoutes.store.url(), options);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                {integration ? (
                    <Button
                        variant="ghost"
                        size="icon"
                        aria-label={t('Edit integration')}
                    >
                        <Pencil />
                    </Button>
                ) : (
                    <Button>
                        <Plus />
                        {t('New integration')}
                    </Button>
                )}
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {integration
                                ? t('Edit integration')
                                : t('New integration')}
                        </DialogTitle>
                        <DialogDescription>
                            {integration
                                ? t(
                                      'Changes apply from its next request; the token stays the same.',
                                  )
                                : t(
                                      'It acts as itself, not as you, and can only get access you have.',
                                  )}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor="integration-name">{t('Name')}</Label>
                        <Input
                            id="integration-name"
                            value={form.data.name}
                            placeholder="Stripe payouts"
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            required
                        />
                        <InputError message={form.errors.name} />
                    </div>

                    <fieldset className="grid gap-2">
                        <legend className="mb-2 text-sm font-medium">
                            {t('What it may do')}
                        </legend>
                        {abilities.map((a) => (
                            <label
                                key={a.value}
                                className="flex items-start gap-2 text-sm"
                            >
                                <Checkbox
                                    className="mt-0.5"
                                    checked={form.data.abilities.includes(
                                        a.value,
                                    )}
                                    onCheckedChange={(on) =>
                                        form.setData(
                                            'abilities',
                                            toggle(
                                                form.data.abilities,
                                                a.value,
                                                on === true,
                                            ),
                                        )
                                    }
                                />
                                <span>{a.label}</span>
                            </label>
                        ))}
                        <InputError message={form.errors.abilities} />
                    </fieldset>

                    <fieldset className="grid gap-2">
                        <legend className="mb-2 text-sm font-medium">
                            {t('Entities')}
                        </legend>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={form.data.all_entities || needsAll}
                                disabled={needsAll}
                                onCheckedChange={(on) =>
                                    form.setData('all_entities', on === true)
                                }
                            />
                            <span>{t('All entities')}</span>
                        </label>
                        {needsAll && (
                            <p className="text-xs text-muted-foreground">
                                {t(
                                    'Exchange rates apply to the whole holding: choose all entities.',
                                )}
                            </p>
                        )}
                        {!form.data.all_entities && !needsAll && (
                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                {entities.map((e) => (
                                    <label
                                        key={e.id}
                                        className="flex items-center gap-2 text-sm"
                                    >
                                        <Checkbox
                                            checked={form.data.entity_ids.includes(
                                                e.id,
                                            )}
                                            onCheckedChange={(on) =>
                                                form.setData(
                                                    'entity_ids',
                                                    toggle(
                                                        form.data.entity_ids,
                                                        e.id,
                                                        on === true,
                                                    ),
                                                )
                                            }
                                        />
                                        <span>{e.code}</span>
                                    </label>
                                ))}
                            </div>
                        )}
                        <InputError message={form.errors.entity_ids} />
                    </fieldset>

                    {!integration && (
                        <div className="grid gap-2">
                            <Label htmlFor="integration-exp">
                                {t('Token expires')}
                            </Label>
                            <NativeSelect
                                id="integration-exp"
                                value={form.data.expires_in_days}
                                onChange={(e) =>
                                    form.setData(
                                        'expires_in_days',
                                        e.target.value,
                                    )
                                }
                            >
                                {EXPIRY.map((d) => (
                                    <option key={d} value={d}>
                                        {t(':n days', { n: d })}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                    )}

                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {integration ? t('Save') : t('Create integration')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RotateDialog({ integration }: { integration: Integration }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({ expires_in_days: '365' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(integrationsRoutes.rotate.url(integration.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="ghost" size="icon" aria-label={t('New token')}>
                    <KeyRound />
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {t('New token for :name', {
                                name: integration.name,
                            })}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'The current token stops working at once. Update the service with the new one.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor={`rotate-exp-${integration.id}`}>
                            {t('Token expires')}
                        </Label>
                        <NativeSelect
                            id={`rotate-exp-${integration.id}`}
                            value={form.data.expires_in_days}
                            onChange={(e) =>
                                form.setData('expires_in_days', e.target.value)
                            }
                        >
                            {EXPIRY.map((d) => (
                                <option key={d} value={d}>
                                    {t(':n days', { n: d })}
                                </option>
                            ))}
                        </NativeSelect>
                    </div>
                    <DialogFooter>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing}
                        >
                            {t('Issue new token')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

Integrations.layout = {
    breadcrumbs: [{ title: 'Integrations', href: integrationsRoutes.index() }],
};
