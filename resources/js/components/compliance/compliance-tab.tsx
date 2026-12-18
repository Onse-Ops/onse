import { Link, usePage } from '@inertiajs/react';
import { Download, Mail, Settings2, Upload } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import {
    DocumentList,
    UploadDocumentDialog,
    type DocumentType,
    type PersonDocumentRow,
} from '@/components/people/documents-card';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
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
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDate } from '@/lib/intl';
import complianceSettings from '@/routes/compliance/settings';
import compliance from '@/routes/holding/entities/compliance';
import persons from '@/routes/persons';

type Status = 'ok' | 'pending' | 'expired' | 'missing';

export type ComplianceParty = {
    person: {
        id: number;
        name: string;
        legalName: string;
        canOpen: boolean;
        archived: boolean;
    };
    officerRoles: string[];
    owner: {
        percent: string;
        direct: boolean;
        /** Companies between the person and this one; null = not visible to you. */
        chains: (string | null)[][];
    } | null;
    status: Status;
    requirements: {
        key: string;
        label: string;
        status: Status;
        documentIds: number[];
    }[];
    documents: PersonDocumentRow[];
    canRequest: boolean;
    lastRequestedAt: string | null;
};

export type ComplianceData = {
    threshold: number;
    parties: ComplianceParty[];
    canManage: boolean;
    documentTypes: DocumentType[];
    countries: string[];
};

/** The document type to suggest when uploading for a requirement. */
const TYPE_FOR: Record<string, string> = {
    identity: 'passport',
    proof_of_address: 'proof_of_address',
    source_of_funds: 'source_of_funds',
    source_of_wealth: 'source_of_wealth',
    bank_reference: 'bank_reference',
    tax_certificate: 'tax_certificate',
    cv: 'cv',
};

function useStatusLabels() {
    const { t } = useTrans();

    return {
        ok: t('Complete'),
        pending: t('Awaiting verification'),
        expired: t('Expired'),
        missing: t('Missing'),
    } satisfies Record<Status, string>;
}

const VARIANT: Record<Status, 'positive' | 'info' | 'warning' | 'negative'> = {
    ok: 'positive',
    pending: 'info',
    expired: 'warning',
    missing: 'negative',
};

/**
 * A company's officers and beneficial owners, what each must provide and
 * how far they are. Files are those of the person page, encrypted at rest.
 */
export function ComplianceTab({
    entity,
    data,
}: {
    entity: { id: number; name: string };
    data: ComplianceData;
}) {
    const { t } = useTrans();
    const { auth } = usePage().props;
    const labels = useStatusLabels();
    const counts = data.parties.reduce<Record<Status, number>>(
        (acc, p) => ({ ...acc, [p.status]: acc[p.status] + 1 }),
        { ok: 0, pending: 0, expired: 0, missing: 0 },
    );

    return (
        <div className="grid gap-4">
            <Card>
                <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2">
                    <div className="space-y-1.5">
                        <CardTitle>
                            {t('Officers and beneficial owners')}
                        </CardTitle>
                        <CardDescription>
                            {t(
                                'Everyone who runs the company, and everyone who holds :threshold% or more of it, directly or through other companies. Files are encrypted.',
                                { threshold: data.threshold },
                            )}
                        </CardDescription>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {auth.can['compliance.manage:global'] && (
                            <Button variant="ghost" size="sm" asChild>
                                <Link href={complianceSettings.edit()}>
                                    <Settings2 />
                                    {t('Requirements')}
                                </Link>
                            </Button>
                        )}
                        {data.parties.length > 0 && (
                            <ExportDialog entityId={entity.id} />
                        )}
                    </div>
                </CardHeader>
                {data.parties.length > 0 && (
                    <CardContent className="flex flex-wrap gap-2 text-sm">
                        {(Object.keys(counts) as Status[])
                            .filter((s) => counts[s] > 0)
                            .map((s) => (
                                <Badge key={s} variant={VARIANT[s]}>
                                    {labels[s]}: {counts[s]}
                                </Badge>
                            ))}
                    </CardContent>
                )}
            </Card>

            {data.parties.length === 0 ? (
                <p className="px-1 text-sm text-muted-foreground">
                    {t(
                        'No officers or beneficial owners on record. Add them on the Officers and Ownership tabs.',
                    )}
                </p>
            ) : (
                data.parties.map((party) => (
                    <PartyCard
                        key={party.person.id}
                        entity={entity}
                        party={party}
                        data={data}
                    />
                ))
            )}
        </div>
    );
}

