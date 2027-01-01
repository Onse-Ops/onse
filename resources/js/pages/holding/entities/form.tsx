import { Head, Link, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { type FormEvent } from 'react';
import { Trash2 } from 'lucide-react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { CountrySelect } from '@/components/country-select';
import { GroupBadge } from '@/components/group-badge';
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
import { Textarea } from '@/components/ui/textarea';
import { useModules, useRegistrationDetails } from '@/hooks/use-modules';
import { useTrans } from '@/hooks/use-trans';
import { monthName } from '@/lib/intl';
import entities from '@/routes/holding/entities';
import { CurrencyPicker } from '@/components/finance/pickers';
import {
    CustomFieldInput,
    type CustomFieldDefinition,
    type CustomFieldValue,
} from '@/components/holding/custom-fields';

type EditableEntity = {
    id: number;
    code: string;
    name: string;
    legal_name: string | null;
    legal_form: string | null;
    country: string | null;
    functional_currency: string;
    status: string;
    registration_number: string | null;
    tax_id: string | null;
    vat_id: string | null;
    address: string | null;
    incorporation_date: string | null;
    fiscal_year_start_month: number;
    expense_approval_threshold: string;
    website: string | null;
    email: string | null;
    governing_law: string | null;
    dispute_courts: string | null;
    groups: number[];
    logoUrl: string | null;
    custom_fields: Record<string, CustomFieldValue>;
};

type Props = {
    canSetApprovalLimit?: boolean;
    /** Empty, and the viewer manages entities holding-wide. */
    deletable?: boolean;
    entity: EditableEntity | null;
    statuses: { value: string; label: string }[];
    countries: string[];
    currencies: string[];
    groups: { id: number; name: string; color: string }[];
    canEditGroups: boolean;
    customFields: CustomFieldDefinition[];
};

type TextField =
    | 'code'
    | 'name'
    | 'legal_name'
    | 'legal_form'
    | 'registration_number'
    | 'tax_id'
    | 'vat_id'
    | 'incorporation_date'
    | 'website'
    | 'email'
    | 'governing_law'
    | 'dispute_courts';

export default function EntityForm({
    entity,
    statuses,
    countries,
    currencies,
    groups,
    canEditGroups,
    customFields,
    canSetApprovalLimit = false,
    deletable = false,
}: Props) {
    const { t, locale } = useTrans();
    const form = useForm({
        code: entity?.code ?? '',
        name: entity?.name ?? '',
        legal_name: entity?.legal_name ?? '',
        legal_form: entity?.legal_form ?? '',
        country: entity?.country ?? '',
        functional_currency: entity?.functional_currency ?? 'EUR',
        status: entity?.status ?? 'active',
        registration_number: entity?.registration_number ?? '',
        tax_id: entity?.tax_id ?? '',
        vat_id: entity?.vat_id ?? '',
        address: entity?.address ?? '',
        incorporation_date: entity?.incorporation_date ?? '',
        fiscal_year_start_month: entity?.fiscal_year_start_month ?? 1,
        expense_approval_threshold: entity?.expense_approval_threshold ?? '',
        website: entity?.website ?? '',
        email: entity?.email ?? '',
        governing_law: entity?.governing_law ?? '',
        dispute_courts: entity?.dispute_courts ?? '',
        groups: entity?.groups ?? ([] as number[]),
        custom_fields: (entity?.custom_fields ?? {}) as Record<
            string,
            CustomFieldValue
        >,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (entity) {
            form.put(entities.update(entity.id).url);
        } else {
            form.post(entities.store().url);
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

    const on = useModules();
    const details = useRegistrationDetails();
    const title = entity ? entity.name : t('Add entity');

    return (
        <>
            <Head title={title} />
            <form
                onSubmit={submit}
                className="flex max-w-4xl flex-col gap-6 p-4"
            >
                <PageHeader title={title} />

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Identity')}</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        {field('code', t('Code'), {
                            required: true,
                            maxLength: 16,
                            className: 'font-mono uppercase',
                            placeholder: 'HOLD',
                        })}
                        {field('name', t('Name'), { required: true })}
                        {details && field('legal_name', t('Legal name'))}
                        {details &&
                            field('legal_form', t('Legal form'), {
                                placeholder: 'Ltd, Lda, TOV, GmbH…',
                            })}
                        <div className="grid gap-2">
                            <Label htmlFor="country">{t('Jurisdiction')}</Label>
                            <CountrySelect
                                id="country"
                                codes={countries}
                                value={form.data.country}
                                onChange={(v) => form.setData('country', v)}
                            />
                            <InputError message={form.errors.country} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="status">{t('Status')}</Label>
                            <NativeSelect
                                id="status"
                                value={form.data.status}
                                onChange={(e) =>
                                    form.setData('status', e.target.value)
                                }
                            >
                                {statuses.map((s) => (
                                    <option key={s.value} value={s.value}>
                                        {s.label}
                                    </option>
                                ))}
                            </NativeSelect>
                            {form.data.status !== 'active' && (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'Hidden from the entity switcher and from new forms. Its history and reports stay.',
                                    )}
                                </p>
                            )}
                            <InputError message={form.errors.status} />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Registration')}</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        {details && (
                            <>
                                {field(
                                    'registration_number',
                                    t('Registration number'),
                                )}
                                {field(
                                    'incorporation_date',
                                    t('Incorporation date'),
                                    { type: 'date' },
                                )}
                                {field('tax_id', t('Tax ID'))}
                                {field('vat_id', t('VAT ID'))}
                            </>
                        )}
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="address">
                                {t('Registered address')}
                            </Label>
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
                        {field('website', t('Website'), {
                            type: 'url',
                            placeholder: 'https://',
                        })}
                        {field('email', t('Email address'), { type: 'email' })}
                    </CardContent>
                </Card>

                {/* Hidden values are still sent, so saving keeps them. */}
                {on('agreements') && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Contract terms')}</CardTitle>
                            <CardDescription>
                                {t(
                                    'Used in agreements of this entity as {{entity.governing_law}} and {{entity.courts}}. Without a governing law, the country of incorporation is used.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4 sm:grid-cols-2">
                            {field('governing_law', t('Governing law'), {
                                placeholder: t('e.g. the Republic of Cyprus'),
                            })}
                            {field('dispute_courts', t('Courts for disputes'), {
                                placeholder: t(
                                    'e.g. the courts of Limassol, Cyprus',
                                ),
                            })}
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Accounting')}</CardTitle>
                        <CardDescription>
                            {t(
                                'The books of this entity are kept in its functional currency.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="functional_currency">
                                {t('Functional currency')}
                            </Label>
                            <CurrencyPicker
                                id="functional_currency"
                                currencies={currencies}
                                value={form.data.functional_currency}
                                onChange={(v) =>
                                    form.setData('functional_currency', v)
                                }
                            />
                            <InputError
                                message={form.errors.functional_currency}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="fiscal_year_start_month">
                                {t('Fiscal year starts in')}
                            </Label>
                            <NativeSelect
                                id="fiscal_year_start_month"
                                value={form.data.fiscal_year_start_month}
                                onChange={(e) =>
                                    form.setData(
                                        'fiscal_year_start_month',
                                        Number(e.target.value),
                                    )
                                }
                            >
                                {Array.from(
                                    { length: 12 },
                                    (_, i) => i + 1,
                                ).map((m) => (
                                    <option key={m} value={m}>
                                        {monthName(m, locale)}
                                    </option>
                                ))}
                            </NativeSelect>
                        </div>
                        {canSetApprovalLimit && (
                            <div className="grid gap-2">
                                <Label htmlFor="expense_approval_threshold">
                                    {t('Expenses need a second approver above')}
                                </Label>
                                <Input
                                    id="expense_approval_threshold"
                                    inputMode="decimal"
                                    placeholder={t('No limit')}
                                    value={form.data.expense_approval_threshold}
                                    onChange={(e) =>
                                        form.setData(
                                            'expense_approval_threshold',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError
                                    message={
                                        form.errors.expense_approval_threshold
                                    }
                                />
                            </div>
                        )}
                    </CardContent>
                </Card>

                {canEditGroups && groups.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Groups')}</CardTitle>
                        </CardHeader>
                        <CardContent className="flex flex-wrap gap-4">
                            {groups.map((g) => (
                                <label
                                    key={g.id}
                                    className="flex items-center gap-2"
                                >
                                    <Checkbox
                                        checked={form.data.groups.includes(
                                            g.id,
                                        )}
                                        onCheckedChange={(on) =>
                                            form.setData(
                                                'groups',
                                                on === true
                                                    ? [
                                                          ...form.data.groups,
                                                          g.id,
                                                      ]
                                                    : form.data.groups.filter(
                                                          (id) => id !== g.id,
                                                      ),
                                            )
                                        }
                                    />
                                    <GroupBadge name={g.name} color={g.color} />
                                </label>
                            ))}
                        </CardContent>
                    </Card>
                )}

                {customFields.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('More details')}</CardTitle>
                            <CardDescription>
                                {t('Fields your team added in Settings.')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4 sm:grid-cols-2">
                            {customFields.map((f) => (
                                <CustomFieldInput
                                    key={f.id}
                                    field={f}
                                    value={form.data.custom_fields[f.id]}
                                    onChange={(v) =>
                                        form.setData('custom_fields', {
                                            ...form.data.custom_fields,
                                            [f.id]: v,
                                        })
                                    }
                                    error={errors[`custom_fields.${f.id}`]}
                                />
                            ))}
                        </CardContent>
                    </Card>
                )}

                {entity && <LogoCard entity={entity} />}

                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {entity ? t('Save') : t('Create entity')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link
                            href={
                                entity
                                    ? entities.show(entity.id)
                                    : entities.index()
                            }
                        >
                            {t('Cancel')}
                        </Link>
                    </Button>
                    {entity && deletable && (
                        <div className="ml-auto">
                            <ConfirmButton
                                variant="ghost"
                                title={t('Delete this entity?')}
                                description={t(
                                    'Nothing is booked in it, so it is removed for good, with its chart of accounts, accounts and wallets.',
                                )}
                                confirmLabel={t('Delete')}
                                onConfirm={() =>
                                    action.delete(
                                        entities.destroy.url(entity.id),
                                    )
                                }
                            >
                                <Trash2 />
                                {t('Delete')}
                            </ConfirmButton>
                        </div>
                    )}
                </div>
            </form>
        </>
    );
}

function LogoCard({ entity }: { entity: EditableEntity }) {
    const { t } = useTrans();
    const upload = useForm<{ logo: File | null }>({ logo: null });

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Logo')}</CardTitle>
                <CardDescription>
                    {t('PNG, JPG or WebP, up to 1 MB.')}
                </CardDescription>
            </CardHeader>
            <CardContent className="flex flex-wrap items-center gap-4">
                {entity.logoUrl && (
                    <img
                        src={entity.logoUrl}
                        alt={t('Logo')}
                        className="size-16 rounded-md border object-contain"
                    />
                )}
                <Input
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    className="max-w-xs"
                    aria-label={t('Logo')}
                    onChange={(e) =>
                        upload.setData('logo', e.target.files?.[0] ?? null)
                    }
                />
                <Button
                    type="button"
                    variant="outline"
                    disabled={!upload.data.logo || upload.processing}
                    onClick={() =>
                        upload.post(entities.logo.update.url(entity.id), {
                            forceFormData: true,
                            preserveScroll: true,
                            onSuccess: () => upload.reset(),
                        })
                    }
                >
                    {t('Upload')}
                </Button>
                {entity.logoUrl && (
                    <Button
                        type="button"
                        variant="ghost"
                        onClick={() =>
                            action.delete(
                                entities.logo.destroy.url(entity.id),
                                { preserveScroll: true },
                            )
                        }
                    >
                        {t('Remove')}
                    </Button>
                )}
                <InputError message={upload.errors.logo} />
            </CardContent>
        </Card>
    );
}

EntityForm.layout = {
    breadcrumbs: [{ title: 'Entities', href: entities.index() }],
};
