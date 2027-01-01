import { Link } from '@inertiajs/react';
import { CalendarCheck } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDate } from '@/lib/intl';

/** The expected payment a bank line or wallet transfer pays (App\Commitments\InboxPayment). */
export type LinePayment = {
    name: string;
    dueOn: string;
    categoryId: number;
    counterpartyId: number | null;
    /** It pays this document, so it is not booked as an expense or income. */
    /** No url while invoicing is off. */
    invoice: { number: string | null; url: string | null } | null;
    /** The transaction that books it already: recorded by hand, a draft, or the invoice's payment. */
    entryId: number | null;
};

export function LinePaymentNote({ payment: p }: { payment: LinePayment }) {
    const { t, locale } = useTrans();

    return (
        <div className="flex items-center gap-1 text-xs text-muted-foreground">
            <CalendarCheck className="size-3 shrink-0" />
            {t(':name, due :date', {
                name: p.name,
                date: formatDate(p.dueOn, locale),
            })}
            {p.invoice &&
                !p.invoice.url &&
                ` · ${t('Pays :number, which is in the books already: booking it as a new cost or income would count it twice.', { number: p.invoice.number ?? t('Draft') })}`}
        </div>
    );
}

/**
 * The one step left for a line whose payment is known: book it with the
 * commitment's category, match it to the entry already recorded, or open
 * the invoice it pays.
 */
export function LinePaymentAction({
    payment: p,
    book,
    match,
}: {
    payment: LinePayment;
    book: {
        url: string;
        data: Record<string, string | number | boolean | null>;
    };
    match: { url: string; data: Record<string, string | number | null> };
}) {
    const { t } = useTrans();
    const [busy, setBusy] = useState(false);

    if (p.invoice && !p.invoice.url) {
        return null; // the note says why
    }
    if (p.invoice?.url) {
        return (
            <Button size="sm" asChild>
                <Link href={p.invoice.url}>
                    {t('Record on :number', {
                        number: p.invoice.number ?? t('Draft'),
                    })}
                </Link>
            </Button>
        );
    }
    const step = p.entryId !== null ? match : book;

    return (
        <Button
            size="sm"
            disabled={busy}
            onClick={() =>
                action.post(step.url, step.data, {
                    onStart: () => setBusy(true),
                    onFinish: () => setBusy(false),
                })
            }
        >
            {p.entryId !== null
                ? t('Match with its transaction')
                : t('Book as :name', { name: p.name })}
        </Button>
    );
}
