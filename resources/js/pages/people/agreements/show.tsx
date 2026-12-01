import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Ban, Download, Pencil, Send, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { HistoryButton } from '@/components/activity/activity-card';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatDateTime } from '@/lib/format';
import { formatDate } from '@/lib/intl';
import agreements from '@/routes/people/agreements';
import persons from '@/routes/persons';

type Props = {
    agreement: {
        id: number;
        title: string;
        type: string;
        typeLabel: string;
        status: string;
        statusLabel: string;
        person: { id: number; name: string };
        entity: { id: number; code: string; name: string };
        engagement: string | null;
        effectiveDate: string | null;
        expiryDate: string | null;
        autoRenew: boolean;
        sequential: boolean;
        generated: boolean;
        hasDocument: boolean;
        documentSha256: string | null;
        signedSha256: string | null;
        hasSigned: boolean;
        voidReason: string | null;
        createdBy: string | null;
        sentAt: string | null;
        completedAt: string | null;
        signers: {
            id: number;
            position: number;
            role: string;
            name: string;
            email: string;
            status: string;
            viewedAt: string | null;
            signedAt: string | null;
            declinedReason: string | null;
        }[];
        events: {
            id: number;
            event: string;
            signer: string | null;
            ip: string | null;
            at: string;
        }[];
    };
    canManage: boolean;
};

