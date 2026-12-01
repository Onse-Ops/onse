import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { CountrySelect } from '@/components/country-select';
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
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { todayLocal } from '@/lib/intl';
import persons from '@/routes/persons';

type EditablePerson = {
    id: number;
    legal_name: string;
    preferred_name: string | null;
    email: string | null;
    phone: string | null;
    citizenship: string | null;
    tax_residency: string | null;
    emergency_contact: string | null;
    date_of_birth: string | null;
    tax_id: string | null;
    address: string | null;
    notes: string | null;
    user_id: number | null;
};

type Props = {
    person: EditablePerson | null;
    countries: string[];
    canLinkUser: boolean;
    users: { id: number; name: string; email: string }[];
    requiresEngagement?: boolean;
    engagementEntities?: { id: number; code: string; name: string }[];
    engagementTypes?: { value: string; label: string }[];
};

type TextField =
    | 'legal_name'
    | 'preferred_name'
    | 'email'
    | 'phone'
    | 'date_of_birth'
    | 'tax_id';

export default function PersonForm({
    person,
    countries,
    canLinkUser,
    users,
    requiresEngagement = false,
    engagementEntities = [],
    engagementTypes = [],
}: Props) {
    const { t } = useTrans();
    const form = useForm({
        legal_name: person?.legal_name ?? '',
        preferred_name: person?.preferred_name ?? '',
        email: person?.email ?? '',
        phone: person?.phone ?? '',
        citizenship: person?.citizenship ?? '',
        tax_residency: person?.tax_residency ?? '',
        emergency_contact: person?.emergency_contact ?? '',
        date_of_birth: person?.date_of_birth ?? '',
        tax_id: person?.tax_id ?? '',
        address: person?.address ?? '',
        notes: person?.notes ?? '',
        user_id: person?.user_id ? String(person.user_id) : '',
        engagement: {
            entity_id: String(engagementEntities[0]?.id ?? ''),
            type: 'employment',
            title: '',
            start_date: todayLocal(),
        },
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => {
            const { user_id, engagement, ...rest } = data;
            // The engagement section is only shown (and sent) when required.
            const payload =
                !person && requiresEngagement ? { ...rest, engagement } : rest;
            return canLinkUser
                ? { ...payload, user_id: user_id ? Number(user_id) : null }
                : payload;
        });
        if (person) {
            form.put(persons.update.url(person.id));
        } else {
            form.post(persons.store.url());
        }
    };

    const field = (
        name: TextField,
        label: string,
        props: React.ComponentProps<typeof Input> = {},
    ) => (
        <div className="grid gap-2">
            <Label htmlFor={name}>{label}</Label>
            <Input
                id={name}
                value={form.data[name]}
                onChange={(e) => form.setData(name, e.target.value)}
                {...props}
            />
            <InputError message={form.errors[name]} />
        </div>
    );

    const title = person ? person.legal_name : t('Add person');

    return (
        <>
            <Head title={title} />
            <form
                onSubmit={submit}
                className="flex max-w-3xl flex-col gap-6 p-4"
            >
                <PageHeader title={title} />

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Contact')}</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        {field('legal_name', t('Legal name'), {
                            required: true,
                        })}
                        {field('preferred_name', t('Preferred name'))}
                        {field('email', t('Email address'), { type: 'email' })}
                        {field('phone', t('Phone'), { type: 'tel' })}
                        <div className="grid gap-2">
                            <Label htmlFor="citizenship">
                                {t('Citizenship')}
                            </Label>
                            <CountrySelect
                                id="citizenship"
                                codes={countries}
                                value={form.data.citizenship}
                                onChange={(v) => form.setData('citizenship', v)}
                            />
                            <InputError message={form.errors.citizenship} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="tax_residency">
                                {t('Tax residency')}
                            </Label>
                            <CountrySelect
                                id="tax_residency"
                                codes={countries}
                                value={form.data.tax_residency}
                                onChange={(v) =>
                                    form.setData('tax_residency', v)
                                }
                            />
                            <InputError message={form.errors.tax_residency} />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Personal identifiers')}</CardTitle>
                        <CardDescription>
                            {t(
                                'Encrypted at rest and shown only to people managers.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        {field('date_of_birth', t('Date of birth'), {
                            type: 'date',
                        })}
                        {field('tax_id', t('Tax ID'))}
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="address">{t('Address')}</Label>
                            <Textarea
                                id="address"
                                rows={3}
                                value={form.data.address}
                                onChange={(e) =>
                                    form.setData('address', e.target.value)
                                }
                            />
                            <InputError message={form.errors.address} />
                        </div>
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="emergency_contact">
                                {t('Emergency contact')}
                            </Label>
                            <Textarea
                                id="emergency_contact"
                                rows={2}
                                value={form.data.emergency_contact}
                                onChange={(e) =>
                                    form.setData(
                                        'emergency_contact',
                                        e.target.value,
                                    )
                                }
                            />
                            <InputError
                                message={form.errors.emergency_contact}
                            />
                        </div>
                    </CardContent>
                </Card>

                {!person && requiresEngagement && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Engagement')}</CardTitle>
                            <CardDescription>
                                {t(
                                    'New people start with an engagement in one of your entities.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="eng-entity">
                                    {t('Entity')}
                                </Label>
                                <NativeSelect
                                    id="eng-entity"
                                    value={form.data.engagement.entity_id}
                                    onChange={(e) =>
                                        form.setData('engagement', {
                                            ...form.data.engagement,
                                            entity_id: e.target.value,
                                        })
                                    }
                                >
                                    {engagementEntities.map((en) => (
                                        <option key={en.id} value={en.id}>
                                            {en.code} — {en.name}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="eng-type">{t('Type')}</Label>
                                <NativeSelect
                                    id="eng-type"
                                    value={form.data.engagement.type}
                                    onChange={(e) =>
                                        form.setData('engagement', {
                                            ...form.data.engagement,
                                            type: e.target.value,
                                        })
                                    }
                                >
                                    {engagementTypes.map((ty) => (
                                        <option key={ty.value} value={ty.value}>
                                            {ty.label}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="eng-title">{t('Title')}</Label>
                                <Input
                                    id="eng-title"
                                    value={form.data.engagement.title}
                                    onChange={(e) =>
                                        form.setData('engagement', {
                                            ...form.data.engagement,
                                            title: e.target.value,
                                        })
                                    }
                                    required
                                />
                                <InputError
                                    message={
                                        (form.errors as Record<string, string>)[
                                            'engagement.title'
                                        ]
                                    }
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="eng-start">
                                    {t('Start date')}
                                </Label>
                                <Input
                                    id="eng-start"
                                    type="date"
                                    value={form.data.engagement.start_date}
                                    onChange={(e) =>
                                        form.setData('engagement', {
                                            ...form.data.engagement,
                                            start_date: e.target.value,
                                        })
                                    }
                                    required
                                />
                            </div>
                        </CardContent>
                    </Card>
                )}

                {canLinkUser && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Login')}</CardTitle>
                            <CardDescription>
                                {t(
                                    'Link this person to a user account, e.g. for the employee portal.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <NativeSelect
                                aria-label={t('Login')}
                                value={form.data.user_id}
                                onChange={(e) =>
                                    form.setData('user_id', e.target.value)
                                }
                                className="max-w-md"
                            >
                                <option value="">{t('No login')}</option>
                                {users.map((u) => (
                                    <option key={u.id} value={u.id}>
                                        {u.name} ({u.email})
                                    </option>
                                ))}
                            </NativeSelect>
                            <InputError
                                message={
                                    (form.errors as Record<string, string>)
                                        .user_id
                                }
                            />
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Notes')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Textarea
                            aria-label={t('Notes')}
                            rows={3}
                            value={form.data.notes}
                            onChange={(e) =>
                                form.setData('notes', e.target.value)
                            }
                        />
                    </CardContent>
                </Card>

                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {person ? t('Save') : t('Add person')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link
                            href={
                                person
                                    ? persons.show(person.id)
                                    : persons.index()
                            }
                        >
                            {t('Cancel')}
                        </Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

PersonForm.layout = {
    breadcrumbs: [{ title: 'Directory', href: persons.index() }],
};
