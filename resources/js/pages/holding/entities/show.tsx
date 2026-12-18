import { Head, Link, usePage } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { HistoryButton } from '@/components/activity/activity-card';
import { GroupBadge } from '@/components/group-badge';
import {
    CustomFieldDisplay,
    type CustomFieldValue,
} from '@/components/holding/custom-fields';
import {
    ComplianceTab,
    type ComplianceData,
} from '@/components/compliance/compliance-tab';
import { FilesCard, type FileRow } from '@/components/documents/files-card';
import {
    EntityNotesCard,
    type EntityNoteRow,
} from '@/components/holding/entity-notes-card';
import {
    OfficerDialog,
    type Officer,
} from '@/components/holding/officer-dialog';
import {
    OwnershipDialog,
    type Shareholding,
} from '@/components/holding/ownership-dialog';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    PeoplePolicyCard,
    type PeoplePolicy,
} from '@/components/people/people-policy-card';
import { useTrans } from '@/hooks/use-trans';
import {
    countryName,
    formatDate,
    formatPercent,
    localeTag,
    monthName,
} from '@/lib/intl';
import { cn } from '@/lib/utils';
import entities from '@/routes/holding/entities';
import persons from '@/routes/persons';

type EntityDetails = {
    id: number;
    code: string;
    name: string;
    legal_name: string | null;
    legal_form: string | null;
    country: string | null;
    functional_currency: string;
    status: string;
    statusLabel: string;
    registration_number: string | null;
    tax_id: string | null;
    vat_id: string | null;
    address: string | null;
    incorporation_date: string | null;
    fiscal_year_start_month: number;
    website: string | null;
    email: string | null;
    groups: { id: number; name: string; color: string }[];
    logoUrl: string | null;
};

type ShareholderRow = Shareholding & {
    owner: Shareholding['owner'] & { visible: boolean };
    isActive: boolean;
};

type Props = {
    entity: EntityDetails;
    shareholders: ShareholderRow[];
    subsidiaries: {
        id: number;
        entity: { id: number; code: string; name: string };
        percentage: string;
    }[];
    officers: Officer[];
    totalOwnedToday: number;
    officerRoles: { value: string; label: string }[];
    ownerEntities: { id: number; code: string; name: string }[];
    canManage: boolean;
    canViewPeople: boolean;
    paysWith: PaysWith | null;
    paysWithChoices: PaysWithChoices | null;
    peoplePolicy: PeoplePolicy | null;
    customFields: {
        id: number;
        label: string;
        type: string;
        value: CustomFieldValue;
    }[];
    documents: FileRow[];
    documentTypes: { value: string; label: string }[];
    notes: EntityNoteRow[];
    compliance: ComplianceData | null;
};

type PaysWith = {
    banks: {
        name: string;
        institution: string | null;
        currency: string;
        default: boolean;
    }[];
    networks: {
        key: string;
        name: string;
        tokens: string[];
        defaultWallet: string | null;
    }[];
};

type PaysWithChoices = {
    accounts: {
        id: number;
        name: string;
        institution: string | null;
        currency: string;
        selected: boolean;
        default: boolean;
    }[];
    wallets: {
        id: number;
        label: string;
        chain: string;
        network: string;
        tokens: string[];
        selected: boolean;
        default: boolean;
    }[];
};