export default function AgreementShow({ agreement: a, canManage }: Props) {
    const { t, locale } = useTrans();
    const errors = usePage().props.errors as Record<string, string>;
    const draft = a.status === 'draft';
    const open = a.status === 'sent' || a.status === 'partially_signed';
    const signerStatus: Record<string, string> = {
        waiting: t('Waiting'),
        pending: t('To sign'),
        signed: t('Signed'),
        declined: t('Declined'),
    };

    return (
        <>
            <Head title={a.title} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={a.title}
                    description={`${a.typeLabel} · ${a.entity.code}`}
                    actions={
                        <>
                            <HistoryButton subject={`Agreement:${a.id}`} />
                            {a.hasDocument && (
                                <Button variant="outline" asChild>
                                    <a href={agreements.download.url(a.id)}>
                                        <Download />
                                        {t('Document')}
                                    </a>
                                </Button>
                            )}
                            {a.hasSigned && (
                                <Button variant="outline" asChild>
                                    <a
                                        href={agreements.download.url(a.id, {
                                            query: { signed: 1 },
                                        })}
                                    >
                                        <Download />
                                        {a.generated
                                            ? t('Signed PDF')
                                            : t('Signature certificate')}
                                    </a>
                                </Button>
                            )}
                            {canManage && draft && (
                                <>
                                    <Button variant="outline" asChild>
                                        <Link href={agreements.edit(a.id)}>
                                            <Pencil />
                                            {t('Edit')}
                                        </Link>
                                    </Button>
                                    <Button
                                        onClick={() =>
                                            action.post(
                                                agreements.send.url(a.id),
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        <Send />
                                        {t('Send for signature')}
                                    </Button>
                                    <ConfirmButton
                                        title={t('Delete this draft?')}
                                        confirmLabel={t('Delete')}
                                        onConfirm={() =>
                                            action.delete(
                                                agreements.destroy.url(a.id),
                                            )
                                        }
                                    >
                                        <Trash2 />
                                    </ConfirmButton>
                                </>
                            )}
                            {canManage && (open || draft) && (
                                <VoidDialog id={a.id} />
                            )}
                        </>
                    }
                />
                <InputError
                    message={
                        errors.agreement ?? errors.signers ?? errors.document
                    }
                />

                <div className="flex flex-wrap items-center gap-3 text-sm">
                    <Badge
                        variant={
                            a.status === 'signed' ? 'secondary' : 'outline'
                        }
                    >
                        {a.statusLabel}
                    </Badge>
                    <Link
                        href={persons.show(a.person.id)}
                        className="hover:underline"
                    >
                        {a.person.name}
                    </Link>
                    {a.engagement && (
                        <span className="text-muted-foreground">
                            {a.engagement}
                        </span>
                    )}
                    {a.effectiveDate && (
                        <span className="text-muted-foreground">
                            {t('from :date', {
                                date: formatDate(a.effectiveDate, locale),
                            })}
                        </span>
                    )}
                    {a.expiryDate && (
                        <span className="text-muted-foreground">
                            {t('until :date', {
                                date: formatDate(a.expiryDate, locale),
                            })}
                        </span>
                    )}
                    {a.voidReason && (
                        <span className="text-destructive">
                            {t('Void: :reason', { reason: a.voidReason })}
                        </span>
                    )}
                </div>

                {draft && a.generated && canManage && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Preview')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            {/* Sandboxed: template HTML never runs scripts in the app. */}
                            <iframe
                                title={t('Preview')}
                                sandbox=""
                                src={agreements.preview.url(a.id)}
                                className="h-[480px] w-full rounded-md border bg-white"
                            />
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Signers')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>#</TableHead>
                                    <TableHead>{t('Signer')}</TableHead>
                                    <TableHead>{t('Status')}</TableHead>
                                    <TableHead className="w-28" />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {a.signers.map((s) => (
                                    <TableRow key={s.id}>
                                        <TableCell className="tabular-nums">
                                            {s.position}
                                        </TableCell>
                                        <TableCell>
                                            {s.name}{' '}
                                            <span className="text-xs text-muted-foreground">
                                                {s.role === 'company'
                                                    ? t('for the company')
                                                    : ''}
                                            </span>
                                            <div className="text-xs text-muted-foreground">
                                                {s.email}
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            <Badge
                                                variant={
                                                    s.status === 'signed'
                                                        ? 'secondary'
                                                        : 'outline'
                                                }
                                            >
                                                {signerStatus[s.status] ??
                                                    s.status}
                                            </Badge>
                                            {s.signedAt && (
                                                <div className="text-xs text-muted-foreground">
                                                    {formatDateTime(
                                                        s.signedAt,
                                                        locale,
                                                    )}
                                                </div>
                                            )}
                                            {s.declinedReason && (
                                                <div className="text-xs text-destructive">
                                                    {s.declinedReason}
                                                </div>
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right">
                                            {canManage &&
                                                open &&
                                                s.status === 'pending' && (
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() =>
                                                            action.post(
                                                                agreements.remind.url(
                                                                    {
                                                                        agreement:
                                                                            a.id,
                                                                        signer: s.id,
                                                                    },
                                                                ),
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        {t('Remind')}
                                                    </Button>
                                                )}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </CardContent>
                </Card>

                {canManage && a.events.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Audit trail')}</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {a.documentSha256 && (
                                <p className="text-xs text-muted-foreground">
                                    SHA-256{' '}
                                    <span className="font-mono break-all">
                                        {a.documentSha256}
                                    </span>
                                </p>
                            )}
                            <ul className="space-y-1 text-sm">
                                {a.events.map((e) => (
                                    <li
                                        key={e.id}
                                        className="flex flex-wrap gap-2"
                                    >
                                        <span className="text-muted-foreground tabular-nums">
                                            {formatDateTime(e.at, locale)}
                                        </span>
                                        <span className="font-mono text-xs">
                                            {e.event}
                                        </span>
                                        {e.signer && <span>{e.signer}</span>}
                                        {e.ip && (
                                            <span className="text-xs text-muted-foreground">
                                                {e.ip}
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}
            </div>
        </>
    );
}

function VoidDialog({ id }: { id: number }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(agreements.void.url(id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline">
                    <Ban />
                    {t('Void')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Void this agreement?')}</DialogTitle>
                    </DialogHeader>
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Signing links stop working. The agreement stays on record as void.',
                        )}
                    </p>
                    <div className="grid gap-2">
                        <Label htmlFor="void-reason">{t('Reason')}</Label>
                        <Input
                            id="void-reason"
                            value={form.data.reason}
                            onChange={(e) =>
                                form.setData('reason', e.target.value)
                            }
                            required
                        />
                        <InputError message={form.errors.reason} />
                    </div>
                    <DialogFooter>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={form.processing}
                        >
                            {t('Void')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

AgreementShow.layout = {
    breadcrumbs: [{ title: 'Agreements', href: agreements.index() }],
};
