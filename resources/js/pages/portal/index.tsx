import { Head, Link, router } from '@inertiajs/react';
import { action } from '@/lib/action';
import { formatDate, formatMonth } from '@/lib/intl';
import { Badge } from '@/components/ui/badge';
import {
    CircleCheck,
    Download,
    FileSignature,
    PenLine,
    UserPen,
} from 'lucide-react';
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
import { ActivityCard } from '@/components/activity/activity-card';
import type { ActivityRow } from '@/components/activity/activity-list';
import {
    PayoutForm,
    type PayoutOptions,
} from '@/components/people/payout-form';
import {
    ProfileProgress,
    type ProfileSummary,
} from '@/components/people/profile-progress';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    LeaveRow,
    TimeOffCard,
    dateRange,
    type LeaveItem,
    type Option,
    type PersonTimeOff,
} from '@/components/people/time-off';
import { useTrans } from '@/hooks/use-trans';
import { formatAmount } from '@/lib/money';
import { portal } from '@/routes';
import { calendar } from '@/routes/people';
import equity from '@/routes/equity';
import payroll from '@/routes/payroll';
import postingRules from '@/routes/finance/rules';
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
    /** Null while the module is off, as are the other parts below. */
    agreements?: AgreementRow[] | null;
    payout?: Payout;
    payoutOptions: PayoutOptions | null;
    engagementOptions?: EngagementOptions | null;
    timeOff?: PersonTimeOff | null;
    timeOffTypes?: Option[];
    comingUp: ComingUpItem[];
    toDecide: LeaveItem[];
    toSign: { id: number; title: string; entity: string; role: string }[];
    profile: ProfileSummary | null;
    activity: ActivityRow[];
    recordings: Recordings;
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
    payslips?:
        | {
              id: number;
              period: string;
              entity: string;
              currency: string;
              net: string;
              paid: string;
              kind: string;
              hasInvoice: boolean;
              canUploadInvoice: boolean;
          }[]
        | null;
};

type Recordings = {
    rules: {
        id: number;
        name: string;
        description: string | null;
        entity: string;
    }[];
    sent: {
        id: number;
        date: string;
        description: string;
        status: 'waiting' | 'posted' | 'reversed';
    }[];
};

export default function Portal({
    person,
    engagements = [],
    agreements = [],
    payout = null,
    payoutOptions,
    engagementOptions,
    toSign,
    profile,
    activity,
    payslips = [],
    grants = [],
    timeOff = null,
    timeOffTypes = [],
    comingUp,
    toDecide,
    recordings,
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

                {(recordings.rules.length > 0 ||
                    recordings.sent.length > 0) && (
                    <RecordingsCard data={recordings} />
                )}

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
                        {toSign.length > 0 && <ToSignCard items={toSign} />}
                        {toDecide.length > 0 && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>
                                        {t(
                                            'Time off waiting for your decision',
                                        )}
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <ul className="divide-y">
                                        {toDecide.map((r) => (
                                            <LeaveRow key={r.id} item={r} />
                                        ))}
                                    </ul>
                                </CardContent>
                            </Card>
                        )}
                        {profile && <ProfileCard profile={profile} />}
                        {comingUp.length > 0 && (
                            <ComingUpCard items={comingUp} />
                        )}
                        {timeOff && (
                            <TimeOffCard data={timeOff} types={timeOffTypes} />
                        )}
                        {engagementOptions && (
                            <EngagementsSection
                                personId={person.id}
                                engagements={engagements}
                                options={engagementOptions}
                                canAdd={false}
                            />
                        )}
                        {agreements && (
                            <AgreementsList
                                personId={person.id}
                                agreements={agreements}
                                canCreate={false}
                            />
                        )}
                        {payslips && <Payslips payslips={payslips} />}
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
                        {payoutOptions && (
                            <PayoutForm
                                current={payout?.current ?? null}
                                options={payoutOptions}
                            />
                        )}
                        <ActivityCard
                            rows={activity}
                            title={t('My activity')}
                            description={t(
                                'Changes to your records, contracts and pay, and what you did.',
                            )}
                        />
                    </>
                )}
            </div>
        </>
    );
}

type ComingUpItem =
    | LeaveItem
    | {
          kind: 'birthday';
          person: { id: number; name: string };
          start: string;
          end: string;
      }
    | { kind: 'holiday'; name: string; start: string; end: string }
    | {
          kind: 'event';
          id: number;
          title: string;
          time: string | null;
          start: string;
          end: string;
      };

