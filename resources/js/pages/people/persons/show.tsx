import { Head, Link, usePage, router } from '@inertiajs/react';
import { Archive, ArchiveRestore, Pencil, Trash2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import {
    AgreementsList,
    EngagementsSection,
    PayoutSection,
    type AgreementRow,
    type Engagement,
    type EngagementOptions,
    type Payout,
} from '@/components/people/engagements-section';
import { PageHeader } from '@/components/admin/page-header';
import { ActivityCard } from '@/components/activity/activity-card';
import type { ActivityRow } from '@/components/activity/activity-list';
import {
    DocumentsCard,
    type DocumentType,
    type PersonDocumentRow,
} from '@/components/people/documents-card';
import {
    ProfileProgress,
    type ProfileSummary,
} from '@/components/people/profile-progress';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import {
    TimeOffCard,
    type Option,
    type PersonTimeOff,
} from '@/components/people/time-off';
import { useTrans } from '@/hooks/use-trans';
import { countryName, formatDate, formatPercent } from '@/lib/intl';
import { cn } from '@/lib/utils';
import entities from '@/routes/holding/entities';
import persons from '@/routes/persons';

type EntityRef = { id: number; code: string; name: string };

type Props = {
    person: {
        id: number;
        name: string;
        legal_name: string;
        preferred_name: string | null;
        email: string | null;
        phone: string | null;
        citizenship: string | null;
        tax_residency: string | null;
        notes: string | null;
        emergency_contact?: string | null;
        date_of_birth?: string | null;
        tax_id?: string | null;
        address?: string | null;
        archived: boolean;
        user: { id: number; name: string; email: string } | null;
    };
    /** Null while its module is off, like the other parts below. */
    roles:
        | {
              id: number;
              entity: EntityRef;
              roleLabel: string;
              title: string | null;
              canSign: boolean;
              effectiveFrom: string;
              effectiveTo: string | null;
              isActive: boolean;
          }[]
        | null;
    shareholdings:
        | {
              id: number;
              entity: EntityRef;
              percentage: string;
              shareClass: string | null;
              effectiveFrom: string;
              effectiveTo: string | null;
              isActive: boolean;
          }[]
        | null;
    canManage: boolean;
    canDelete: boolean;
    engagements: Engagement[];
    agreements: AgreementRow[] | null;
    payout: Payout;
    timeOff: PersonTimeOff | null;
    timeOffTypes: Option[];
    engagementOptions: EngagementOptions | null;
    canCreateAgreement: boolean;
    documents: PersonDocumentRow[] | null;
    documentTypes: DocumentType[];
    countries: string[];
    profile: ProfileSummary | null;
    activity: ActivityRow[];
};

export default function PersonShow({
    person,
    roles,
    shareholdings,
    canManage,
    canDelete,
    engagements,
    agreements,
    payout,
    timeOff,
    timeOffTypes,
    engagementOptions,
    canCreateAgreement,
    documents,
    documentTypes,
    countries,
    profile,
    activity,
}: Props) {
    const { t, locale } = useTrans();
    const errors = usePage().props.errors as Record<string, string>;
    const period = (from: string, to: string | null) =>
        `${formatDate(from, locale)} – ${to ? formatDate(to, locale) : t('present')}`;

    return (
        <>
            <Head title={person.name} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={person.name}
                    description={
                        person.preferred_name ? person.legal_name : undefined
                    }
                    actions={
                        canManage && (
                            <>
                                <Button variant="outline" asChild>
                                    <Link href={persons.edit(person.id)}>
                                        <Pencil />
                                        {t('Edit')}
                                    </Link>
                                </Button>
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        router.post(
                                            persons.archive.url(person.id),
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {person.archived ? (
                                        <ArchiveRestore />
                                    ) : (
                                        <Archive />
                                    )}
                                    {person.archived
                                        ? t('Restore')
                                        : t('Archive')}
                                </Button>
                                {canDelete && (
                                    <ConfirmButton
                                        title={t('Delete this person?')}
                                        description={t(
                                            'This cannot be undone.',
                                        )}
                                        confirmLabel={t('Delete')}
                                        onConfirm={() =>
                                            router.delete(
                                                persons.destroy.url(person.id),
                                            )
                                        }
                                    >
                                        <Trash2 />
                                        {t('Delete')}
                                    </ConfirmButton>
                                )}
                            </>
                        )
                    }
                />
                <InputError message={errors.person} />
                <InputError
                    message={errors.engagement ?? errors.compensation}
                />
                {person.archived && (
                    <Badge variant="outline">{t('Archived')}</Badge>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Details')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid gap-x-8 gap-y-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                            <Detail
                                label={t('Legal name')}
                                value={person.legal_name}
                            />
                            <Detail
                                label={t('Email address')}
                                value={person.email}
                            />
                            <Detail label={t('Phone')} value={person.phone} />
                            <Detail
                                label={t('Citizenship')}
                                value={countryName(person.citizenship, locale)}
                            />
                            <Detail
                                label={t('Tax residency')}
                                value={countryName(
                                    person.tax_residency,
                                    locale,
                                )}
                            />
                            <Detail
                                label={t('Login')}
                                value={
                                    person.user
                                        ? `${person.user.name} (${person.user.email})`
                                        : null
                                }
                            />
                            {canManage && (
                                <>
                                    <Detail
                                        label={t('Date of birth')}
                                        value={formatDate(
                                            person.date_of_birth,
                                            locale,
                                        )}
                                    />
                                    <Detail
                                        label={t('Tax ID')}
                                        value={person.tax_id}
                                    />
                                    <Detail
                                        label={t('Address')}
                                        value={person.address}
                                        className="whitespace-pre-line sm:col-span-2"
                                    />
                                    <Detail
                                        label={t('Emergency contact')}
                                        value={person.emergency_contact}
                                        className="whitespace-pre-line"
                                    />
                                </>
                            )}
                        </dl>
                        {person.notes && (
                            <p className="mt-4 text-sm whitespace-pre-line text-muted-foreground">
                                {person.notes}
                            </p>
                        )}
                    </CardContent>
                </Card>

                {profile && !profile.complete && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Profile')}</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-2">
                            <ProfileProgress profile={profile} />
                            <p className="text-xs text-muted-foreground">
                                {person.user
                                    ? t(
                                          'They can fill in the rest themselves: My portal → Complete your profile.',
                                      )
                                    : t(
                                          'Link a login to let them fill in the rest themselves in the portal.',
                                      )}
                            </p>
                        </CardContent>
                    </Card>
                )}
                {documents && (
                    <DocumentsCard
                        personId={person.id}
                        documents={documents}
                        types={documentTypes}
                        countries={countries}
                    />
                )}

                {engagementOptions && (
                    <EngagementsSection
                        personId={person.id}
                        engagements={engagements}
                        options={engagementOptions}
                        canAdd={
                            canManage || engagementOptions.entities.length > 0
                        }
                    />
                )}
                {agreements && (
                    <AgreementsList
                        personId={person.id}
                        agreements={agreements}
                        canCreate={canCreateAgreement}
                    />
                )}
                {timeOff && (
                    <TimeOffCard
                        data={timeOff}
                        types={timeOffTypes}
                        personId={person.id}
                    />
                )}
                <PayoutSection personId={person.id} payout={payout} />

                {roles && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Roles in entities')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Entity')}</TableHead>
                                        <TableHead>{t('Role')}</TableHead>
                                        <TableHead>{t('Signing')}</TableHead>
                                        <TableHead>{t('Period')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {roles.length === 0 && (
                                        <TableRow>
                                            <TableCell
                                                colSpan={4}
                                                className="py-6 text-center text-muted-foreground"
                                            >
                                                {t('No roles.')}
                                            </TableCell>
                                        </TableRow>
                                    )}
                                    {roles.map((r) => (
                                        <TableRow
                                            key={r.id}
                                            className={cn(
                                                !r.isActive &&
                                                    'text-muted-foreground',
                                            )}
                                        >
                                            <TableCell>
                                                <Link
                                                    href={entities.show(
                                                        r.entity.id,
                                                    )}
                                                    className="hover:underline"
                                                >
                                                    <span className="font-mono">
                                                        {r.entity.code}
                                                    </span>{' '}
                                                    — {r.entity.name}
                                                </Link>
                                            </TableCell>
                                            <TableCell>
                                                {r.roleLabel}
                                                {r.title && (
                                                    <div className="text-xs text-muted-foreground">
                                                        {r.title}
                                                    </div>
                                                )}
                                            </TableCell>
                                            <TableCell>
                                                {r.canSign ? (
                                                    <Badge variant="secondary">
                                                        {t('Can sign')}
                                                    </Badge>
                                                ) : (
                                                    '—'
                                                )}
                                            </TableCell>
                                            <TableCell className="whitespace-nowrap">
                                                {period(
                                                    r.effectiveFrom,
                                                    r.effectiveTo,
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>
                )}

                {shareholdings && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Shareholdings')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Entity')}</TableHead>
                                        <TableHead>{t('Share')}</TableHead>
                                        <TableHead>
                                            {t('Share class')}
                                        </TableHead>
                                        <TableHead>{t('Period')}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shareholdings.length === 0 && (
                                        <TableRow>
                                            <TableCell
                                                colSpan={4}
                                                className="py-6 text-center text-muted-foreground"
                                            >
                                                {t('No shareholdings.')}
                                            </TableCell>
                                        </TableRow>
                                    )}
                                    {shareholdings.map((s) => (
                                        <TableRow
                                            key={s.id}
                                            className={cn(
                                                !s.isActive &&
                                                    'text-muted-foreground',
                                            )}
                                        >
                                            <TableCell>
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
                                                {period(
                                                    s.effectiveFrom,
                                                    s.effectiveTo,
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>
                )}
                <ActivityCard rows={activity} query={{ person: person.id }} />
            </div>
        </>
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

PersonShow.layout = {
    breadcrumbs: [{ title: 'Directory', href: persons.index() }],
};
