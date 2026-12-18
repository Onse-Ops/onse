import { Head, Link } from '@inertiajs/react';
import { Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { FilesCard, type FileRow } from '@/components/documents/files-card';
import {
    CounterpartyDialog,
    type CounterpartyDetails,
} from '@/components/finance/counterparty-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import { countryName, formatDate } from '@/lib/intl';
import counterparties from '@/routes/finance/counterparties';
import agreementRoutes from '@/routes/people/agreements';

type Option = { value: string; label: string };

type Props = {
    counterparty: CounterpartyDetails & {
        kindLabel: string;
        archived: boolean;
    };
    documents: FileRow[];
    documentTypes: Option[];
    companies: { id: number; name: string }[];
    kinds: Option[];
    countries: string[];
    canEdit: boolean;
    agreements: {
        id: number;
        title: string;
        entity: string;
        status: string;
        statusLabel: string;
        expiryDate: string | null;
    }[];
    canCreateAgreement: boolean;
};

/**
 * One counterparty: its details and the contracts and papers each of our
 * companies keeps with it (only those of companies the viewer can see).
 */
export default function CounterpartyShow({
    counterparty: c,
    documents,
    documentTypes,
    companies,
    kinds,
    countries,
    canEdit,
    agreements,
    canCreateAgreement,
}: Props) {
    const { t, locale } = useTrans();
    const [company, setCompany] = useState<number | null>(
        companies[0]?.id ?? null,
    );

    const details: [string, string | null][] = [
        [t('Tax ID'), c.taxId],
        [t('Country'), c.country ? countryName(c.country, locale) : null],
        [t('Address'), c.address],
        [t('Email'), c.email],
        [t('Login'), c.login],
        [t('Notes'), c.notes],
    ];

    return (
        <>
            <Head title={c.name} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={c.name}
                    description={c.kindLabel}
                    actions={
                        canEdit && (
                            <CounterpartyDialog
                                kinds={kinds}
                                countries={countries}
                                counterparty={c}
                                trigger={
                                    <Button variant="outline" size="sm">
                                        <Pencil />
                                        {t('Edit')}
                                    </Button>
                                }
                            />
                        )
                    }
                />
                {c.archived && (
                    <div>
                        <Badge variant="secondary">{t('Archived')}</Badge>
                    </div>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Details')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-2">
                            {c.website && (
                                <div>
                                    <dt className="text-muted-foreground">
                                        {t('Website')}
                                    </dt>
                                    <dd>
                                        <a
                                            href={c.website}
                                            target="_blank"
                                            rel="noreferrer noopener"
                                            className="hover:underline"
                                        >
                                            {c.website.replace(
                                                /^https?:\/\//,
                                                '',
                                            )}
                                        </a>
                                    </dd>
                                </div>
                            )}
                            {details
                                .filter(([, v]) => v)
                                .map(([label, value]) => (
                                    <div key={label}>
                                        <dt className="text-muted-foreground">
                                            {label}
                                        </dt>
                                        <dd className="break-words whitespace-pre-line">
                                            {value}
                                        </dd>
                                    </div>
                                ))}
                        </dl>
                    </CardContent>
                </Card>

                {(canCreateAgreement || agreements.length > 0) && (
                    <Card>
                        <CardHeader className="flex flex-row items-start justify-between gap-4">
                            <div className="grid gap-1.5">
                                <CardTitle>{t('Agreements')}</CardTitle>
                                <CardDescription>
                                    {t(
                                        'Contracts signed through Onse. Once everyone has signed, the signed PDF is filed below.',
                                    )}
                                </CardDescription>
                            </div>
                            {canCreateAgreement && (
                                <Button size="sm" asChild>
                                    <Link
                                        href={agreementRoutes.create({
                                            query: { counterparty: c.id },
                                        })}
                                    >
                                        <Plus />
                                        {t('New contract')}
                                    </Link>
                                </Button>
                            )}
                        </CardHeader>
                        <CardContent>
                            {agreements.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    {t('No agreements.')}
                                </p>
                            ) : (
                                <ul className="divide-y text-sm">
                                    {agreements.map((a) => (
                                        <li
                                            key={a.id}
                                            className="flex flex-wrap items-center justify-between gap-2 py-2"
                                        >
                                            <div className="min-w-0">
                                                <Link
                                                    href={agreementRoutes.show(
                                                        a.id,
                                                    )}
                                                    className="font-medium hover:underline"
                                                >
                                                    {a.title}
                                                </Link>
                                                <div className="text-xs text-muted-foreground">
                                                    {a.entity}
                                                    {a.expiryDate &&
                                                        ` · ${t('until :date', { date: formatDate(a.expiryDate, locale) })}`}
                                                </div>
                                            </div>
                                            <Badge
                                                variant={
                                                    a.status === 'signed'
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {a.statusLabel}
                                            </Badge>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </CardContent>
                    </Card>
                )}

                <FilesCard
                    title={t('Contracts and documents')}
                    description={t(
                        'Contracts, NDAs, orders and certificates. Each file belongs to one of our companies and is seen only by people with access to it. Files are stored encrypted.',
                    )}
                    titlePlaceholder={t('e.g. Services agreement 2026')}
                    documents={documents}
                    types={documentTypes}
                    canManage={company !== null}
                    endpoints={{
                        store: counterparties.documents.store.url(c.id),
                        update: (id) => counterparties.documents.update.url(id),
                        destroy: (id) =>
                            counterparties.documents.destroy.url(id),
                    }}
                    uploadData={
                        company !== null ? { entity_id: company } : undefined
                    }
                    uploadControls={
                        companies.length > 1 && (
                            <div className="grid max-w-sm gap-2">
                                <Label htmlFor="cp-doc-company">
                                    {t('Our company')}
                                </Label>
                                <NativeSelect
                                    id="cp-doc-company"
                                    value={company ?? ''}
                                    onChange={(e) =>
                                        setCompany(Number(e.target.value))
                                    }
                                >
                                    {companies.map((e) => (
                                        <option key={e.id} value={e.id}>
                                            {e.name}
                                        </option>
                                    ))}
                                </NativeSelect>
                            </div>
                        )
                    }
                    only={['documents']}
                />
            </div>
        </>
    );
}

CounterpartyShow.layout = {
    breadcrumbs: [{ title: 'Counterparties', href: counterparties.index() }],
};