/** The next two weeks: who's away, birthdays, holidays, company events. */
/** Posting rules shared with this person, and what they sent to finance. */
function RecordingsCard({ data }: { data: Recordings }) {
    const { t, locale } = useTrans();
    const status = {
        waiting: t('Waiting for finance'),
        posted: t('In the books'),
        reversed: t('Cancelled'),
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Record for finance')}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4 text-sm">
                {data.rules.length > 0 && (
                    <ul className="divide-y">
                        {data.rules.map((r) => (
                            <li
                                key={r.id}
                                className="flex items-center justify-between gap-3 py-2"
                            >
                                <div>
                                    <div className="font-medium">{r.name}</div>
                                    <div className="text-xs text-muted-foreground">
                                        {[r.entity, r.description]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </div>
                                </div>
                                <Button size="sm" variant="outline" asChild>
                                    <Link
                                        href={postingRules.entries.create(r.id)}
                                    >
                                        {t('Record')}
                                    </Link>
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
                {data.sent.length > 0 && (
                    <div>
                        <p className="font-medium">{t('Sent by you')}</p>
                        <ul className="divide-y">
                            {data.sent.map((e) => (
                                <li
                                    key={e.id}
                                    className="flex items-center justify-between gap-3 py-2"
                                >
                                    <span>
                                        {formatDate(e.date, locale)} ·{' '}
                                        {e.description}
                                    </span>
                                    <Badge variant="outline">
                                        {status[e.status]}
                                    </Badge>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

function ComingUpCard({ items }: { items: ComingUpItem[] }) {
    const { t, locale } = useTrans();
    const sorted = [...items].sort((a, b) => a.start.localeCompare(b.start));
    const what = (i: ComingUpItem): string => {
        switch (i.kind) {
            case 'leave':
                return t(':name is away', { name: i.person.name });
            case 'birthday':
                return t(":name's birthday", { name: i.person.name });
            case 'holiday':
                return i.name;
            case 'event':
                return [i.time, i.title].filter(Boolean).join(' ');
        }
    };

    return (
        <Card>
            <CardHeader className="flex flex-row items-start justify-between gap-4 max-sm:flex-wrap">
                <CardTitle>{t('Coming up')}</CardTitle>
                <Link
                    href={calendar()}
                    className="text-sm text-muted-foreground hover:underline"
                >
                    {t('Open the calendar')}
                </Link>
            </CardHeader>
            <CardContent>
                <ul className="divide-y text-sm">
                    {sorted.map((i, n) => (
                        <li
                            key={`${i.kind}-${n}`}
                            className="flex flex-wrap justify-between gap-2 py-2"
                        >
                            <span>{what(i)}</span>
                            <span className="text-muted-foreground">
                                {dateRange(i.start, i.end, locale)}
                            </span>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

function ToSignCard({ items }: { items: Props['toSign'] }) {
    const { t } = useTrans();

    return (
        <Card className="border-primary/40">
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <FileSignature className="size-5" />
                    {t('Waiting for your signature')}
                </CardTitle>
                <CardDescription>
                    {t(
                        'You are signed in, so no email code is needed: open, read and sign here.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <ul className="divide-y text-sm">
                    {items.map((a) => (
                        <li
                            key={a.id}
                            className="flex flex-wrap items-center justify-between gap-2 py-2"
                        >
                            <span className="min-w-0">
                                <span className="font-medium">{a.title}</span>
                                <span className="block text-xs text-muted-foreground">
                                    {a.role === 'company'
                                        ? t('On behalf of :entity', {
                                              entity: a.entity,
                                          })
                                        : a.entity}
                                </span>
                            </span>
                            <Button
                                size="sm"
                                onClick={() =>
                                    router.post(portalRoutes.sign.url(a.id))
                                }
                            >
                                <PenLine />
                                {t('Review and sign')}
                            </Button>
                        </li>
                    ))}
                </ul>
            </CardContent>
        </Card>
    );
}

function ProfileCard({ profile }: { profile: ProfileSummary }) {
    const { t } = useTrans();
    const todo = !profile.complete || !profile.completedAt;

    return (
        <Card className={todo ? 'border-primary/40' : undefined}>
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
                <div className="space-y-1.5">
                    <CardTitle className="flex items-center gap-2">
                        {!todo && (
                            <CircleCheck className="size-5 text-positive" />
                        )}
                        {todo ? t('Complete your profile') : t('My profile')}
                    </CardTitle>
                    <CardDescription>
                        {todo
                            ? t(
                                  'A few steps: personal details, tax residency, ID documents and payout details. We need them for your contracts and payments.',
                              )
                            : t(
                                  'Your details are on file. Update them if anything changes.',
                              )}
                    </CardDescription>
                </div>
                <Button variant={todo ? 'default' : 'outline'} asChild>
                    <Link href={portalRoutes.profile.url()}>
                        <UserPen />
                        {todo
                            ? profile.done > 0
                                ? t('Continue')
                                : t('Start')
                            : t('Edit profile')}
                    </Link>
                </Button>
            </CardHeader>
            {todo && (
                <CardContent>
                    <ProfileProgress profile={profile} />
                </CardContent>
            )}
        </Card>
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

Portal.layout = {
    breadcrumbs: [{ title: 'My portal', href: portal() }],
};
