import { Head, Link, usePoll } from '@inertiajs/react';
import { useEffect } from 'react';
import { action } from '@/lib/action';
import { Money } from '@/components/money';
import {
    AlertTriangle,
    CheckCircle2,
    ExternalLink,
    Inbox,
    Pencil,
    Plus,
    RefreshCw,
} from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { useTrans } from '@/hooks/use-trans';
import { shortAddress } from '@/lib/crypto';
import { formatDateTime } from '@/lib/format';
import { formatAmount, isZero } from '@/lib/money';
import { statement } from '@/routes/finance/reports';
import wallets from '@/routes/finance/wallets';

type Token = {
    id: number;
    token: string;
    currency: string;
    moneyAccountId: number;
    glAccountId: number;
    books: string;
    onchain: string | null;
    difference: string | null;
    reconciled: boolean;
    inbox: string;
    unexplained: string | null;
    reporting: string | null;
    checkedAt: string | null;
};

type WalletRow = {
    id: number;
    label: string;
    chain: string;
    chainName: string;
    address: string;
    explorerUrl: string | null;
    custodian: string;
    entity: { id: number; code: string };
    isActive: boolean;
    syncFrom: string;
    lastSyncedAt: string | null;
    lastSyncError: string | null;
    /** A queued "Sync now" that hasn't finished yet. */
    syncing: boolean;
    pendingCount: number;
    canManage: boolean;
    tokens: Token[];
};

type Props = {
    wallets: WalletRow[];
    reportingCurrency: string;
    canCreate: boolean;
    providers: { etherscan: boolean; trongrid: boolean };
};

