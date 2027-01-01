import { Head, Link, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import type { FormEvent } from 'react';
import {
    AssignmentsEditor,
    type Assignment,
    type EntityOption,
    type RoleOption,
} from '@/components/admin/assignments-editor';
import { PasswordLinkCard } from '@/components/admin/password-link-card';
import { PageHeader } from '@/components/admin/page-header';
import { RoleBadge } from '@/components/admin/role-badge';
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
import { formatDateTime } from '@/lib/format';
import users from '@/routes/admin/users';

type EditableUser = {
    id: number;
    name: string;
    email: string;
    locale: string;
    isActive: boolean;
    ssoLinked: boolean;
    hasPassword: boolean;
    lastLoginAt: string | null;
    assignments: Assignment[];
    ssoAssignments: { role: string; entity: string | null; source: string }[];
};

type Props = {
    user: EditableUser | null;
    roles: RoleOption[];
    entities: EntityOption[];
    locales: Record<string, string>;
    canSendPasswordLink: boolean;
    /** False when a non-owner opens an owner's account. */
    canEdit: boolean;
};

export default function UserForm({
    user,
    roles,
    entities,
    locales,
    canSendPasswordLink,
    canEdit,
}: Props) {
    const { t, locale } = useTrans();
    const form = useForm({
        name: user?.name ?? '',
        email: user?.email ?? '',
        locale: user?.locale ?? locale,
        is_active: user?.isActive ?? true,
        send_password_link: false,
        assignments: user?.assignments ?? ([] as Assignment[]),
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (user) {
            form.put(users.update(user.id).url, { preserveScroll: true });
        } else {
            form.post(users.store().url);
        }
    };

    const title = user ? user.name : t('Add user');

    // The server reports row errors as `assignments.0.role_id` etc.
    const assignmentErrors = Object.entries(form.errors)
        .filter(
            ([key]) => key === 'assignments' || key.startsWith('assignments.'),
        )
        .map(([, message]) => message);

    return (
        <>
            <Head title={title} />
            <form
                onSubmit={submit}
                className="flex max-w-3xl flex-col gap-6 p-4"
            >
                <PageHeader
                    title={title}
                    description={
                        user
                            ? t('Last login: :date', {
                                  date: formatDateTime(
                                      user.lastLoginAt,
                                      locale,
                                  ),
                              })
                            : t(
                                  'Users signing in with SSO are created automatically; add someone here to grant access in advance.',
                              )
                    }
                    actions={
                        user &&
                        canSendPasswordLink &&
                        canEdit && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() =>
                                    action.post(
                                        users.passwordLink(user.id).url,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {user.hasPassword
                                    ? t('Send password reset link')
                                    : t('Send password setup link')}
                            </Button>
                        )
                    }
                />
                <PasswordLinkCard />

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Profile')}</CardTitle>
                        {user?.ssoLinked && (
                            <CardDescription>
                                {t(
                                    'Linked to Authentik: name and email are refreshed from the identity provider at each sign-in.',
                                )}
                            </CardDescription>
                        )}
                    </CardHeader>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="name">{t('Name')}</Label>
                            <Input
                                id="name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                                required
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="email">{t('Email address')}</Label>
                            <Input
                                id="email"
                                type="email"
                                value={form.data.email}
                                onChange={(e) =>
                                    form.setData('email', e.target.value)
                                }
                                required
                            />
                            <InputError message={form.errors.email} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="locale">{t('Language')}</Label>
                            <NativeSelect
                                id="locale"
                                value={form.data.locale}
                                onChange={(e) =>
                                    form.setData('locale', e.target.value)
                                }
                            >
                                {Object.entries(locales).map(
                                    ([code, label]) => (
                                        <option key={code} value={code}>
                                            {label}
                                        </option>
                                    ),
                                )}
                            </NativeSelect>
                        </div>
                        <div className="flex flex-col justify-end gap-3 pb-2">
                            <div className="flex items-center gap-3">
                                <Checkbox
                                    id="is_active"
                                    checked={form.data.is_active}
                                    onCheckedChange={(v) =>
                                        form.setData('is_active', v === true)
                                    }
                                />
                                <Label htmlFor="is_active">
                                    {t('Can sign in')}
                                </Label>
                            </div>
                            <InputError message={form.errors.is_active} />
                            {!user && canSendPasswordLink && (
                                <div className="flex items-center gap-3">
                                    <Checkbox
                                        id="send_password_link"
                                        checked={form.data.send_password_link}
                                        onCheckedChange={(v) =>
                                            form.setData(
                                                'send_password_link',
                                                v === true,
                                            )
                                        }
                                    />
                                    <Label htmlFor="send_password_link">
                                        {t('Email a link to set a password')}
                                    </Label>
                                </div>
                            )}
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Roles')}</CardTitle>
                        <CardDescription>
                            {t(
                                'A role for "All entities" applies everywhere; otherwise only within the chosen entity.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <AssignmentsEditor
                            value={form.data.assignments}
                            onChange={(v) => form.setData('assignments', v)}
                            roles={roles}
                            entities={entities}
                        />
                        {assignmentErrors.map((message, i) => (
                            <InputError key={i} message={message} />
                        ))}

                        {user && user.ssoAssignments.length > 0 && (
                            <div className="space-y-2 border-t pt-4">
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'From Authentik groups (managed in SSO mappings):',
                                    )}
                                </p>
                                <div className="flex flex-wrap gap-1">
                                    {user.ssoAssignments.map((r, i) => (
                                        <RoleBadge key={i} {...r} />
                                    ))}
                                </div>
                            </div>
                        )}
                    </CardContent>
                </Card>

                {!canEdit && (
                    <p className="text-sm text-muted-foreground">
                        {t('Only an owner can change an owner account.')}
                    </p>
                )}

                <div className="flex gap-2">
                    <Button
                        type="submit"
                        disabled={form.processing || !canEdit}
                    >
                        {form.processing && <Spinner />}
                        {user ? t('Save') : t('Create user')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={users.index()}>{t('Cancel')}</Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

UserForm.layout = {
    breadcrumbs: [{ title: 'Users', href: users.index() }],
};
