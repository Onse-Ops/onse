import { router } from '@inertiajs/react';
import { AlertTriangle, Banknote, Check, Copy } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { NativeSelect } from '@/components/ui/native-select';
import { useClipboard } from '@/hooks/use-clipboard';
import { useTrans } from '@/hooks/use-trans';
import { formatAmount, isZero, sumDecimals } from '@/lib/money';
import { convert } from '@/lib/payout-math';
import payroll from '@/routes/payroll';

export type PlanAccount = {
    id: number;
    name: string;
    currency: string;
    crypto: boolean;
    perPerson: boolean;
    network: string | null;
    paysPayroll: boolean;
    sendDecimals: number;
};

export type PlanLine = {
    id: number;
    person: {
        name: string;
        cryptoAddress: string | null;
        cryptoNetwork: string | null;
        iban: string | null;
    };
    currency: string;
    remaining: string;
    skipped: boolean;
    payoutMethod: string;
    payFromAccountId: number | null;
};

/** Units of `to` per unit of `from` today, from the quotes map ("EUR>USDT"). */
export function quote(
    quotes: Record<string, string | null>,
    from: string,
    to: string,
): string | null {
    return from === to ? '1' : (quotes[`${from}>${to}`] ?? null);
}

function ends(value: string): string {
    const v = value.replace(/\s/g, '');
    return v.length <= 14 ? v : `${v.slice(0, 6)}…${v.slice(-4)}`;
}

/** Copies the full value (the cell shows it shortened); a tick confirms. */
function CopyValue({ value, label }: { value: string; label: string }) {
    const [copied, copy] = useClipboard();
    const done = copied === value;

    return (
        <Button
            type="button"
            size="icon"
            variant="ghost"
            className="size-6 text-muted-foreground"
            aria-label={label}
            title={done ? undefined : label}
            onClick={() => void copy(value)}
        >
            {done ? <Check className="text-foreground" /> : <Copy />}
        </Button>
    );
}

/**
 * Payday preparation: who is paid from which account, and how much to send
 * in that account's currency at today's rate. "Record payment" opens the
 * payment form filled in for that account.
 */