function PartyCard({
    entity,
    party,
    data,
}: {
    entity: { id: number; name: string };
    party: ComplianceParty;
    data: ComplianceData;
}) {
    const { t, locale } = useTrans();
    const labels = useStatusLabels();
    const { person, owner } = party;

    const roles = [
        ...party.officerRoles,
        owner &&
            (owner.direct
                ? t('Owner :percent%', { percent: owner.percent })
                : t('Owner :percent% (incl. indirect)', {
                      percent: owner.percent,
                  })),
    ].filter(Boolean);

    const chains = owner?.chains.filter((c) => c.length > 0) ?? [];

    return (
        <Card>
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2">
                <div className="min-w-0 space-y-1.5">
                    <CardTitle className="flex flex-wrap items-center gap-2">
                        {person.canOpen ? (
                            <Link
                                href={persons.show(person.id)}
                                className="hover:underline"
                            >
                                {person.name}
                            </Link>
                        ) : (
                            person.name
                        )}
                        <Badge variant={VARIANT[party.status]}>
                            {labels[party.status]}
                        </Badge>
                        {person.archived && (
                            <Badge variant="muted">{t('Archived')}</Badge>
                        )}
                    </CardTitle>
                    <CardDescription>
                        {roles.join(' · ')}
                        {chains.length > 0 && (
                            <span className="block">
                                {t('Through: :chains', {
                                    chains: chains
                                        .map((c) =>
                                            c
                                                .map(
                                                    (name) =>
                                                        name ??
                                                        t('another company'),
                                                )
                                                .join(' → '),
                                        )
                                        .join('; '),
                                })}
                            </span>
                        )}
                    </CardDescription>
                </div>
                {data.canManage && (
                    <div className="flex flex-wrap gap-2">
                        {party.canRequest && (
                            <ConfirmButton
                                variant="outline"
                                size="sm"
                                title={t('Ask :name for documents?', {
                                    name: person.name,
                                })}
                                description={t(
                                    'They get an email listing what is missing or expired, with a link to upload it. Once a day at most.',
                                )}
                                confirmLabel={t('Send request')}
                                onConfirm={() =>
                                    action.post(
                                        compliance.request.url(entity.id),
                                        {
                                            person_id: person.id,
                                        },
                                    )
                                }
                            >
                                <Mail />
                                {t('Request documents')}
                            </ConfirmButton>
                        )}
                        <UploadDocumentDialog
                            personId={person.id}
                            types={data.documentTypes}
                            countries={data.countries}
                            entity={entity}
                            defaultType={
                                TYPE_FOR[
                                    party.requirements.find(
                                        (r) => r.status !== 'ok',
                                    )?.key ?? ''
                                ]
                            }
                            trigger={
                                <Button variant="outline" size="sm">
                                    <Upload />
                                    {t('Upload for them')}
                                </Button>
                            }
                        />
                    </div>
                )}
            </CardHeader>
            <CardContent className="grid gap-4">
                {party.requirements.length > 0 && (
                    <ul className="flex flex-wrap gap-2 text-sm">
                        {party.requirements.map((r) => (
                            <li
                                key={r.key}
                                className="flex items-center gap-2 rounded-md border px-2 py-1"
                            >
                                <span>{r.label}</span>
                                <Badge variant={VARIANT[r.status]}>
                                    {labels[r.status]}
                                </Badge>
                            </li>
                        ))}
                    </ul>
                )}
                {party.lastRequestedAt && (
                    <p className="text-xs text-muted-foreground">
                        {t('Last asked on :date', {
                            date: formatDate(party.lastRequestedAt, locale),
                        })}
                    </p>
                )}
                <DocumentList documents={party.documents} />
            </CardContent>
        </Card>
    );
}

/** Laravel's XSRF cookie, sent back as a header (as Inertia does). */
function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * The pack as a ZIP, fetched and saved by the browser. With a password the
 * ZIP is AES-256 encrypted; the password is never kept after the request.
 */
function ExportDialog({ entityId }: { entityId: number }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const [password, setPassword] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const tooShort = password.length > 0 && password.length < 12;

    const download = async (e: FormEvent) => {
        e.preventDefault();
        if (tooShort || busy) {
            return;
        }
        setBusy(true);
        setError(null);
        try {
            const response = await fetch(compliance.export.url(entityId), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify(password ? { password } : {}),
            });
            if (!response.ok) {
                const body = await response.json().catch(() => null);
                const first = body?.errors
                    ? (Object.values(body.errors)[0] as string[])[0]
                    : null;
                setError(first ?? t('The download failed.'));

                return;
            }
            const name =
                /filename="?([^";]+)"?/.exec(
                    response.headers.get('Content-Disposition') ?? '',
                )?.[1] ?? 'compliance.zip';
            const url = URL.createObjectURL(await response.blob());
            const link = document.createElement('a');
            link.href = url;
            link.download = name;
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 10_000);
            setPassword('');
            setOpen(false);
        } catch {
            setError(t('The download failed.'));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(v) => {
                setOpen(v);
                if (!v) {
                    setPassword('');
                    setError(null);
                }
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    <Download />
                    {t('Download pack')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={download} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {t('Download compliance pack')}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'A ZIP with a summary and every current document of the officers and beneficial owners. The download is recorded in the activity log.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="pack-password">
                            {t('Password')}{' '}
                            <span className="font-normal text-muted-foreground">
                                ({t('recommended')})
                            </span>
                        </Label>
                        <Input
                            id="pack-password"
                            type="password"
                            autoComplete="new-password"
                            value={password}
                            onChange={(e) => setPassword(e.target.value)}
                        />
                        <p
                            className={
                                tooShort
                                    ? 'text-xs text-destructive'
                                    : 'text-xs text-muted-foreground'
                            }
                        >
                            {t(
                                'At least 12 characters. The ZIP is then AES-256 encrypted: send the password another way than the file.',
                            )}
                        </p>
                        <InputError message={error ?? undefined} />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={tooShort || busy}>
                            {busy ? <Spinner /> : <Download />}
                            {password
                                ? t('Download encrypted ZIP')
                                : t('Download ZIP')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
