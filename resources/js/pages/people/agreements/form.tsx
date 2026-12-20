import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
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
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import agreements from '@/routes/people/agreements';
import entityRoutes from '@/routes/holding/entities';
import counterpartyRoutes from '@/routes/finance/counterparties';
import persons from '@/routes/persons';
import { Combobox } from '@/components/ui/combobox';

type Signer = {
    // counterparty: their contact, typed as name + email.
    role: 'employee' | 'company' | 'counterparty';
    person_id: number | null;
    name: string;
    email: string;
    /** Already signed the uploaded PDF elsewhere: recorded on send, not asked. */
    signed_outside?: boolean;
};

type Props = {
    agreement: {
        id: number;
        entityId: number;
        personId: number | null;
        counterpartyId: number | null;
        engagementId: number | null;
        compensationId: number | null;
        templateId: number | null;
        type: string;
        title: string;
        effectiveDate: string | null;
        expiryDate: string | null;
        autoRenew: boolean;
        sequential: boolean;
        fields: Record<string, string>;
        bodyHtml: string | null;
        bodyLocked: boolean;
        hasUpload: boolean;
        signers: (Omit<Signer, 'email'> & { email: string | null })[];
    } | null;
    person: {
        id: number;
        name: string;
        legalName: string;
        email: string | null;
    } | null;
    counterparty: CounterpartyOption | null;
    counterparties: CounterpartyOption[];
    entities: { id: number; code: string; name: string }[];
    /** Document types offered with a person, and with a counterparty. */
    types: { value: string; label: string }[];
    counterpartyTypes: { value: string; label: string }[];
    templates: { id: number; name: string; type: string; fills: string[] }[];
    engagements: {
        id: number;
        entityId: number;
        title: string;
        compensations: { id: number; label: string }[];
    }[];
    signatories: {
        entityId: number;
        personId: number | null;
        name: string;
        email: string;
        title: string | null;
    }[];
};

type CounterpartyOption = { id: number; name: string; email: string | null };

type Party = 'person' | 'counterparty';

/** Default signers: the other side first, then (chosen) the company. */
function defaultSigners(
    party: Party,
    person: Props['person'],
    counterparty: CounterpartyOption | null,
): Signer[] {
    if (party === 'counterparty') {
        return [
            {
                role: 'counterparty',
                person_id: null,
                name: '',
                email: counterparty?.email ?? '',
            },
            { role: 'company', person_id: null, name: '', email: '' },
        ];
    }

    return person?.email
        ? [
              {
                  role: 'employee',
                  person_id: person.id,
                  name: person.legalName,
                  email: person.email,
              },
          ]
        : [];
}

