import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/hooks/use-trans';
import { formatDate, todayLocal } from '@/lib/intl';
import { formatAmount, formatNumber } from '@/lib/money';
import equity from '@/routes/equity';
import agreements from '@/routes/people/agreements';
import { grantTypeLabel } from './index';

type Props = {
    grant: {
        id: number;
        person: string;
        plan: string;
        entity: string;
        type: string;
        quantity: number;
        strikePrice: string | null;
        strikeCurrency: string | null;
        grantDate: string;
        vestingStart: string;
        cliffMonths: number;
        totalMonths: number;
        frequencyMonths: number;
        acceleration: string | null;
        cancelledOn: string | null;
        agreement: { id: number; title: string } | null;
        summary: {
            vested: number;
            unvested: number;
            exercised: number;
            exercisable: number;
            forfeited: number;
        };
        schedule: { date: string; vested: number }[];
        events: {
            id: number;
            type: string;
            date: string;
            quantity: number;
            notes: string | null;
            by: string | null;
        }[];
    };
    canManage: boolean;
};

export default function GrantShow({ grant: g, canManage }: Props) {
    const { t, locale } = useTrans();
    const n = (v: number) => formatNumber(v, locale, 0);
    const exercise = useForm({ quantity: '', date: todayLocal(), notes: '' });
    const cancel = useForm({ date: todayLocal(), notes: '' });

    const doExercise = (e: FormEvent) => {
        e.preventDefault();
        exercise.post(equity.grants.exercise.url(g.id), {
            preserveScroll: true,
            onSuccess: () => exercise.reset('quantity'),
        });
    };
    const doCancel = (e: FormEvent) => {
        e.preventDefault();
        cancel.post(equity.grants.cancel.url(g.id), { preserveScroll: true });
    };

    return (
        <>
            <Head title={`${g.person} — ${g.plan}`} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={`${g.person} — ${g.plan}`}
                    description={`${grantTypeLabel(t, g.type)} · ${g.entity} · ${t('granted :date', { date: formatDate(g.grantDate, locale) })}`}
                />
                {g.cancelledOn && (
                    <Badge variant="outline">
                        {t('Cancelled on :date', {
                            date: formatDate(g.cancelledOn, locale),
                        })}
                    </Badge>
                )}

                <div className="grid gap-4 sm:grid-cols-4">
                    {[
                        [t('Granted'), g.quantity],
                        [t('Vested'), g.summary.vested],
                        [t('Unvested'), g.summary.unvested],
                        [t('Exercised'), g.summary.exercised],
                    ].map(([label, v]) => (
                        <Card key={String(label)}>
                            <CardContent className="pt-6">
                                <div className="text-xs text-muted-foreground">
                                    {label}
                                </div>
                                <div className="text-2xl font-medium tracking-tight tabular-nums">
                                    {n(Number(v))}
                                </div>
                            </CardContent>
                        </Card>
                    ))}
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Terms')}</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-1 text-sm sm:grid-cols-2">
                        <div>
                            {t(
                                'Vesting from :date, :total months, :cliff-month cliff, every :freq month(s)',
                                {
                                    date: formatDate(g.vestingStart, locale),
                                    total: g.totalMonths,
                                    cliff: g.cliffMonths,
                                    freq: g.frequencyMonths,
                                },
                            )}
                        </div>
                        {g.strikePrice && (
                            <div>
                                {t('Strike price :price', {
                                    price: formatAmount(
                                        g.strikePrice,
                                        g.strikeCurrency,
                                        locale,
                                        { maxDecimals: 6 },
                                    ),
                                })}
                            </div>
                        )}
                        {g.acceleration && (
                            <div>
                                {t('Acceleration: :text', {
                                    text: g.acceleration,
                                })}
                            </div>
                        )}
                        {g.agreement && (
                            <div>
                                <Link
                                    href={agreements.show(g.agreement.id)}
                                    className="underline"
                                >
                                    {g.agreement.title}
                                </Link>
                            </div>
                        )}
                        {g.summary.forfeited > 0 && (
                            <div>
                                {t(':n forfeited', {
                                    n: n(g.summary.forfeited),
                                })}
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Vesting schedule')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ul className="grid gap-1 text-sm sm:grid-cols-3">
                            {g.schedule.map((s) => (
                                <li
                                    key={s.date}
                                    className="flex justify-between gap-4 rounded px-2 py-1 odd:bg-muted/40"
                                >
                                    <span>{formatDate(s.date, locale)}</span>
                                    <span className="tabular-nums">
                                        {n(s.vested)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </CardContent>
                </Card>

                {g.events.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('History')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ul className="divide-y text-sm">
                                {g.events.map((e) => (
                                    <li
                                        key={e.id}
                                        className="flex flex-wrap justify-between gap-2 py-2"
                                    >
                                        <span>
                                            {formatDate(e.date, locale)} ·{' '}
                                            {e.type === 'exercise'
                                                ? t('Exercised :n', {
                                                      n: n(e.quantity),
                                                  })
                                                : t('Cancelled, :n forfeited', {
                                                      n: n(e.quantity),
                                                  })}
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            {e.notes} {e.by && `· ${e.by}`}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}

                {canManage && !g.cancelledOn && (
                    <div className="grid gap-4 sm:grid-cols-2">
                        {(g.type === 'options' || g.type === 'phantom') && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>
                                        {t('Record an exercise')}
                                    </CardTitle>
                                </CardHeader>
                                <CardContent>
                                    <form
                                        onSubmit={doExercise}
                                        className="grid gap-2"
                                    >
                                        <Input
                                            aria-label={t('Quantity')}
                                            inputMode="numeric"
                                            placeholder={t(':n exercisable', {
                                                n: g.summary.exercisable,
                                            })}
                                            value={exercise.data.quantity}
                                            onChange={(e) =>
                                                exercise.setData(
                                                    'quantity',
                                                    e.target.value,
                                                )
                                            }
                                            required
                                        />
                                        <Input
                                            aria-label={t('Date')}
                                            type="date"
                                            value={exercise.data.date}
                                            onChange={(e) =>
                                                exercise.setData(
                                                    'date',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={exercise.errors.quantity}
                                        />
                                        <div>
                                            <Button
                                                type="submit"
                                                disabled={exercise.processing}
                                            >
                                                {t('Record')}
                                            </Button>
                                        </div>
                                    </form>
                                </CardContent>
                            </Card>
                        )}
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Cancel the grant')}</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <form
                                    onSubmit={doCancel}
                                    className="grid gap-2"
                                >
                                    <Input
                                        aria-label={t('Date')}
                                        type="date"
                                        max={todayLocal()}
                                        value={cancel.data.date}
                                        onChange={(e) =>
                                            cancel.setData(
                                                'date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <Input
                                        aria-label={t('Reason')}
                                        placeholder={t('Reason')}
                                        value={cancel.data.notes}
                                        onChange={(e) =>
                                            cancel.setData(
                                                'notes',
                                                e.target.value,
                                            )
                                        }
                                    />
                                    <InputError message={cancel.errors.date} />
                                    <div>
                                        <Button
                                            type="submit"
                                            variant="destructive"
                                            disabled={cancel.processing}
                                        >
                                            {t('Cancel grant')}
                                        </Button>
                                    </div>
                                </form>
                            </CardContent>
                        </Card>
                    </div>
                )}
            </div>
        </>
    );
}

GrantShow.layout = {
    breadcrumbs: [{ title: 'Equity', href: equity.index() }],
};
