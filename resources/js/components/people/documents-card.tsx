import { useForm } from '@inertiajs/react';
import { BadgeCheck, FileText, Trash2, Upload } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { CountrySelect } from '@/components/country-select';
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
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { countryName, formatDate } from '@/lib/intl';
import persons from '@/routes/persons';

export type PersonDocumentRow = {
    id: number;
    type: string;
    typeLabel: string;
    number: string | null;
    country: string | null;
    issuedOn: string | null;
    expiresOn: string | null;
    expired: boolean;
    name: string;
    size: number;
    uploadedAt: string;
    verifiedAt: string | null;
    verifiedBy: string | null;
    canDelete: boolean;
};

export type DocumentType = { value: string; label: string };

/**
 * Identity and tax document scans of one person. Used on the person page
 * (HR verifies) and in the portal profile wizard (the person uploads).
 */
export function DocumentsCard({
    personId,
    documents,
    types,
    countries,
    canVerify,
    description,
}: {
    personId: number;
    documents: PersonDocumentRow[];
    types: DocumentType[];
    countries: string[];
    canVerify: boolean;
    description?: string;
}) {
    const { t, locale } = useTrans();

    return (
        <Card>
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2">
                <div className="space-y-1.5">
                    <CardTitle>{t('Documents')}</CardTitle>
                    <CardDescription>
                        {description ??
                            t(
                                'Passport, ID and tax documents. Files are encrypted and visible only to the person and people managers.',
                            )}
                    </CardDescription>
                </div>
                <UploadDocumentDialog
                    personId={personId}
                    types={types}
                    countries={countries}
                />
            </CardHeader>
            <CardContent>
                {documents.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('No documents yet.')}
                    </p>
                ) : (
                    <ul className="divide-y text-sm">
                        {documents.map((d) => (
                            <li
                                key={d.id}
                                className="flex flex-wrap items-center justify-between gap-2 py-3"
                            >
                                <div className="min-w-0">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <a
                                            href={persons.documents.show.url(
                                                d.id,
                                            )}
                                            target="_blank"
                                            rel="noopener"
                                            className="inline-flex items-center gap-1.5 font-medium hover:underline"
                                        >
                                            <FileText className="size-4 shrink-0" />
                                            {d.typeLabel}
                                        </a>
                                        {d.verifiedAt ? (
                                            <Badge variant="positive">
                                                {t('Verified')}
                                            </Badge>
                                        ) : (
                                            <Badge variant="muted">
                                                {t('Not verified')}
                                            </Badge>
                                        )}
                                        {d.expired && (
                                            <Badge variant="negative">
                                                {t('Expired')}
                                            </Badge>
                                        )}
                                    </div>
                                    <div className="mt-0.5 text-xs break-words text-muted-foreground">
                                        {[
                                            d.number &&
                                                t('No. :number', {
                                                    number: d.number,
                                                }),
                                            d.country &&
                                                countryName(d.country, locale),
                                            d.expiresOn &&
                                                t('valid until :date', {
                                                    date: formatDate(
                                                        d.expiresOn,
                                                        locale,
                                                    ),
                                                }),
                                            d.verifiedBy &&
                                                t('verified by :name', {
                                                    name: d.verifiedBy,
                                                }),
                                        ]
                                            .filter(Boolean)
                                            .join(' · ') || d.name}
                                    </div>
                                </div>
                                <div className="flex items-center gap-1">
                                    {canVerify && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() =>
                                                action.post(
                                                    persons.documents.verify.url(
                                                        d.id,
                                                    ),
                                                    {
                                                        verified: !d.verifiedAt,
                                                    },
                                                )
                                            }
                                        >
                                            <BadgeCheck />
                                            {d.verifiedAt
                                                ? t('Unverify')
                                                : t('Verify')}
                                        </Button>
                                    )}
                                    {d.canDelete && (
                                        <ConfirmButton
                                            variant="ghost"
                                            size="sm"
                                            aria-label={t('Remove document')}
                                            title={t('Remove this document?')}
                                            description={t(
                                                'The file is deleted for good.',
                                            )}
                                            confirmLabel={t('Remove document')}
                                            onConfirm={() =>
                                                action.delete(
                                                    persons.documents.destroy.url(
                                                        d.id,
                                                    ),
                                                )
                                            }
                                        >
                                            <Trash2 />
                                        </ConfirmButton>
                                    )}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function UploadDocumentDialog({
    personId,
    types,
    countries,
}: {
    personId: number;
    types: DocumentType[];
    countries: string[];
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm<{
        type: string;
        number: string;
        country: string;
        issued_on: string;
        expires_on: string;
        file: File | null;
    }>({
        type: types[0]?.value ?? 'passport',
        number: '',
        country: '',
        issued_on: '',
        expires_on: '',
        file: null,
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(persons.documents.store.url(personId), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    <Upload />
                    {t('Upload document')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Upload document')}</DialogTitle>
                        <DialogDescription>
                            {t(
                                'A PDF, a scan or a clear phone photo of the page with your photo. Up to 10 MB.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="doc-type">{t('Document')}</Label>
                        <NativeSelect
                            id="doc-type"
                            value={form.data.type}
                            onChange={(e) =>
                                form.setData('type', e.target.value)
                            }
                        >
                            {types.map((ty) => (
                                <option key={ty.value} value={ty.value}>
                                    {ty.label}
                                </option>
                            ))}
                        </NativeSelect>
                        <InputError message={form.errors.type} />
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="doc-number">
                                {t('Document number')}
                            </Label>
                            <Input
                                id="doc-number"
                                className="font-mono"
                                autoComplete="off"
                                value={form.data.number}
                                onChange={(e) =>
                                    form.setData('number', e.target.value)
                                }
                            />
                            <InputError message={form.errors.number} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="doc-country">
                                {t('Issuing country')}
                            </Label>
                            <CountrySelect
                                id="doc-country"
                                codes={countries}
                                value={form.data.country}
                                onChange={(v) => form.setData('country', v)}
                            />
                            <InputError message={form.errors.country} />
                        </div>
                        <div className="grid min-w-0 gap-2">
                            <Label htmlFor="doc-issued">{t('Issued on')}</Label>
                            <Input
                                id="doc-issued"
                                type="date"
                                className="w-full min-w-0 appearance-none"
                                value={form.data.issued_on}
                                onChange={(e) =>
                                    form.setData('issued_on', e.target.value)
                                }
                            />
                            <InputError message={form.errors.issued_on} />
                        </div>
                        <div className="grid min-w-0 gap-2">
                            <Label htmlFor="doc-expires">
                                {t('Valid until')}
                            </Label>
                            <Input
                                id="doc-expires"
                                type="date"
                                className="w-full min-w-0 appearance-none"
                                value={form.data.expires_on}
                                onChange={(e) =>
                                    form.setData('expires_on', e.target.value)
                                }
                            />
                            <InputError message={form.errors.expires_on} />
                        </div>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="doc-file">{t('File')}</Label>
                        <Input
                            id="doc-file"
                            type="file"
                            accept="application/pdf,image/jpeg,image/png,image/webp,image/heic,image/heif,.heic,.heif"
                            onChange={(e) =>
                                form.setData(
                                    'file',
                                    e.target.files?.[0] ?? null,
                                )
                            }
                            required
                        />
                        <InputError message={form.errors.file} />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('Upload')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
