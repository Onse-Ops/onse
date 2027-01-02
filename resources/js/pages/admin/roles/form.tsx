import { Head, Link, useForm, usePage, router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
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
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import roles from '@/routes/admin/roles';

type CatalogueGroup = {
    group: string;
    label: string;
    permissions: { value: string; label: string; globalOnly: boolean }[];
};

type EditableRole = {
    id: number;
    name: string;
    label: string;
    description: string | null;
    isSystem: boolean;
    isOwner: boolean;
    permissions: string[];
    /** Modules that are off and whose permissions it still holds. */
    hiddenModules: string[];
};

export default function RoleForm({
    role,
    catalogue,
}: {
    role: EditableRole | null;
    catalogue: CatalogueGroup[];
}) {
    const { t } = useTrans();
    const pageErrors = usePage().props.errors as Record<string, string>;
    const form = useForm({
        name: role?.name ?? '',
        label: role?.label ?? '',
        description: role?.description ?? '',
        permissions: role?.permissions ?? ([] as string[]),
    });

    const toggle = (permission: string, on: boolean) => {
        form.setData(
            'permissions',
            on
                ? [...form.data.permissions, permission]
                : form.data.permissions.filter((p) => p !== permission),
        );
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (role) {
            form.put(roles.update(role.id).url, { preserveScroll: true });
        } else {
            form.post(roles.store().url);
        }
    };

    const title = role ? role.label : t('Add role');

    return (
        <>
            <Head title={title} />
            <form
                onSubmit={submit}
                className="flex max-w-4xl flex-col gap-6 p-4"
            >
                <PageHeader
                    title={title}
                    actions={
                        role &&
                        !role.isSystem && (
                            <ConfirmButton
                                title={t('Delete this role?')}
                                description={t(
                                    'This cannot be undone. Only unused roles can be deleted.',
                                )}
                                confirmLabel={t('Delete role')}
                                onConfirm={() =>
                                    router.delete(roles.destroy(role.id).url)
                                }
                            >
                                {t('Delete role')}
                            </ConfirmButton>
                        )
                    }
                />
                <InputError message={pageErrors.role} />

                <Card>
                    <CardContent className="grid gap-4 pt-6 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="label">{t('Name')}</Label>
                            <Input
                                id="label"
                                value={form.data.label}
                                onChange={(e) =>
                                    form.setData('label', e.target.value)
                                }
                                required
                            />
                            <InputError message={form.errors.label} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="name">{t('Key')}</Label>
                            <Input
                                id="name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                disabled={!!role}
                                placeholder="e.g. treasury"
                                className="font-mono"
                                required
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="description">
                                {t('Description')}
                            </Label>
                            <Textarea
                                id="description"
                                value={form.data.description}
                                onChange={(e) =>
                                    form.setData('description', e.target.value)
                                }
                                rows={2}
                            />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Permissions')}</CardTitle>
                        <CardDescription>
                            {t(
                                'Marked "global only" permissions apply only when the role is granted for all entities.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {role?.isOwner ? (
                            <Alert>
                                <AlertDescription>
                                    {t(
                                        'The owner role always has every permission.',
                                    )}
                                </AlertDescription>
                            </Alert>
                        ) : (
                            <div className="grid gap-6 sm:grid-cols-2">
                                {role && role.hiddenModules.length > 0 && (
                                    <Alert className="sm:col-span-2">
                                        <AlertDescription>
                                            {t(
                                                'This role also has permissions in modules that are turned off: :modules. They work again when the module is on.',
                                                {
                                                    modules:
                                                        role.hiddenModules.join(
                                                            ', ',
                                                        ),
                                                },
                                            )}
                                        </AlertDescription>
                                    </Alert>
                                )}
                                {catalogue.map((group) => (
                                    <fieldset
                                        key={group.group}
                                        className="min-w-0 space-y-2"
                                    >
                                        <legend className="mb-1 text-sm font-medium">
                                            {group.label}
                                        </legend>
                                        {group.permissions.map((p) => (
                                            <div
                                                key={p.value}
                                                className="flex items-center gap-3 pointer-coarse:min-h-11"
                                            >
                                                <Checkbox
                                                    id={p.value}
                                                    checked={form.data.permissions.includes(
                                                        p.value,
                                                    )}
                                                    onCheckedChange={(v) =>
                                                        toggle(
                                                            p.value,
                                                            v === true,
                                                        )
                                                    }
                                                />
                                                <Label
                                                    htmlFor={p.value}
                                                    className="font-normal pointer-coarse:py-3.5"
                                                >
                                                    {p.label}
                                                </Label>
                                                {p.globalOnly && (
                                                    <Badge variant="outline">
                                                        {t('global only')}
                                                    </Badge>
                                                )}
                                            </div>
                                        ))}
                                    </fieldset>
                                ))}
                                <InputError
                                    className="sm:col-span-2"
                                    message={form.errors.permissions}
                                />
                            </div>
                        )}
                    </CardContent>
                </Card>

                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {role ? t('Save') : t('Create role')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={roles.index()}>{t('Cancel')}</Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

RoleForm.layout = {
    breadcrumbs: [{ title: 'Roles', href: roles.index() }],
};