export default function AgreementForm({
    agreement,
    person,
    counterparty,
    counterparties,
    entities,
    types,
    counterpartyTypes,
    templates,
    engagements,
    signatories,
}: Props) {
    const { t } = useTrans();
    const typesFor = (party: Party) =>
        party === 'counterparty' ? counterpartyTypes : types;
    // The usual type for the party while it's offered, else the first one.
    const defaultType = (party: Party) => {
        const list = typesFor(party);
        const usual =
            party === 'counterparty'
                ? 'service_agreement'
                : 'employment_contract';

        return list.some((ty) => ty.value === usual)
            ? usual
            : (list[0]?.value ?? '');
    };
    const initialParty: Party =
        agreement?.counterpartyId || (!agreement && counterparty)
            ? 'counterparty'
            : 'person';
    const form = useForm<{
        party: Party;
        entity_id: string;
        person_id: string;
        counterparty_id: string;
        engagement_id: string;
        compensation_id: string;
        template_id: string;
        type: string;
        title: string;
        effective_date: string;
        expiry_date: string;
        auto_renew: boolean;
        sequential: boolean;
        body_html: string;
        fields: Record<string, string>;
        document: File | null;
        source: 'template' | 'text' | 'upload';
        signers: Signer[];
    }>({
        entity_id: String(
            agreement?.entityId ??
                engagements[0]?.entityId ??
                entities[0]?.id ??
                '',
        ),
        party: initialParty,
        person_id: String(agreement?.personId ?? person?.id ?? ''),
        counterparty_id: String(
            agreement?.counterpartyId ?? counterparty?.id ?? '',
        ),
        engagement_id: agreement?.engagementId
            ? String(agreement.engagementId)
            : String(engagements[0]?.id ?? ''),
        compensation_id: agreement?.compensationId
            ? String(agreement.compensationId)
            : '',
        template_id: agreement?.templateId
            ? String(agreement.templateId)
            : String(templates[0]?.id ?? ''),
        type: agreement?.type ?? defaultType(initialParty),
        title: agreement?.title ?? '',
        effective_date: agreement?.effectiveDate ?? '',
        expiry_date: agreement?.expiryDate ?? '',
        auto_renew: agreement?.autoRenew ?? false,
        sequential: agreement?.sequential ?? true,
        body_html: agreement?.bodyHtml ?? '',
        fields: agreement?.fields ?? {},
        document: null,
        source: agreement
            ? agreement.hasUpload
                ? 'upload'
                : 'text'
            : templates.length > 0
              ? 'template'
              : 'text',
        signers:
            agreement?.signers.map((s) => ({ ...s, email: s.email ?? '' })) ??
            defaultSigners(initialParty, person, counterparty),
    });
    const withCounterparty = form.data.party === 'counterparty';
    const chosenCounterparty =
        counterparties.find(
            (c) => String(c.id) === form.data.counterparty_id,
        ) ??
        (counterparty && String(counterparty.id) === form.data.counterparty_id
            ? counterparty
            : null);
    const partyName = withCounterparty
        ? chosenCounterparty?.name
        : person?.name;
    const errors = form.errors as Record<string, string | undefined>;
    const bodyLocked = agreement?.bodyLocked ?? false;
    const entityEngagements = engagements.filter(
        (e) => String(e.entityId) === form.data.entity_id,
    );
    const engagement = engagements.find(
        (e) => String(e.id) === form.data.engagement_id,
    );
    // The template's own blanks ({{fill.project_name}}), typed per agreement.
    const fills =
        form.data.source === 'template'
            ? (templates.find((tpl) => String(tpl.id) === form.data.template_id)
                  ?.fills ?? [])
            : [];
    const entitySignatories = signatories.filter(
        (s) => String(s.entityId) === form.data.entity_id,
    );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform(({ party, ...d }) => ({
            ...d,
            person_id: party === 'person' ? d.person_id || null : null,
            counterparty_id:
                party === 'counterparty' ? d.counterparty_id || null : null,
            engagement_id: party === 'person' ? d.engagement_id || null : null,
            compensation_id:
                party === 'person' ? d.compensation_id || null : null,
            template_id: d.source === 'template' ? d.template_id || null : null,
            body_html: d.source === 'text' ? d.body_html : null,
            fields: Object.fromEntries(
                fills.map((name) => [name, d.fields[name] ?? '']),
            ),
            document: d.source === 'upload' ? d.document : null,
            // Only an uploaded PDF can carry signatures made elsewhere.
            signers: d.signers.map((s) => ({
                ...s,
                signed_outside: d.source === 'upload' && !!s.signed_outside,
            })),
            effective_date: d.effective_date || null,
            expiry_date: d.expiry_date || null,
            ...(agreement ? { _method: 'put' } : {}),
        }));
        const url = agreement
            ? agreements.update.url(agreement.id)
            : agreements.store.url();
        // POST with _method=put so file uploads work on edit.
        form.post(url, { forceFormData: true });
    };

    // The person always signs as themselves, by legal name.
    const personSigner = (): Signer => ({
        role: 'employee',
        person_id: person?.id ?? null,
        name: person?.legalName ?? '',
        email: person?.email ?? '',
    });

    const setSigner = (i: number, patch: Partial<Signer>) =>
        form.setData(
            'signers',
            form.data.signers.map((s, j) => (j === i ? { ...s, ...patch } : s)),
        );

    return (
        <>
            <Head title={agreement ? agreement.title : t('New agreement')} />
            <form
                onSubmit={submit}
                className="flex max-w-4xl flex-col gap-6 p-4"
            >
                <PageHeader
                    title={agreement ? agreement.title : t('New agreement')}
                    description={
                        partyName
                            ? t('For :name', { name: partyName })
                            : undefined
                    }
                />

                <Card>
                    <CardContent className="grid gap-4 pt-6 sm:grid-cols-2">
                        <div className="grid gap-2 sm:col-span-2">
                            <Label htmlFor="title">{t('Title')}</Label>
                            <Input
                                id="title"
                                value={form.data.title}
                                onChange={(e) =>
                                    form.setData('title', e.target.value)
                                }
                                required
                            />
                            <InputError message={errors.title} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="party">{t('Agreement with')}</Label>
                            <NativeSelect
                                id="party"
                                value={form.data.party}
                                disabled={!!agreement}
                                onChange={(e) => {
                                    const party = e.target.value as Party;
                                    form.setData((d) => ({
                                        ...d,
                                        party,
                                        type: typesFor(party).some(
                                            (ty) => ty.value === d.type,
                                        )
                                            ? d.type
                                            : defaultType(party),
                                        engagement_id: '',
                                        compensation_id: '',
                                        signers: defaultSigners(
                                            party,
                                            person,
                                            chosenCounterparty,
                                        ),
                                    }));
                                }}
                            >
                                <option value="person">{t('Person')}</option>
                                <option value="counterparty">
                                    {t('Counterparty')}
                                </option>
                            </NativeSelect>
                        </div>
                        {withCounterparty ? (
                            <div className="grid gap-2">
                                <Label htmlFor="counterparty_id">
                                    {t('Counterparty')}
                                </Label>
                                <Combobox
                                    id="counterparty_id"
                                    value={form.data.counterparty_id}
                                    disabled={!!agreement}
                                    placeholder={t('Choose a counterparty')}
                                    onChange={(v) => {
                                        const next = counterparties.find(
                                            (c) => String(c.id) === v,
                                        );
                                        form.setData((d) => ({
                                            ...d,
                                            counterparty_id: v,
                                            // Their email prefills an untouched signer.
                                            signers: d.signers.map((s) =>
                                                s.role === 'counterparty' &&
                                                s.email ===
                                                    (chosenCounterparty?.email ??
                                                        '')
                                                    ? {
                                                          ...s,
                                                          email:
                                                              next?.email ?? '',
                                                      }
                                                    : s,
                                            ),
                                        }));
                                    }}
                                    options={counterparties.map((c) => ({
                                        value: String(c.id),
                                        label: c.name,
                                    }))}
                                />
                                <InputError message={errors.counterparty_id} />
                            </div>
                        ) : (
                            <div className="grid gap-2">
                                <Label>{t('Person')}</Label>
                                {person ? (
                                    <div className="text-sm">{person.name}</div>
                                ) : (
                                    <p className="text-sm text-muted-foreground">
                                        {t(
                                            'Create an agreement from a person’s page.',
                                        )}
                                    </p>
                                )}
                                <InputError message={errors.person_id} />
                            </div>
                        )}
                        <div className="grid gap-2">
                            <Label htmlFor="type">{t('Type')}</Label>
                            <NativeSelect
                                id="type"
                                value={form.data.type}
                                onChange={(e) =>
                                    form.setData('type', e.target.value)
                                }
                            >
                                {typesFor(form.data.party).map((ty) => (
                                    <option key={ty.value} value={ty.value}>
                                        {ty.label}
                                    </option>
                                ))}
                            </NativeSelect>
                            <InputError message={errors.type} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="entity_id">{t('Entity')}</Label>
                            <Combobox
                                id="entity_id"
                                value={
                                    form.data.entity_id == null
                                        ? ''
                                        : String(form.data.entity_id)
                                }
                                disabled={!!agreement}
                                onChange={(v) =>
                                    form.setData((d) => ({
                                        ...d,
                                        entity_id: v,
                                        engagement_id: '',
                                        compensation_id: '',
                                    }))
                                }
                                options={entities.map((e) => ({
                                    value: String(e.id),
                                    label: e.name,
                                    hint: e.code,
                                }))}
                            />
                            <InputError message={errors.entity_id} />
                        </div>
                        {!withCounterparty && (
                            <div className="grid gap-2">
                                <Label htmlFor="engagement_id">
                                    {t('Engagement')}
                                </Label>
                                <Combobox
                                    id="engagement_id"
                                    value={
                                        form.data.engagement_id == null
                                            ? ''
                                            : String(form.data.engagement_id)
                                    }
                                    onChange={(v) =>
                                        form.setData((d) => ({
                                            ...d,
                                            engagement_id: v,
                                            compensation_id: '',
                                        }))
                                    }
                                    clearable
                                    clearLabel={t('None')}
                                    placeholder={t('None')}
                                    options={entityEngagements.map((e) => ({
                                        value: String(e.id),
                                        label: e.title,
                                    }))}
                                />
                                <InputError message={errors.engagement_id} />
                            </div>
                        )}
                        {!withCounterparty && (
                            <div className="grid gap-2">
                                <Label htmlFor="compensation_id">
                                    {t('Pay referenced')}
                                </Label>
                                <NativeSelect
                                    id="compensation_id"
                                    value={form.data.compensation_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'compensation_id',
                                            e.target.value,
                                        )
                                    }
                                >
                                    <option value="">{t('None')}</option>
                                    {(engagement?.compensations ?? []).map(
                                        (c) => (
                                            <option key={c.id} value={c.id}>
                                                {c.label}
                                            </option>
                                        ),
                                    )}
                                </NativeSelect>
                                <InputError message={errors.compensation_id} />
                            </div>
                        )}
                        <div className="grid gap-2">
                            <Label htmlFor="effective_date">
                                {t('Effective from')}
                            </Label>
                            <Input
                                id="effective_date"
                                type="date"
                                value={form.data.effective_date}
                                onChange={(e) =>
                                    form.setData(
                                        'effective_date',
                                        e.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="expiry_date">{t('Expires')}</Label>
                            <Input
                                id="expiry_date"
                                type="date"
                                value={form.data.expiry_date}
                                onChange={(e) =>
                                    form.setData('expiry_date', e.target.value)
                                }
                            />
                            <InputError message={errors.expiry_date} />
                        </div>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={form.data.auto_renew}
                                onCheckedChange={(v) =>
                                    form.setData('auto_renew', v === true)
                                }
                            />
                            {t('Renews automatically')}
                        </label>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Document')}</CardTitle>
                        <CardDescription>
                            {t(
                                'The document is frozen when sent: everyone signs exactly the same file.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {bodyLocked && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'This text contains pay or personal details you are not allowed to see. They are shown as merge fields and the text cannot be changed; upload a PDF to replace it.',
                                )}
                            </p>
                        )}
                        <NativeSelect
                            aria-label={t('Source')}
                            className="w-64"
                            value={form.data.source}
                            onChange={(e) =>
                                form.setData(
                                    'source',
                                    e.target.value as typeof form.data.source,
                                )
                            }
                        >
                            {templates.length > 0 && !bodyLocked && (
                                <option value="template">
                                    {t('From a template')}
                                </option>
                            )}
                            <option value="text">{t('Write the text')}</option>
                            <option value="upload">{t('Upload a PDF')}</option>
                        </NativeSelect>
                        {form.data.source === 'template' && (
                            <NativeSelect
                                aria-label={t('Template')}
                                value={form.data.template_id}
                                onChange={(e) =>
                                    form.setData('template_id', e.target.value)
                                }
                            >
                                {templates.map((tpl) => (
                                    <option key={tpl.id} value={tpl.id}>
                                        {tpl.name}
                                    </option>
                                ))}
                            </NativeSelect>
                        )}
                        {fills.length > 0 && (
                            <div className="grid gap-4 sm:grid-cols-2">
                                {fills.map((name) => (
                                    <div key={name} className="grid gap-2">
                                        <Label htmlFor={`fill-${name}`}>
                                            {fillLabel(name)}
                                        </Label>
                                        <Input
                                            id={`fill-${name}`}
                                            value={form.data.fields[name] ?? ''}
                                            onChange={(e) =>
                                                form.setData('fields', {
                                                    ...form.data.fields,
                                                    [name]: e.target.value,
                                                })
                                            }
                                        />
                                        <InputError
                                            message={errors[`fields.${name}`]}
                                        />
                                    </div>
                                ))}
                            </div>
                        )}
                        {form.data.source === 'text' && (
                            <Textarea
                                aria-label={t('Text')}
                                rows={14}
                                className="font-mono text-xs"
                                value={form.data.body_html}
                                readOnly={bodyLocked}
                                onChange={(e) =>
                                    form.setData('body_html', e.target.value)
                                }
                                placeholder="<h1>…</h1><p>…</p>"
                            />
                        )}
                        {form.data.source === 'upload' && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Already signed on paper or elsewhere? Upload the signed PDF, save, then choose “Already signed” on the agreement.',
                                )}
                            </p>
                        )}
                        {form.data.source === 'upload' && (
                            <Input
                                type="file"
                                accept="application/pdf"
                                aria-label={t('PDF file')}
                                onChange={(e) =>
                                    form.setData(
                                        'document',
                                        e.target.files?.[0] ?? null,
                                    )
                                }
                            />
                        )}
                        <InputError
                            message={
                                errors.document ??
                                errors.body_html ??
                                errors.template_id
                            }
                        />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Signers')}</CardTitle>
                        <CardDescription>
                            {t(
                                'Each signer gets a personal link and confirms with a code sent to their email.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-3">
                        {form.data.signers.map((s, i) => (
                            <div
                                key={i}
                                className="grid items-center gap-2 rounded-md border p-3 sm:grid-cols-[8rem_1fr_1fr_auto]"
                            >
                                <NativeSelect
                                    aria-label={t('Role')}
                                    value={s.role}
                                    onChange={(e) =>
                                        setSigner(
                                            i,
                                            e.target.value === 'employee'
                                                ? personSigner()
                                                : e.target.value ===
                                                    'counterparty'
                                                  ? {
                                                        role: 'counterparty',
                                                        person_id: null,
                                                        name: '',
                                                        email:
                                                            chosenCounterparty?.email ??
                                                            '',
                                                    }
                                                  : {
                                                        role: 'company',
                                                        person_id: null,
                                                        name: '',
                                                        email: '',
                                                    },
                                        )
                                    }
                                >
                                    {withCounterparty ? (
                                        <option value="counterparty">
                                            {t('Counterparty')}
                                        </option>
                                    ) : (
                                        <option value="employee">
                                            {t('Person')}
                                        </option>
                                    )}
                                    <option value="company">
                                        {t('Company')}
                                    </option>
                                </NativeSelect>
                                {s.role === 'counterparty' ? (
                                    // Their contact: whoever signs for them, by name and email.
                                    <>
                                        <Input
                                            aria-label={t('Name')}
                                            placeholder={t('Full name')}
                                            value={s.name}
                                            onChange={(e) =>
                                                setSigner(i, {
                                                    name: e.target.value,
                                                })
                                            }
                                        />
                                        <Input
                                            type="email"
                                            aria-label={t('Email')}
                                            placeholder={
                                                s.signed_outside &&
                                                form.data.source === 'upload'
                                                    ? t('Email (optional)')
                                                    : t('Email')
                                            }
                                            value={s.email}
                                            onChange={(e) =>
                                                setSigner(i, {
                                                    email: e.target.value,
                                                })
                                            }
                                        />
                                    </>
                                ) : s.role === 'employee' ? (
                                    // Always the agreement's person, by legal name.
                                    <>
                                        <div className="truncate text-sm">
                                            {person?.legalName ?? s.name}
                                        </div>
                                        <div className="truncate text-sm text-muted-foreground">
                                            {person?.email ?? s.email}
                                        </div>
                                    </>
                                ) : (
                                    <>
                                        <Combobox
                                            aria-label={t('Signatory')}
                                            value={s.email}
                                            onChange={(v) => {
                                                const sig =
                                                    entitySignatories.find(
                                                        (x) => x.email === v,
                                                    );
                                                setSigner(
                                                    i,
                                                    sig
                                                        ? {
                                                              person_id:
                                                                  sig.personId,
                                                              name: sig.name,
                                                              email: sig.email,
                                                          }
                                                        : {
                                                              person_id: null,
                                                              name: '',
                                                              email: '',
                                                          },
                                                );
                                            }}
                                            placeholder={t(
                                                'Choose a signatory',
                                            )}
                                            options={entitySignatories.map(
                                                (x) => ({
                                                    value: x.email,
                                                    label: x.name,
                                                    hint: x.title ?? x.email,
                                                }),
                                            )}
                                        />
                                        <div className="truncate text-sm text-muted-foreground">
                                            {s.email}
                                        </div>
                                    </>
                                )}
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    aria-label={t('Remove')}
                                    onClick={() =>
                                        form.setData(
                                            'signers',
                                            form.data.signers.filter(
                                                (_, j) => j !== i,
                                            ),
                                        )
                                    }
                                >
                                    <Trash2 />
                                </Button>
                                {s.role === 'employee' && !person?.email && (
                                    <p className="text-sm text-destructive sm:col-span-4">
                                        {t(
                                            'Add an email address to :name first.',
                                            {
                                                name: person?.legalName ?? '',
                                            },
                                        )}
                                    </p>
                                )}
                                {s.role === 'company' &&
                                    entitySignatories.length === 0 && (
                                        <p className="text-sm text-muted-foreground sm:col-span-4">
                                            {t(
                                                'Nobody can sign for this company yet. On the company page, add an officer who can sign and has an email address, or give a user the right to sign agreements for it.',
                                            )}{' '}
                                            <Link
                                                href={entityRoutes.show.url(
                                                    Number(form.data.entity_id),
                                                )}
                                                className="underline underline-offset-4"
                                            >
                                                {t('Open the company')}
                                            </Link>
                                        </p>
                                    )}
                                {form.data.source === 'upload' && (
                                    <label className="flex items-center gap-2 text-sm text-muted-foreground sm:col-span-4">
                                        <Checkbox
                                            checked={!!s.signed_outside}
                                            onCheckedChange={(v) =>
                                                setSigner(i, {
                                                    signed_outside: v === true,
                                                })
                                            }
                                        />
                                        {t(
                                            'Already signed this file (not asked to sign again)',
                                        )}
                                    </label>
                                )}
                                <InputError
                                    className="sm:col-span-4"
                                    message={
                                        errors[`signers.${i}.email`] ??
                                        errors[`signers.${i}.name`] ??
                                        errors[`signers.${i}.role`] ??
                                        errors[`signers.${i}.signed_outside`]
                                    }
                                />
                            </div>
                        ))}
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    form.setData('signers', [
                                        ...form.data.signers,
                                        {
                                            role: 'company',
                                            person_id: null,
                                            name: '',
                                            email: '',
                                        },
                                    ])
                                }
                            >
                                <Plus />
                                {t('Add signer')}
                            </Button>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.sequential}
                                    onCheckedChange={(v) =>
                                        form.setData('sequential', v === true)
                                    }
                                />
                                {t('Sign in this order')}
                            </label>
                        </div>
                    </CardContent>
                </Card>

                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {t('Save draft')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link
                            href={
                                agreement
                                    ? agreements.show(agreement.id)
                                    : withCounterparty && counterparty
                                      ? counterpartyRoutes.show(counterparty.id)
                                      : person
                                        ? persons.show(person.id)
                                        : agreements.index()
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

AgreementForm.layout = {
    breadcrumbs: [{ title: 'Agreements', href: agreements.index() }],
};

/** project_name → "Project name" (the template author's own words). */
function fillLabel(name: string): string {
    const words = name.replace(/_+/g, ' ').trim();

    return words.charAt(0).toUpperCase() + words.slice(1);
}
