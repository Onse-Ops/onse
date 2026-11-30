import { Head, Link, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { formatMonth } from '@/lib/intl';
import { Download } from 'lucide-react';
import type { FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import {
    AgreementsList,
    EngagementsSection,
    PayoutSection,
    type AgreementRow,
    type Engagement,
    type EngagementOptions,
    type Payout,
} from '@/components/people/engagements-section';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { useTrans } from '@/hooks/use-trans';
import { formatAmount } from '@/lib/money';
import { portal } from '@/routes';
import equity from '@/routes/equity';
import payroll from '@/routes/payroll';
import portalRoutes from '@/routes/portal';

type Props = {
    person: {
        id: number;
        name: string;
        legalName: string;
        email: string | null;
        phone: string | null;
    } | null;
    engagements?: Engagement[];
    agreements?: AgreementRow[];
    payout?: Payout;
    engagementOptions?: EngagementOptions;
    pendingSignatures: number;
    grants?: {
        id: number;
        entity: string;
        plan: string;
        type: string;
        quantity: number;
        vested: number;
        unvested: number;
        exercised: number;
        exercisable: number;
        forfeited: number;
    }[];
    payslips?: {
        id: number;
        period: string;
        entity: string;
        currency: string;
        net: string;
        paid: string;
        kind: string;
        hasInvoice: boolean;
        canUploadInvoice: boolean;
    }[];
};

export default function Portal({
    person,
    engagements = [],
    agreements = [],
    payout = null,
    engagementOptions,
    pendingSignatures,
    payslips = [],
    grants = [],
}: Props) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('My portal')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={
                        person
                            ? t('Hello, :name', { name: person.name })
                            : t('My portal')
                    }
                    description={t('Your work, documents and payout details.')}
                />

                {!person ? (
                    <Alert>
                        <AlertDescription>
                            {t(
                                'Your login is not linked to a person record yet. Ask HR to link it.',
                            )}
                        </AlertDescription>
                    </Alert>
                ) : (
                    <>
                        {pendingSignatures > 0 && (
                            <Alert>
                                <AlertDescription>
                                    {t(
                                        'You have :n document(s) to sign — check your email for the signing link.',
                                        { n: pendingSignatures },
                                    )}
                                </AlertDescription>
                            </Alert>
                        )}
                        {engagementOptions && (
                            <EngagementsSection
                                personId={person.id}
                                engagements={engagements}
                                options={engagementOptions}
                                canAdd={false}
                            />
                        )}
                        <AgreementsList
                            personId={person.id}
                            agreements={agreements}
                            canCreate={false}
                        />
                        <Payslips payslips={payslips} />
                        {grants.length > 0 && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>{t('My equity')}</CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <ul className="divide-y text-sm">
                                        {grants.map((g) => (
                                            <li
                                                key={g.id}
                                                className="flex flex-wrap justify-between gap-2 py-2"
                                            >
                                                <Link
                                                    href={equity.grants.show(
                                                        g.id,
                                                    )}
                                                    className="font-medium hover:underline"
                                                >
                                                    {g.plan} · {g.entity}
                                                </Link>
                                                <span className="text-muted-foreground tabular-nums">
                                                    {t(
                                                        ':vested of :total vested',
                                                        {
                                                            vested: g.vested,
                                                            total: g.quantity,
                                                        },
                                                    )}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                </CardContent>
                            </Card>
                        )}
                        <PayoutSection personId={person.id} payout={payout} />
                        <PayoutForm current={payout?.current ?? null} />
                    </>
                )}
            </div>
        </>
    );
}

function Payslips({ payslips }: { payslips: NonNullable<Props['payslips']> }) {
    const { t, locale } = useTrans();

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('My payments')}</CardTitle>
                <CardDescription>
                    {t('Payslips and payment statements for approved payroll.')}
                </CardDescription>
            </CardHeader>
            <CardContent>
                {payslips.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('No payments yet.')}
                    </p>
                ) : (
                    <ul className="divide-y text-sm">
                        {payslips.map((p) => (
                            <li
                                key={p.id}
                                className="flex flex-wrap items-center justify-between gap-2 py-2"
                            >
                                <span>
                                    <span className="font-medium">
                                        {formatMonth(p.period, locale)}
                                    </span>{' '}
                                    <span className="text-muted-foreground">
                                        · {p.entity}
                                    </span>
                                    <span className="block text-xs text-muted-foreground">
                                        {t(':net net, :paid paid', {
                                            net: formatAmount(
                                                p.net,
                                                p.currency,
                                                locale,
                                            ),
                                            paid: formatAmount(
                                                p.paid,
                                                p.currency,
                                                locale,
                                            ),
                                        })}
                                    </span>
                                </span>
                                <span className="flex items-center gap-1">
                                    {p.canUploadInvoice && (
                                        <label className="cursor-pointer text-xs text-muted-foreground hover:underline">
                                            {p.hasInvoice
                                                ? t('Replace invoice')
                                                : t('Attach invoice')}
                                            <input
                                                type="file"
                                                className="sr-only"
                                                accept="application/pdf,image/png,image/jpeg"
                                                onChange={(e) => {
                                                    const file =
                                                        e.target.files?.[0];
                                                    if (file) {
                                                        action.post(
                                                            payroll.lines.invoice.store.url(
                                                                p.id,
                                                            ),
                                                            { invoice: file },
                                                            {
                                                                forceFormData: true,
                                                                preserveScroll: true,
                                                            },
                                                        );
                                                    }
                                                }}
                                            />
                                        </label>
                                    )}
                                    <Button variant="ghost" size="sm" asChild>
                                        <a
                                            href={payroll.lines.payslip.url(
                                                p.id,
                                            )}
                                        >
                                            <Download />
                                            {t('Payslip')}
                                        </a>
                                    </Button>
                                </span>
                            </li>
                        ))}
                    </ul>
                )}
            </CardContent>
        </Card>
    );
}

function PayoutForm({
    current,
}: {
    current: Record<string, string | null> | null;
}) {
    const { t } = useTrans();
    const form = useForm({
        iban: current?.iban ?? '',
        bank_name: current?.bank_name ?? '',
        crypto_address: current?.crypto_address ?? '',
        crypto_network: current?.crypto_network ?? '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(portalRoutes.payout.url(), { preserveScroll: true });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Change payout details')}</CardTitle>
                <CardDescription>
                    {t(
                        'HR confirms the change before it is used for payments.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <Label htmlFor="iban">IBAN</Label>
                        <Input
                            id="iban"
                            className="font-mono"
                            value={form.data.iban}
                            onChange={(e) =>
                                form.setData('iban', e.target.value)
                            }
                        />
                        <InputError message={form.errors.iban} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="bank_name">{t('Bank')}</Label>
                        <Input
                            id="bank_name"
                            value={form.data.bank_name}
                            onChange={(e) =>
                                form.setData('bank_name', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="crypto_address">
                            {t('Crypto address')}
                        </Label>
                        <Input
                            id="crypto_address"
                            className="font-mono"
                            value={form.data.crypto_address}
                            onChange={(e) =>
                                form.setData('crypto_address', e.target.value)
                            }
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="crypto_network">{t('Network')}</Label>
                        <Input
                            id="crypto_network"
                            value={form.data.crypto_network}
                            onChange={(e) =>
                                form.setData('crypto_network', e.target.value)
                            }
                            placeholder="TRON, Ethereum…"
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <Button type="submit" disabled={form.processing}>
                            {t('Send for approval')}
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}

Portal.layout = {
    breadcrumbs: [{ title: 'My portal', href: portal() }],
};