export function PayoutPlan({
    lines,
    accounts,
    quotes,
    onPay,
}: {
    lines: PlanLine[];
    accounts: PlanAccount[];
    quotes: Record<string, string | null>;
    onPay: (accountId: number, lineIds: number[]) => void;
}) {
    const { t, locale } = useTrans();
    const open = lines.filter((l) => !l.skipped && !isZero(l.remaining));
    if (open.length === 0) {
        return null;
    }

    const account = (id: number | null) => accounts.find((a) => a.id === id);
    const toSend = (l: PlanLine) => {
        const a = account(l.payFromAccountId);
        return a
            ? convert(
                  l.remaining,
                  quote(quotes, l.currency, a.currency),
                  a.sendDecimals,
              )
            : null;
    };
    const setAccount = (l: PlanLine, id: string) =>
        router.put(
            payroll.lines.payFrom.url(l.id),
            { money_account_id: id === '' ? null : Number(id) },
            { preserveScroll: true, only: ['run'] },
        );

    // One payment per account: who it covers and the total to send.
    const groups = accounts
        .map((a) => {
            const covered = open.filter((l) => l.payFromAccountId === a.id);
            const amounts = covered.map(toSend);
            return {
                account: a,
                lines: covered,
                total: amounts.every((x) => x !== null)
                    ? sumDecimals(amounts as string[])
                    : null,
            };
        })
        // Coins are paid person by person (one transfer each): see the rows.
        .filter((g) => g.lines.length > 0 && !g.account.perPerson);

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Payouts')}</CardTitle>
                <p className="text-sm text-muted-foreground">
                    {t(
                        "Choose the account that pays each person. The amount to send is what they're owed at today's rate, in that account's currency.",
                    )}
                </p>
            </CardHeader>
            <CardContent className="space-y-4">
                <div className="overflow-x-auto">
                    <table className="w-full text-sm">
                        <thead className="text-left text-xs text-muted-foreground">
                            <tr>
                                <th className="py-2 pr-3 font-medium">
                                    {t('Person')}
                                </th>
                                <th className="py-2 pr-3 text-right font-medium">
                                    {t('Owed')}
                                </th>
                                <th className="py-2 pr-3 font-medium">
                                    {t('To')}
                                </th>
                                <th className="py-2 pr-3 font-medium">
                                    {t('Pay from')}
                                </th>
                                <th className="py-2 pr-3 text-right font-medium">
                                    {t('To send')}
                                </th>
                                <th className="py-2" />
                            </tr>
                        </thead>
                        <tbody>
                            {open.map((l) => {
                                const a = account(l.payFromAccountId);
                                const rate = a
                                    ? quote(quotes, l.currency, a.currency)
                                    : null;
                                const amount = toSend(l);
                                // Where to send follows the account paying: a
                                // wallet gets their address, a bank account their IBAN.
                                const crypto = a
                                    ? a.crypto
                                    : l.payoutMethod === 'crypto';
                                const destination = crypto
                                    ? l.person.cryptoAddress
                                    : l.person.iban;
                                const otherNetwork =
                                    crypto &&
                                    !!a?.network &&
                                    !!l.person.cryptoNetwork &&
                                    a.network !== l.person.cryptoNetwork;

                                return (
                                    <tr key={l.id} className="border-t">
                                        <td className="py-2 pr-3">
                                            {l.person.name}
                                        </td>
                                        <td className="py-2 pr-3 text-right whitespace-nowrap tabular-nums">
                                            {formatAmount(
                                                l.remaining,
                                                l.currency,
                                                locale,
                                            )}
                                        </td>
                                        <td className="py-2 pr-3 font-mono text-xs whitespace-nowrap">
                                            {destination && otherNetwork ? (
                                                <span className="font-sans text-destructive">
                                                    {t(
                                                        'Their wallet is on another network',
                                                    )}
                                                </span>
                                            ) : destination ? (
                                                <span
                                                    className="inline-flex items-center gap-1"
                                                    title={destination}
                                                >
                                                    {ends(destination)}
                                                    <CopyValue
                                                        value={destination.replace(
                                                            /\s/g,
                                                            '',
                                                        )}
                                                        label={t(
                                                            'Copy address',
                                                        )}
                                                    />
                                                </span>
                                            ) : (
                                                <span className="font-sans text-muted-foreground">
                                                    {t('No approved details')}
                                                </span>
                                            )}
                                        </td>
                                        <td className="py-2 pr-3">
                                            <NativeSelect
                                                aria-label={t('Pay from')}
                                                value={
                                                    l.payFromAccountId === null
                                                        ? ''
                                                        : String(
                                                              l.payFromAccountId,
                                                          )
                                                }
                                                onChange={(e) =>
                                                    setAccount(
                                                        l,
                                                        e.target.value,
                                                    )
                                                }
                                            >
                                                <option value="">
                                                    {t('Choose…')}
                                                </option>
                                                {accounts.map((x) => (
                                                    <option
                                                        key={x.id}
                                                        value={x.id}
                                                    >
                                                        {`${x.name} · ${x.currency}`}
                                                    </option>
                                                ))}
                                            </NativeSelect>
                                        </td>
                                        <td className="py-2 pr-3 text-right whitespace-nowrap tabular-nums">
                                            {a && amount !== null ? (
                                                <>
                                                    <div className="inline-flex items-center gap-1 font-medium">
                                                        {formatAmount(
                                                            amount,
                                                            a.currency,
                                                            locale,
                                                            {
                                                                maxDecimals:
                                                                    a.sendDecimals,
                                                            },
                                                        )}
                                                        <CopyValue
                                                            value={amount}
                                                            label={t(
                                                                'Copy amount',
                                                            )}
                                                        />
                                                    </div>
                                                    {a.currency !==
                                                        l.currency && (
                                                        <div className="text-xs text-muted-foreground">
                                                            {t(
                                                                '1 :from = :rate :to',
                                                                {
                                                                    from: l.currency,
                                                                    rate: formatAmount(
                                                                        rate,
                                                                        null,
                                                                        locale,
                                                                        {
                                                                            maxDecimals: 6,
                                                                        },
                                                                    ),
                                                                    to: a.currency,
                                                                },
                                                            )}
                                                        </div>
                                                    )}
                                                </>
                                            ) : a ? (
                                                <span className="inline-flex items-center gap-1 text-xs text-warning">
                                                    <AlertTriangle className="size-3" />
                                                    {t(
                                                        'No rate for :pair yet',
                                                        {
                                                            pair: `${l.currency}/${a.currency}`,
                                                        },
                                                    )}
                                                </span>
                                            ) : (
                                                '—'
                                            )}
                                        </td>
                                        <td className="py-2 text-right">
                                            {a?.perPerson && (
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    onClick={() =>
                                                        onPay(a.id, [l.id])
                                                    }
                                                >
                                                    {t('Record payment')}
                                                </Button>
                                            )}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>

                {groups.length > 0 && (
                    <div className="space-y-2">
                        <p className="text-xs text-muted-foreground">
                            {t(
                                'Bank: one payment per account covers everyone paid from it.',
                            )}
                        </p>
                        {groups.map((g) => (
                            <div
                                key={g.account.id}
                                className="flex flex-wrap items-center justify-between gap-2 rounded-md border p-3 text-sm"
                            >
                                <div>
                                    <div className="font-medium">
                                        {g.account.name}
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {t(':n people', {
                                            n: String(g.lines.length),
                                        })}
                                        {g.total !== null &&
                                            ` · ${formatAmount(g.total, g.account.currency, locale, { maxDecimals: g.account.sendDecimals })}`}
                                    </div>
                                </div>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        onPay(
                                            g.account.id,
                                            g.lines.map((l) => l.id),
                                        )
                                    }
                                >
                                    <Banknote />
                                    {t('Record payment')}
                                </Button>
                            </div>
                        ))}
                    </div>
                )}
                {open.some((l) => account(l.payFromAccountId)?.perPerson) && (
                    <p className="text-xs text-muted-foreground">
                        {t(
                            'Crypto: send each person their amount, then record that transfer on their row and match it, so the books use what was actually sent.',
                        )}
                    </p>
                )}
            </CardContent>
        </Card>
    );
}
