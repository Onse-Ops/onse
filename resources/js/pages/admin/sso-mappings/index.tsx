import { Head, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import type {
    EntityOption,
    RoleOption,
} from '@/components/admin/assignments-editor';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import ssoMappings from '@/routes/admin/sso-mappings';

type Props = {
    mappings: {
        id: number;
        group: string;
        role: string;
        entity: string | null;
    }[];
    roles: RoleOption[];
    entities: EntityOption[];
    sso: { enabled: boolean; groupSync: boolean; callbackUrl: string };
};

export default function SsoMappings({ mappings, roles, entities, sso }: Props) {
    const { t } = useTrans();
    const form = useForm({
        group: '',
        role_id: roles.find((r) => !r.isOwner)?.id ?? roles[0]?.id ?? 0,
        entity_id: null as number | null,
    });
    const selectedRole = roles.find((r) => r.id === form.data.role_id);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(ssoMappings.store().url, {
            preserveScroll: true,
            onSuccess: () => form.reset('group'),
        });
    };

    return (
        <>
            <Head title={t('SSO mappings')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('SSO mappings')}
                    description={t(
                        'Authentik groups that grant roles. Users get the mapped roles at each SSO sign-in, and lose them when removed from the group.',
                    )}
                />

                {!sso.enabled && (
                    <Alert>
                        <AlertDescription>
                            {t(
                                'Authentik sign-in is off. Set AUTHENTIK_ENABLED and the client credentials to turn it on.',
                            )}
                        </AlertDescription>
                    </Alert>
                )}
                {sso.enabled && !sso.groupSync && (
                    <Alert>
                        <AlertDescription>
                            {t(
                                'Group sync is off (AUTHENTIK_GROUP_SYNC=false): these mappings are not applied.',
                            )}
                        </AlertDescription>
                    </Alert>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Add mapping')}</CardTitle>
                        <CardDescription className="wrap-anywhere">
                            {t(
                                'Redirect URI for the Authentik provider: :url',
                                {
                                    url: sso.callbackUrl,
                                },
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <form
                            onSubmit={submit}
                            className="grid items-end gap-3 sm:grid-cols-[1fr_1fr_1fr_auto]"
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="group">
                                    {t('Authentik group')}
                                </Label>
                                <Input
                                    id="group"
                                    value={form.data.group}
                                    onChange={(e) =>
                                        form.setData('group', e.target.value)
                                    }
                                    placeholder="onse-finance"
                                    required
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="role_id">{t('Role')}</Label>
                                <NativeSelect
                                    id="role_id"
                                    value={form.data.role_id}
                                    onChange={(e) => {
                                        const role = roles.find(
                                            (r) =>
                                                r.id === Number(e.target.value),
                                        );
                                        form.setData((data) => ({
                                            ...data,
                                            role_id: Number(e.target.value),
                                            entity_id: role?.isOwner
                                                ? null
                                                : data.entity_id,
                                        }));
                                    }}
                                >
                                    {roles.map((r) => (
                                        <option key={r.id} value={r.id}>
                                            {r.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="entity_id">{t('Scope')}</Label>
                                <NativeSelect
                                    id="entity_id"
                                    value={form.data.entity_id ?? ''}
                                    disabled={selectedRole?.isOwner}
                                    onChange={(e) =>
                                        form.setData(
                                            'entity_id',
                                            e.target.value
                                                ? Number(e.target.value)
                                                : null,
                                        )
                                    }
                                >
                                    <option value="">
                                        {t('All entities')}
                                    </option>
                                    {entities.map((entity) => (
                                        <option
                                            key={entity.id}
                                            value={entity.id}
                                        >
                                            {entity.code}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                            <Button type="submit" disabled={form.processing}>
                                {t('Add')}
                            </Button>
                        </form>
                        <InputError
                            className="mt-2"
                            message={
                                form.errors.group ??
                                form.errors.role_id ??
                                form.errors.entity_id
                            }
                        />
                    </CardContent>
                </Card>

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Authentik group')}</TableHead>
                                <TableHead>{t('Role')}</TableHead>
                                <TableHead>{t('Scope')}</TableHead>
                                <TableHead className="w-12" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {mappings.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No mappings yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {mappings.map((m) => (
                                <TableRow key={m.id}>
                                    <TableCell className="font-mono">
                                        {m.group}
                                    </TableCell>
                                    <TableCell>{m.role}</TableCell>
                                    <TableCell>
                                        {m.entity ?? t('All entities')}
                                    </TableCell>
                                    <TableCell>
                                        <ConfirmButton
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Remove mapping')}
                                            title={t('Remove this mapping?')}
                                            description={t(
                                                'Users keep the role until their next SSO sign-in.',
                                            )}
                                            confirmLabel={t('Remove')}
                                            onConfirm={() =>
                                                action.delete(
                                                    ssoMappings.destroy(m.id)
                                                        .url,
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            <Trash2 />
                                        </ConfirmButton>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>
        </>
    );
}

SsoMappings.layout = {
    breadcrumbs: [{ title: 'SSO mappings', href: ssoMappings.index() }],
};