export default function EntityShow({
    entity,
    shareholders,
    subsidiaries,
    officers,
    totalOwnedToday,
    officerRoles,
    ownerEntities,
    canManage,
    canViewPeople,
    paysWith,
    paysWithChoices,
    peoplePolicy,
    customFields,
    documents,
    documentTypes,
    notes,
    compliance,
}: Props) {
    const { t, locale } = useTrans();

    const personLink = (id: number, name: string | null) =>
        canViewPeople ? (
            <Link href={persons.show(id)} className="hover:underline">
                {name}
            </Link>
        ) : (
            name
        );

    const expiring = documents.filter(
        (d) => d.expiresInDays !== null && d.expiresInDays <= 30,
    ).length;
    const tabs: EntityTab[] = [
        { key: 'overview', label: t('Overview') },
        { key: 'ownership', label: t('Ownership'), count: shareholders.length },
        { key: 'officers', label: t('Officers'), count: officers.length },
        { key: 'documents', label: t('Documents'), count: documents.length },
        { key: 'notes', label: t('Notes'), count: notes.length },
        ...(compliance
            ? [
                  {
                      key: 'compliance',
                      label: t('Compliance'),
                      count: compliance.parties.filter((p) => p.status !== 'ok')
                          .length,
                  },
              ]
            : []),
        ...(paysWith || peoplePolicy
            ? [{ key: 'people', label: t('People and pay') }]
            : []),
    ];
    const { url } = usePage();
    const requested = new URLSearchParams(url.split('?')[1] ?? '').get('tab');
    const [tab, setTab] = useState(
        requested && tabs.some((x) => x.key === requested)
            ? requested
            : 'overview',
    );
    // The tab lives in the URL, so a reload or a form's redirect back keeps it.
    const selectTab = (key: string) => {
        setTab(key);
        const next = new URL(window.location.href);
        if (key === 'overview') {
            next.searchParams.delete('tab');
        } else {
            next.searchParams.set('tab', key);
        }
        window.history.replaceState(window.history.state, '', next);
    };

    return (
        <>
            <Head title={entity.name} />
            <div className="flex flex-col gap-6 p-4">
                <div className="flex items-start gap-4">
                    {entity.logoUrl && (
                        <img
                            src={entity.logoUrl}
                            alt=""
                            className="size-14 rounded-md border object-contain"
                        />
                    )}
                    <div className="flex-1">
                        <PageHeader
                            title={entity.name}
                            description={
                                [entity.legal_name, entity.legal_form]
                                    .filter(Boolean)
                                    .join(' · ') || undefined
                            }
                            actions={
                                <>
                                    <HistoryButton
                                        subject={`Entity:${entity.id}`}
                                    />
                                    {canManage && (
                                        <Button variant="outline" asChild>
                                            <Link
                                                href={entities.edit(entity.id)}
                                            >
                                                <Pencil />
                                                {t('Edit')}
                                            </Link>
                                        </Button>
                                    )}
                                </>
                            }
                        />
                        <div className="mt-2 flex flex-wrap items-center gap-2">
                            <Badge variant="outline" className="font-mono">
                                {entity.code}
                            </Badge>
                            <Badge
                                variant={
                                    entity.status === 'active'
                                        ? 'secondary'
                                        : 'outline'
                                }
                            >
                                {entity.statusLabel}
                            </Badge>
                            {entity.groups.map((g) => (
                                <GroupBadge key={g.id} {...g} />
                            ))}
                        </div>
                    </div>
                </div>

                <EntityTabs tabs={tabs} current={tab} onChange={selectTab} />

                {tab === 'overview' && (
                    <>
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Details')}</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <dl className="grid gap-x-8 gap-y-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                                    <Detail
                                        label={t('Jurisdiction')}
                                        value={countryName(
                                            entity.country,
                                            locale,
                                        )}
                                    />
                                    <Detail
                                        label={t('Registration number')}
                                        value={entity.registration_number}
                                    />
                                    <Detail
                                        label={t('Incorporation date')}
                                        value={formatDate(
                                            entity.incorporation_date,
                                            locale,
                                        )}
                                    />
                                    <Detail
                                        label={t('Tax ID')}
                                        value={entity.tax_id}
                                    />
                                    <Detail
                                        label={t('VAT ID')}
                                        value={entity.vat_id}
                                    />
                                    <Detail
                                        label={t('Functional currency')}
                                        value={entity.functional_currency}
                                    />
                                    <Detail
                                        label={t('Fiscal year starts in')}
                                        value={monthName(
                                            entity.fiscal_year_start_month,
                                            locale,
                                        )}
                                    />
                                    <Detail
                                        label={t('Website')}
                                        value={
                                            entity.website && (
                                                <a
                                                    href={entity.website}
                                                    target="_blank"
                                                    rel="noreferrer noopener"
                                                    className="hover:underline"
                                                >
                                                    {entity.website}
                                                </a>
                                            )
                                        }
                                    />
                                    <Detail
                                        label={t('Email address')}
                                        value={entity.email}
                                    />
                                    <Detail
                                        label={t('Registered address')}
                                        value={entity.address}
                                        className="whitespace-pre-line sm:col-span-2"
                                    />
                                    {customFields.map((f) => (
                                        <Detail
                                            key={f.id}
                                            label={f.label}
                                            value={
                                                f.value === null ||
                                                f.value === '' ? null : (
                                                    <CustomFieldDisplay
                                                        type={f.type}
                                                        value={f.value}
                                                    />
                                                )
                                            }
                                            className={
                                                f.type === 'long_text'
                                                    ? 'sm:col-span-2'
                                                    : undefined
                                            }
                                        />
                                    ))}
                                </dl>
                            </CardContent>
                        </Card>
                        {expiring > 0 && (
                            <Alert>
                                <AlertDescription className="flex flex-wrap items-center justify-between gap-2">
                                    {t(
                                        ':count documents expire within 30 days or have expired.',
                                        { count: expiring },
                                    )}
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => selectTab('documents')}
                                    >
                                        {t('Open documents')}
                                    </Button>
                                </AlertDescription>
                            </Alert>
                        )}
                    </>
                )}

                {tab === 'ownership' && (
                    <>
                        <Card>
                            <CardHeader className="flex flex-row items-start justify-between gap-4">
                                <div className="space-y-1.5">
                                    <CardTitle>{t('Shareholders')}</CardTitle>
                                    <CardDescription>
                                        {t(
                                            'Today :total% of the shares are recorded.',
                                            {
                                                total: new Intl.NumberFormat(
                                                    localeTag(locale),
                                                    {
                                                        maximumFractionDigits: 4,
                                                    },
                                                ).format(totalOwnedToday),
                                            },
                                        )}
                                    </CardDescription>
                                </div>
                                {canManage && (
                                    <OwnershipDialog
                                        entityId={entity.id}
                                        ownerEntities={ownerEntities}
                                        trigger={
                                            <Button size="sm">
                                                <Plus />
                                                {t('Add shareholder')}
                                            </Button>
                                        }
                                    />
                                )}
                            </CardHeader>
                            <CardContent>
                                {totalOwnedToday > 0 &&
                                    totalOwnedToday < 100 && (
                                        <Alert className="mb-4">
                                            <AlertDescription>
                                                {t(
                                                    'The recorded shareholders do not add up to 100% yet.',
                                                )}
                                            </AlertDescription>
                                        </Alert>
                                    )}
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                {t('Shareholder')}
                                            </TableHead>
                                            <TableHead>{t('Share')}</TableHead>
                                            <TableHead>
                                                {t('Share class')}
                                            </TableHead>
                                            <TableHead>{t('Period')}</TableHead>
                                            {canManage && (
                                                <TableHead className="w-24" />
                                            )}
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {shareholders.length === 0 && (
                                            <EmptyRow
                                                colSpan={canManage ? 5 : 4}
                                                text={t(
                                                    'No shareholders recorded.',
                                                )}
                                            />
                                        )}
                                        {shareholders.map((s) => (
                                            <TableRow
                                                key={s.id}
                                                className={cn(
                                                    !s.isActive &&
                                                        'text-muted-foreground',
                                                )}
                                            >
                                                <TableCell>
                                                    {s.owner.kind ===
                                                    'entity' ? (
                                                        s.owner.visible ? (
                                                            <Link
                                                                href={entities.show(
                                                                    s.owner.id,
                                                                )}
                                                                className="hover:underline"
                                                            >
                                                                {s.owner.name}
                                                            </Link>
                                                        ) : (
                                                            <span className="text-muted-foreground italic">
                                                                {t(
                                                                    'Restricted entity',
                                                                )}
                                                            </span>
                                                        )
                                                    ) : (
                                                        personLink(
                                                            s.owner.id,
                                                            s.owner.name,
                                                        )
                                                    )}
                                                    <span className="ml-2 text-xs text-muted-foreground">
                                                        {s.owner.kind ===
                                                        'entity'
                                                            ? t('Entity')
                                                            : t('Person')}
                                                    </span>
                                                </TableCell>
                                                <TableCell className="tabular-nums">
                                                    {formatPercent(
                                                        s.percentage,
                                                        locale,
                                                    )}
                                                </TableCell>
                                                <TableCell>
                                                    {s.shareClass ?? '—'}
                                                </TableCell>
                                                <TableCell className="whitespace-nowrap">
                                                    <Period
                                                        from={s.effectiveFrom}
                                                        to={s.effectiveTo}
                                                        active={s.isActive}
                                                    />
                                                </TableCell>
                                                {canManage && (
                                                    <TableCell className="text-right">
                                                        <OwnershipDialog
                                                            entityId={entity.id}
                                                            ownerEntities={
                                                                ownerEntities
                                                            }
                                                            shareholding={s}
                                                            trigger={
                                                                <Button
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    aria-label={t(
                                                                        'Edit',
                                                                    )}
                                                                >
                                                                    <Pencil />
                                                                </Button>
                                                            }
                                                        />
                                                        <ConfirmButton
                                                            variant="ghost"
                                                            size="icon"
                                                            aria-label={t(
                                                                'Delete',
                                                            )}
                                                            title={t(
                                                                'Delete this shareholding?',
                                                            )}
                                                            description={t(
                                                                'To record that it ended, set an end date instead. Deleting removes it from the history.',
                                                            )}
                                                            confirmLabel={t(
                                                                'Delete',
                                                            )}
                                                            onConfirm={() =>
                                                                action.delete(
                                                                    entities.ownerships.destroy.url(
                                                                        {
                                                                            entity: entity.id,
                                                                            ownership:
                                                                                s.id,
                                                                        },
                                                                    ),
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            <Trash2 />
                                                        </ConfirmButton>
                                                    </TableCell>
                                                )}
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </CardContent>
                        </Card>
                        {subsidiaries.length > 0 && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>{t('Subsidiaries')}</CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <ul className="grid gap-2 text-sm">
                                        {subsidiaries.map((s) => (
                                            <li
                                                key={s.id}
                                                className="flex items-center justify-between"
                                            >
                                                <Link
                                                    href={entities.show(
                                                        s.entity.id,
                                                    )}
                                                    className="hover:underline"
                                                >
                                                    <span className="font-mono">
                                                        {s.entity.code}
                                                    </span>{' '}
                                                    — {s.entity.name}
                                                </Link>
                                                <span className="tabular-nums">
                                                    {formatPercent(
                                                        s.percentage,
                                                        locale,
                                                    )}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                </CardContent>
                            </Card>
                        )}
                    </>
                )}

                {tab === 'officers' && (
                    <Card>
                        <CardHeader className="flex flex-row items-start justify-between gap-4">
                            <CardTitle>{t('Officers')}</CardTitle>
                            {canManage && (
                                <OfficerDialog
                                    entityId={entity.id}
                                    roles={officerRoles}
                                    trigger={
                                        <Button size="sm">
                                            <Plus />
                                            {t('Add officer')}
                                        </Button>
                                    }
                                />
                            )}
                        </CardHeader>
                        <CardContent>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Person')}</TableHead>
                                        <TableHead>{t('Role')}</TableHead>
                                        <TableHead>{t('Signing')}</TableHead>
                                        <TableHead>{t('Period')}</TableHead>
                                        {canManage && (
                                            <TableHead className="w-24" />
                                        )}
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {officers.length === 0 && (
                                        <EmptyRow
                                            colSpan={canManage ? 5 : 4}
                                            text={t('No officers recorded.')}
                                        />
                                    )}
                                    {officers.map((o) => (
                                        <TableRow
                                            key={o.id}
                                            className={cn(
                                                !o.isActive &&
                                                    'text-muted-foreground',
                                            )}
                                        >
                                            <TableCell>
                                                {personLink(
                                                    o.person.id,
                                                    o.person.name,
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {o.roleLabel}
                                                {o.title && (
                                                    <div className="text-xs text-muted-foreground">
                                                        {o.title}
                                                    </div>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {o.canSign ? (
                                                    <Badge variant="secondary">
                                                        {t('Can sign')}
                                                    </Badge>
                                                ) : (
                                                    '—'
                                                )}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap">
                                                <Period
                                                    from={o.effectiveFrom}
                                                    to={o.effectiveTo}
                                                    active={o.isActive}
                                                />
                                            </TableCell>
                                            {canManage && (
                                                <TableCell className="text-right">
                                                    <OfficerDialog
                                                        entityId={entity.id}
                                                        roles={officerRoles}
                                                        officer={o}
                                                        trigger={
                                                            <Button
                                                                variant="ghost"
                                                                size="icon"
                                                                aria-label={t(
                                                                    'Edit',
                                                                )}
                                                            >
                                                                <Pencil />
                                                            </Button>
                                                        }
                                                    />
                                                    <ConfirmButton
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={t('Delete')}
                                                        title={t(
                                                            'Remove this officer?',
                                                        )}
                                                        description={t(
                                                            'To record that the appointment ended, set an end date instead.',
                                                        )}
                                                        confirmLabel={t(
                                                            'Remove',
                                                        )}
                                                        onConfirm={() =>
                                                            action.delete(
                                                                entities.officers.destroy.url(
                                                                    {
                                                                        entity: entity.id,
                                                                        officer:
                                                                            o.id,
                                                                    },
                                                                ),
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <Trash2 />
                                                    </ConfirmButton>
                                                </TableCell>
                                            )}
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>
                )}

                {tab === 'documents' && (
                    <FilesCard
                        title={t('Documents')}
                        description={t(
                            'Certificate of incorporation, articles, register extracts and licences. Files are stored encrypted.',
                        )}
                        titlePlaceholder={t('e.g. Register extract 2026')}
                        documents={documents}
                        types={documentTypes}
                        canManage={canManage}
                        endpoints={{
                            store: entities.documents.store.url(entity.id),
                            update: (id) => entities.documents.update.url(id),
                            destroy: (id) => entities.documents.destroy.url(id),
                        }}
                        only={['documents']}
                    />
                )}

                {tab === 'notes' && (
                    <EntityNotesCard
                        entityId={entity.id}
                        notes={notes}
                        canAdd={canManage}
                    />
                )}

                {tab === 'compliance' && compliance && (
                    <ComplianceTab
                        entity={{ id: entity.id, name: entity.name }}
                        data={compliance}
                    />
                )}

                {tab === 'people' && (
                    <>
                        {paysWith && (
                            <PaysWithCard
                                entityId={entity.id}
                                paysWith={paysWith}
                                choices={paysWithChoices}
                            />
                        )}

                        {peoplePolicy && (
                            <PeoplePolicyCard
                                entityId={entity.id}
                                policy={peoplePolicy}
                            />
                        )}
                    </>
                )}
            </div>
        </>
    );
}

/** How this company can pay people: the accounts and wallets ticked for payroll. */
function PaysWithCard({
    entityId,
    paysWith,
    choices,
}: {
    entityId: number;
    paysWith: PaysWith;
    choices: PaysWithChoices | null;
}) {
    const { t } = useTrans();
    const [editing, setEditing] = useState(false);
    const none = paysWith.banks.length === 0 && paysWith.networks.length === 0;
    const canChoose =
        choices !== null &&
        (choices.accounts.length > 0 || choices.wallets.length > 0);

    return (
        <Card>
            <CardHeader className="flex flex-row items-start justify-between gap-4">
                <div className="space-y-1.5">
                    <CardTitle>{t('Pays with')}</CardTitle>
                    <CardDescription className="text-pretty">
                        {t(
                            'The bank accounts and wallets chosen for payroll. People see only these payout options.',
                        )}
                    </CardDescription>
                </div>
                {canChoose && !editing && (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setEditing(true)}
                    >
                        <Pencil />
                        {t('Choose')}
                    </Button>
                )}
            </CardHeader>
            <CardContent className="text-sm">
                {editing && choices ? (
                    <PaysWithForm
                        entityId={entityId}
                        choices={choices}
                        onDone={() => setEditing(false)}
                    />
                ) : none ? (
                    <p className="text-pretty text-muted-foreground">
                        {canChoose
                            ? t(
                                  'Nothing chosen yet: choose the accounts and wallets that pay people.',
                              )
                            : t(
                                  'No active bank account or wallet yet: add one under Money accounts or Crypto wallets.',
                              )}
                    </p>
                ) : (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid content-start gap-1">
                            <div className="text-xs text-muted-foreground">
                                {t('Bank transfer')}
                            </div>
                            {paysWith.banks.length === 0 ? (
                                <div className="text-muted-foreground">—</div>
                            ) : (
                                paysWith.banks.map((b, i) => (
                                    <div key={i}>
                                        <span className="font-mono">
                                            {b.currency}
                                        </span>{' '}
                                        · {b.name}
                                        {b.institution && (
                                            <span className="text-muted-foreground">
                                                {' '}
                                                ({b.institution})
                                            </span>
                                        )}
                                        {b.default && (
                                            <Badge
                                                variant="secondary"
                                                className="ml-2"
                                            >
                                                {t('Default')}
                                            </Badge>
                                        )}
                                    </div>
                                ))
                            )}
                        </div>
                        <div className="grid content-start gap-1">
                            <div className="text-xs text-muted-foreground">
                                {t('Crypto')}
                            </div>
                            {paysWith.networks.length === 0 ? (
                                <div className="text-muted-foreground">—</div>
                            ) : (
                                paysWith.networks.map((n) => (
                                    <div key={n.key}>
                                        {n.name}
                                        {n.tokens.length > 0 && (
                                            <span className="text-muted-foreground">
                                                {' '}
                                                · {n.tokens.join(', ')}
                                            </span>
                                        )}
                                        {n.defaultWallet && (
                                            <span className="block text-xs text-muted-foreground">
                                                {t('Default: :wallet', {
                                                    wallet: n.defaultWallet,
                                                })}
                                            </span>
                                        )}
                                    </div>
                                ))
                            )}
                        </div>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

function PaysWithForm({
    entityId,
    choices,
    onDone,
}: {
    entityId: number;
    choices: PaysWithChoices;
    onDone: () => void;
}) {
    const { t } = useTrans();
    const [accounts, setAccounts] = useState(
        choices.accounts.filter((a) => a.selected).map((a) => a.id),
    );
    const [wallets, setWallets] = useState(
        choices.wallets.filter((w) => w.selected).map((w) => w.id),
    );
    const errors = usePage().props.errors as Record<string, string | undefined>;
    // One default per currency (bank) and per network (wallets).
    const [defaultAccounts, setDefaultAccounts] = useState(
        choices.accounts.filter((a) => a.default).map((a) => a.id),
    );
    const [defaultWallets, setDefaultWallets] = useState(
        choices.wallets.filter((w) => w.default).map((w) => w.id),
    );
    const [saving, setSaving] = useState(false);
    const toggle = (list: number[], id: number, on: boolean) =>
        on ? [...list, id] : list.filter((x) => x !== id);
    const makeDefault = (
        list: number[],
        id: number,
        sameGroup: (other: number) => boolean,
    ) =>
        list.includes(id)
            ? list.filter((x) => x !== id)
            : [...list.filter((x) => !sameGroup(x)), id];
    const defaultButton = (isDefault: boolean, onClick: () => void) => (
        <Button
            type="button"
            size="sm"
            variant={isDefault ? 'secondary' : 'ghost'}
            className="ml-auto h-6 px-2 text-xs"
            onClick={onClick}
        >
            {isDefault ? t('Default') : t('Make default')}
        </Button>
    );

    return (
        <div className="flex flex-col gap-4">
            <div className="grid gap-4 sm:grid-cols-2">
                <p className="text-xs text-pretty text-muted-foreground sm:col-span-2">
                    {t(
                        'Payroll suggests the default first: one bank account per currency, one wallet per network.',
                    )}
                </p>
                <fieldset className="grid content-start gap-2">
                    <legend className="mb-1 text-xs text-muted-foreground">
                        {t('Bank transfer')}
                    </legend>
                    {choices.accounts.length === 0 && (
                        <div className="text-muted-foreground">—</div>
                    )}
                    {choices.accounts.map((a) => (
                        <label
                            key={a.id}
                            className="flex cursor-pointer items-center gap-2"
                        >
                            <Checkbox
                                checked={accounts.includes(a.id)}
                                onCheckedChange={(v) => {
                                    setAccounts(
                                        toggle(accounts, a.id, v === true),
                                    );
                                    if (v !== true) {
                                        setDefaultAccounts((d) =>
                                            d.filter((x) => x !== a.id),
                                        );
                                    }
                                }}
                            />
                            <span>
                                <span className="font-mono">{a.currency}</span>{' '}
                                · {a.name}
                                {a.institution && (
                                    <span className="text-muted-foreground">
                                        {' '}
                                        ({a.institution})
                                    </span>
                                )}
                            </span>
                            {accounts.includes(a.id) &&
                                defaultButton(
                                    defaultAccounts.includes(a.id),
                                    () =>
                                        setDefaultAccounts((d) =>
                                            makeDefault(
                                                d,
                                                a.id,
                                                (x) =>
                                                    choices.accounts.find(
                                                        (o) => o.id === x,
                                                    )?.currency === a.currency,
                                            ),
                                        ),
                                )}
                        </label>
                    ))}
                </fieldset>
                <fieldset className="grid content-start gap-2">
                    <legend className="mb-1 text-xs text-muted-foreground">
                        {t('Crypto')}
                    </legend>
                    {choices.wallets.length === 0 && (
                        <div className="text-muted-foreground">—</div>
                    )}
                    {choices.wallets.map((w) => (
                        <label
                            key={w.id}
                            className="flex cursor-pointer items-center gap-2"
                        >
                            <Checkbox
                                checked={wallets.includes(w.id)}
                                onCheckedChange={(v) => {
                                    setWallets(
                                        toggle(wallets, w.id, v === true),
                                    );
                                    if (v !== true) {
                                        setDefaultWallets((d) =>
                                            d.filter((x) => x !== w.id),
                                        );
                                    }
                                }}
                            />
                            <span>
                                {w.network} · {w.label}
                                {w.tokens.length > 0 && (
                                    <span className="text-muted-foreground">
                                        {' '}
                                        ({w.tokens.join(', ')})
                                    </span>
                                )}
                            </span>
                            {wallets.includes(w.id) &&
                                defaultButton(
                                    defaultWallets.includes(w.id),
                                    () =>
                                        setDefaultWallets((d) =>
                                            makeDefault(
                                                d,
                                                w.id,
                                                (x) =>
                                                    choices.wallets.find(
                                                        (o) => o.id === x,
                                                    )?.chain === w.chain,
                                            ),
                                        ),
                                )}
                        </label>
                    ))}
                </fieldset>
            </div>
            <InputError
                message={errors.default_accounts ?? errors.default_wallets}
            />
            <div className="flex gap-2">
                <Button
                    size="sm"
                    disabled={saving}
                    onClick={() =>
                        action.put(
                            entities.paysWith.update(entityId).url,
                            {
                                accounts,
                                wallets,
                                default_accounts: defaultAccounts,
                                default_wallets: defaultWallets,
                            },
                            {
                                onStart: () => setSaving(true),
                                onFinish: () => setSaving(false),
                                onSuccess: onDone,
                            },
                        )
                    }
                >
                    {t('Save')}
                </Button>
                <Button size="sm" variant="ghost" onClick={onDone}>
                    {t('Cancel')}
                </Button>
            </div>
        </div>
    );
}

type EntityTab = { key: string; label: string; count?: number };

/** The company page's own tabs, under the section tabs. */
function EntityTabs({
    tabs,
    current,
    onChange,
}: {
    tabs: EntityTab[];
    current: string;
    onChange: (key: string) => void;
}) {
    return (
        <div role="tablist" className="flex gap-5 overflow-x-auto border-b">
            {tabs.map((x) => {
                const active = x.key === current;

                return (
                    <button
                        key={x.key}
                        type="button"
                        role="tab"
                        aria-selected={active}
                        onClick={() => onChange(x.key)}
                        className={cn(
                            '-mb-px inline-flex h-9 shrink-0 items-center gap-1.5 border-b-2 text-sm font-medium transition-colors outline-none focus-visible:text-foreground',
                            active
                                ? 'border-foreground text-foreground'
                                : 'border-transparent text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {x.label}
                        {!!x.count && (
                            <span className="rounded-full bg-muted px-1.5 text-xs text-muted-foreground tabular-nums">
                                {x.count}
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

function Detail({
    label,
    value,
    className,
}: {
    label: string;
    value: ReactNode;
    className?: string;
}) {
    return (
        <div className={className}>
            <dt className="text-muted-foreground">{label}</dt>
            <dd>{value || '—'}</dd>
        </div>
    );
}

function Period({
    from,
    to,
    active,
}: {
    from: string;
    to: string | null;
    active: boolean;
}) {
    const { t, locale } = useTrans();

    return (
        <>
            {formatDate(from, locale)} –{' '}
            {to ? formatDate(to, locale) : t('present')}
            {!active && (
                <span className="ml-2 text-xs">({t('not current')})</span>
            )}
        </>
    );
}

function EmptyRow({ colSpan, text }: { colSpan: number; text: string }) {
    return (
        <TableRow>
            <TableCell
                colSpan={colSpan}
                className="py-6 text-center text-muted-foreground"
            >
                {text}
            </TableCell>
        </TableRow>
    );
}

EntityShow.layout = {
    breadcrumbs: [{ title: 'Entities', href: entities.index() }],
};
