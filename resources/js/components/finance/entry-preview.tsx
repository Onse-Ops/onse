import { useEffect, useState } from 'react';
import { Money } from '@/components/money';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { postJson } from '@/lib/post-json';

type Entry = {
    description: string;
    currency: string;
    total: string;
    lines: {
        account: string;
        debit: string | null;
        credit: string | null;
        amount: string;
        currency: string;
        rate: string;
    }[];
};

type State = {
    /** The request it answers, so an outdated answer is never shown as current. */
    for: string;
    entry: Entry | null;
    error: string | null;
};

/**
 * The entry a posting rule would make, worked out by the server as the form
 * is filled in. Nothing is saved.
 */
export function EntryPreview({
    url,
    payload,
    ready,
    waiting,
    explain,
}: {
    url: string;
    payload: unknown;
    /** False while something needed is still missing. */
    ready: boolean;
    /** What to say until it is ready. */
    waiting: string;
    /** Turns a field's name into words in front of its message. */
    explain?: (field: string) => string | null;
}) {
    const { t } = useTrans();
    const [state, setState] = useState<State | null>(null);
    const body = JSON.stringify(payload);

    useEffect(() => {
        if (!ready) {
            return;
        }
        const abort = new AbortController();
        const timer = setTimeout(() => {
            postJson<Entry>(url, JSON.parse(body), abort.signal)
                .then((result) => {
                    if (result.ok) {
                        setState({
                            for: body,
                            entry: result.data,
                            error: null,
                        });

                        return;
                    }
                    const [first] = Object.entries(result.errors);
                    const place = first ? explain?.(first[0]) : null;
                    setState({
                        for: body,
                        entry: null,
                        error: first
                            ? place
                                ? `${place}: ${first[1]}`
                                : first[1]
                            : t('The preview could not be loaded.'),
                    });
                })
                .catch(() => {
                    if (!abort.signal.aborted) {
                        setState({
                            for: body,
                            entry: null,
                            error: t('The preview could not be loaded.'),
                        });
                    }
                });
        }, 350);

        return () => {
            clearTimeout(timer);
            abort.abort();
        };
        // `explain` and `t` only word the answer; they don't ask for a new one.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [url, body, ready]);

    if (!ready) {
        return <p className="text-sm text-muted-foreground">{waiting}</p>;
    }
    if (!state) {
        return (
            <p className="text-sm text-muted-foreground" role="status">
                {t('Working it out…')}
            </p>
        );
    }
    if (state.error || !state.entry) {
        return (
            <p
                className={
                    state.for === body
                        ? 'text-sm text-warning'
                        : 'text-sm text-warning opacity-50'
                }
                role="status"
            >
                {state.error}
            </p>
        );
    }
    const { entry } = state;

    return (
        <div className={state.for === body ? undefined : 'opacity-50'}>
            <p className="mb-2 text-sm">{entry.description}</p>
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('Account')}</TableHead>
                        <TableHead className="text-right">
                            {t('Debit, :currency', {
                                currency: entry.currency,
                            })}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('Credit, :currency', {
                                currency: entry.currency,
                            })}
                        </TableHead>
                        <TableHead className="text-right">
                            {t('Original amount')}
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {entry.lines.map((l, i) => (
                        <TableRow key={i}>
                            <TableCell>{l.account}</TableCell>
                            <TableCell className="text-right">
                                {l.debit && (
                                    <Money value={l.debit} minDecimals={2} />
                                )}
                            </TableCell>
                            <TableCell className="text-right">
                                {l.credit && (
                                    <Money value={l.credit} minDecimals={2} />
                                )}
                            </TableCell>
                            <TableCell className="text-right text-xs text-muted-foreground">
                                {l.currency !== entry.currency && (
                                    <Money
                                        value={l.amount}
                                        currency={l.currency}
                                    />
                                )}
                            </TableCell>
                        </TableRow>
                    ))}
                    <TableRow className="font-medium">
                        <TableCell>{t('Total')}</TableCell>
                        <TableCell className="text-right">
                            <Money value={entry.total} minDecimals={2} />
                        </TableCell>
                        <TableCell className="text-right">
                            <Money value={entry.total} minDecimals={2} />
                        </TableCell>
                        <TableCell />
                    </TableRow>
                </TableBody>
            </Table>
        </div>
    );
}