export default function WalletsIndex({
    wallets: rows,
    reportingCurrency,
    canCreate,
    providers,
}: Props) {
    const { t, locale } = useTrans();
    // While a queued sync runs, refresh the wallets until it is done.
    const syncing = rows.some((w) => w.syncing);
    const { start, stop } = usePoll(
        3000,
        { only: ['wallets'] },
        { autoStart: false },
    );
    useEffect(() => {
        if (syncing) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [syncing, start, stop]);

    return (
        <>
            <Head title={t('Crypto wallets')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Crypto wallets')}
                    description={t(
                        'Company wallets, tracked read-only. New transfers land in the inbox to be categorised.',
                    )}
                    actions={
                        <>
                            <Button variant="outline" asChild>
                                <Link href={wallets.inbox()}>
                                    <Inbox />
                                    {t('Inbox')}
                                </Link>
                            </Button>
                            <Button variant="outline" asChild>
                                <Link href={wallets.rules.index()}>
                                    {t('Rules')}
                                </Link>
                            </Button>
                            {canCreate && (
                                <Button asChild>
                                    <Link href={wallets.create()}>
                                        <Plus />
                                        {t('Add wallet')}
                                    </Link>
                                </Button>
                            )}
                        </>
                    }
                />

                {(!providers.etherscan || !providers.trongrid) && (
                    <Alert>
                        <AlertDescription>
                            {!providers.etherscan &&
                                t(
                                    'ETHERSCAN_API_KEY is not set: EVM wallets cannot sync.',
                                )}{' '}
                            {!providers.trongrid &&
                                t(
                                    'TRONGRID_API_KEY is not set: TRON syncs are rate-limited.',
                                )}
                        </AlertDescription>
                    </Alert>
                )}

                {rows.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t('No wallets yet.')}
                    </p>
                )}

                {rows.map((w) => (
                    <Card key={w.id} className={w.isActive ? '' : 'opacity-60'}>
                        <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
                            <div className="space-y-1">
                                <CardTitle className="flex flex-wrap items-center gap-2">
                                    {w.label}
                                    <Badge variant="outline">
                                        {w.chainName}
                                    </Badge>
                                    <Badge
                                        variant="outline"
                                        className="font-mono"
                                    >
                                        {w.entity.code}
                                    </Badge>
                                    {!w.isActive && (
                                        <Badge variant="outline">
                                            {t('Paused')}
                                        </Badge>
                                    )}
                                    {w.pendingCount > 0 && (
                                        <Link
                                            href={wallets.inbox({
                                                query: { wallet: w.id },
                                            })}
                                        >
                                            <Badge>
                                                {t(':n to categorise', {
                                                    n: w.pendingCount,
                                                })}
                                            </Badge>
                                        </Link>
                                    )}
                                </CardTitle>
                                <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                    <span
                                        className="font-mono"
                                        title={w.address}
                                    >
                                        {shortAddress(w.address, 10, 8)}
                                    </span>
                                    {w.explorerUrl && (
                                        <a
                                            href={w.explorerUrl}
                                            target="_blank"
                                            rel="noreferrer noopener"
                                            className="inline-flex items-center gap-1 hover:underline"
                                        >
                                            <ExternalLink className="size-3" />
                                            {t('Explorer')}
                                        </a>
                                    )}
                                    <span>
                                        {t('Last sync: :when', {
                                            when: formatDateTime(
                                                w.lastSyncedAt,
                                                locale,
                                            ),
                                        })}
                                    </span>
                                </div>
                                {w.lastSyncError && (
                                    <p className="text-xs text-destructive">
                                        {w.lastSyncError}
                                    </p>
                                )}
                            </div>
                            {w.canManage && (
                                <div className="flex gap-2">
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={w.syncing}
                                        onClick={() =>
                                            action.post(
                                                wallets.sync.url(w.id),
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        <RefreshCw
                                            className={
                                                w.syncing
                                                    ? 'animate-spin'
                                                    : undefined
                                            }
                                        />
                                        {w.syncing
                                            ? t('Syncing…')
                                            : t('Sync now')}
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        asChild
                                        aria-label={t('Edit')}
                                    >
                                        <Link href={wallets.edit(w.id)}>
                                            <Pencil />
                                        </Link>
                                    </Button>
                                </div>
                            )}
                        </CardHeader>
                        <CardContent>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Asset')}</TableHead>
                                        <TableHead className="text-right">
                                            {t('In the books')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('On-chain')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('In :currency', {
                                                currency: reportingCurrency,
                                            })}
                                        </TableHead>
                                        <TableHead>
                                            {t('Reconciliation')}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {w.tokens.map((tk) => (
                                        <TableRow key={tk.id}>
                                            <TableCell>
                                                <Link
                                                    href={statement({
                                                        query: {
                                                            entity: w.entity.id,
                                                            account:
                                                                tk.glAccountId,
                                                        },
                                                    })}
                                                    className="font-medium hover:underline"
                                                >
                                                    {tk.currency}
                                                </Link>
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                <Money
                                                    value={tk.books}
                                                    currency={tk.currency}
                                                />
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                <Money
                                                    value={tk.onchain}
                                                    currency={tk.currency}
                                                />
                                            </TableCell>
                                            <TableCell className="text-right text-muted-foreground tabular-nums">
                                                {tk.reporting
                                                    ? formatAmount(
                                                          tk.reporting,
                                                          reportingCurrency,
                                                          locale,
                                                      )
                                                    : t('no rate')}
                                            </TableCell>
                                            <TableCell>
                                                {tk.onchain === null ? (
                                                    <span className="text-xs text-muted-foreground">
                                                        {t('not synced')}
                                                    </span>
                                                ) : tk.reconciled ? (
                                                    <span className="inline-flex items-center gap-1 text-xs text-positive">
                                                        <CheckCircle2 className="size-4" />
                                                        {t('Matches')}
                                                    </span>
                                                ) : !isZero(tk.inbox) &&
                                                  isZero(tk.unexplained) ? (
                                                    // The whole gap is transfers waiting in the inbox.
                                                    <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
                                                        <CheckCircle2 className="size-4" />
                                                        {t(
                                                            'Matches once the inbox is categorised (:amount waiting)',
                                                            {
                                                                amount: formatAmount(
                                                                    tk.inbox,
                                                                    tk.currency,
                                                                    locale,
                                                                    {
                                                                        signed: true,
                                                                    },
                                                                ),
                                                            },
                                                        )}
                                                    </span>
                                                ) : (
                                                    <span className="inline-flex flex-wrap items-center gap-2 text-xs text-warning">
                                                        <AlertTriangle className="size-4" />
                                                        {isZero(tk.inbox)
                                                            ? t(
                                                                  'Differs by :diff',
                                                                  {
                                                                      diff: formatAmount(
                                                                          tk.difference,
                                                                          tk.currency,
                                                                          locale,
                                                                          {
                                                                              signed: true,
                                                                          },
                                                                      ),
                                                                  },
                                                              )
                                                            : t(
                                                                  'Differs by :diff after the inbox (:amount waiting)',
                                                                  {
                                                                      diff: formatAmount(
                                                                          tk.unexplained,
                                                                          tk.currency,
                                                                          locale,
                                                                          {
                                                                              signed: true,
                                                                          },
                                                                      ),
                                                                      amount: formatAmount(
                                                                          tk.inbox,
                                                                          tk.currency,
                                                                          locale,
                                                                          {
                                                                              signed: true,
                                                                          },
                                                                      ),
                                                                  },
                                                              )}
                                                        {w.canManage &&
                                                            !isZero(
                                                                tk.difference,
                                                            ) && (
                                                                <ConfirmButton
                                                                    variant="outline"
                                                                    size="sm"
                                                                    title={t(
                                                                        'Book the difference as an opening balance?',
                                                                    )}
                                                                    description={t(
                                                                        'Use this for funds the wallet held before :date. Uncategorised inbox items also cause differences — book those first.',
                                                                        {
                                                                            date: w.syncFrom,
                                                                        },
                                                                    )}
                                                                    confirmLabel={t(
                                                                        'Book opening balance',
                                                                    )}
                                                                    onConfirm={() =>
                                                                        action.post(
                                                                            wallets.opening.url(
                                                                                {
                                                                                    wallet: w.id,
                                                                                    token: tk.id,
                                                                                },
                                                                            ),
                                                                            {},
                                                                            {
                                                                                preserveScroll: true,
                                                                            },
                                                                        )
                                                                    }
                                                                >
                                                                    {t(
                                                                        'Book as opening',
                                                                    )}
                                                                </ConfirmButton>
                                                            )}
                                                    </span>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </CardContent>
                    </Card>
                ))}
            </div>
        </>
    );
}

WalletsIndex.layout = {
    breadcrumbs: [{ title: 'Crypto wallets', href: wallets.index() }],
};
