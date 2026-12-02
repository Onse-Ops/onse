import { Link, usePage } from '@inertiajs/react';
import { Money } from '@/components/money';
import { useTrans } from '@/hooks/use-trans';
import bankInbox from '@/routes/finance/bank-inbox';
import drafts from '@/routes/finance/drafts';
import wallets from '@/routes/finance/wallets';

type Movement = {
    count: number;
    wallet: number;
    bank: number;
    total: string;
    complete: boolean;
    currencies: { currency: string; amount: string }[];
};

export type UnbookedSummary = {
    movements: { in: Movement; out: Movement };
    drafts: {
        count: number;
        income: string;
        costs: string;
        result: string;
        complete: boolean;
    };
    net: string;
    missingRates: string[];
    rates: unknown[];
};

/**
 * What the figures above do not include yet, by how real it is: money that
 * moved but is not matched to an entry, and drafts not posted.
 */
export function Unbooked({
    summary,
    currency,
}: {
    summary: UnbookedSummary;
    currency: string;
}) {
    const { t } = useTrans();
    const { auth } = usePage<{ auth: { can: Record<string, boolean> } }>()
        .props;
    const { movements } = summary;
    const moved = movements.in.count + movements.out.count;

    if (moved === 0 && summary.drafts.count === 0) {
        return null;
    }

    const wallet = movements.in.wallet + movements.out.wallet;
    const bank = movements.in.bank + movements.out.bank;

    return (
        <section className="flex max-w-5xl flex-col gap-3">
            <div>
                <h2 className="text-base font-semibold">
                    {t('Not in these figures yet')}
                </h2>
                <p className="text-sm text-pretty text-muted-foreground">
                    {t(
                        'Dated in this period but not booked, so the P&L above leaves them out.',
                    )}
                </p>
            </div>

            <div className="grid gap-4 md:grid-cols-2">
                {moved > 0 && (
                    <div className="flex flex-col gap-3 surface p-4">
                        <div>
                            <h3 className="font-medium">
                                {t('Unmatched payments')}
                            </h3>
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Money that really moved on a wallet or bank account, not yet matched to a transaction.',
                                )}
                            </p>
                        </div>
                        <dl className="grid grid-cols-[1fr_auto] gap-x-4 gap-y-2 text-sm">
                            <MovementRow
                                label={t('Received')}
                                movement={movements.in}
                                currency={currency}
                            />
                            <MovementRow
                                label={t('Paid out')}
                                movement={movements.out}
                                currency={currency}
                            />
                            <dt className="border-t pt-2 font-medium">
                                {t('Net')}
                            </dt>
                            <dd className="border-t pt-2 text-right font-medium tabular-nums">
                                <Money
                                    value={summary.net}
                                    currency={currency}
                                />
                            </dd>
                        </dl>
                        <div className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                            {wallet > 0 && !!auth.can['wallets.view'] && (
                                <Link
                                    href={wallets.inbox()}
                                    className="underline underline-offset-4"
                                >
                                    {t('Wallet inbox (:n)', { n: wallet })}
                                </Link>
                            )}
                            {bank > 0 && (
                                <Link
                                    href={bankInbox.index()}
                                    className="underline underline-offset-4"
                                >
                                    {t('Bank inbox (:n)', { n: bank })}
                                </Link>
                            )}
                        </div>
                    </div>
                )}

                {summary.drafts.count > 0 && (
                    <div className="flex flex-col gap-3 surface p-4">
                        <div>
                            <h3 className="font-medium">
                                {t('Draft transactions')}
                            </h3>
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Written but not posted. What posting them would add:',
                                )}
                            </p>
                        </div>
                        <dl className="grid grid-cols-[1fr_auto] gap-x-4 gap-y-2 text-sm">
                            <dt>{t('Income')}</dt>
                            <dd className="text-right tabular-nums">
                                <Money
                                    value={summary.drafts.income}
                                    currency={currency}
                                    tone="none"
                                />
                            </dd>
                            <dt>{t('Costs')}</dt>
                            <dd className="text-right tabular-nums">
                                <Money
                                    value={summary.drafts.costs}
                                    currency={currency}
                                    tone="none"
                                />
                            </dd>
                            <dt className="border-t pt-2 font-medium">
                                {t('Effect on the result')}
                            </dt>
                            <dd className="border-t pt-2 text-right font-medium tabular-nums">
                                <Money
                                    value={summary.drafts.result}
                                    currency={currency}
                                />
                            </dd>
                        </dl>
                        <Link
                            href={drafts.index()}
                            className="text-sm underline underline-offset-4"
                        >
                            {t('Drafts (:n)', { n: summary.drafts.count })}
                        </Link>
                    </div>
                )}
            </div>

            {summary.missingRates.length > 0 && (
                <p className="text-xs text-muted-foreground">
                    {t('Missing exchange rates (left out): :rates', {
                        rates: summary.missingRates.join(', '),
                    })}
                </p>
            )}
        </section>
    );
}

function MovementRow({
    label,
    movement,
    currency,
}: {
    label: string;
    movement: Movement;
    currency: string;
}) {
    // The amounts as they moved, when that is not just the report currency.
    const own = movement.currencies.filter((c) => c.currency !== currency);

    return (
        <>
            <dt>
                {label}{' '}
                <span className="text-muted-foreground tabular-nums">
                    ({movement.count})
                </span>
                {own.length > 0 && (
                    <div className="text-xs text-muted-foreground">
                        {movement.currencies.map((c, i) => (
                            <span key={c.currency}>
                                {i > 0 && ' · '}
                                <Money
                                    value={c.amount}
                                    currency={c.currency}
                                    tone="none"
                                />
                            </span>
                        ))}
                    </div>
                )}
            </dt>
            <dd className="text-right tabular-nums">
                <Money value={movement.total} currency={currency} tone="none" />
            </dd>
        </>
    );
}
