import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';

/** Status as people read it: overdue and partly paid are shown, not stored. */
export function InvoiceStatus({
    status,
    overdue,
    type,
    partlyPaid = false,
}: {
    status: string;
    overdue: boolean;
    type: string;
    partlyPaid?: boolean;
}) {
    const { t } = useTrans();

    if (type === 'credit_note') {
        return <Badge variant="info">{t('Credit note')}</Badge>;
    }
    if (status === 'draft') {
        return <Badge variant="muted">{t('Draft')}</Badge>;
    }
    if (status === 'paid') {
        return <Badge variant="positive">{t('Paid')}</Badge>;
    }
    if (status === 'cancelled') {
        return <Badge variant="outline">{t('Cancelled')}</Badge>;
    }
    if (overdue) {
        return <Badge variant="negative">{t('Overdue')}</Badge>;
    }

    return (
        <Badge variant="warning">
            {partlyPaid ? t('Partly paid') : t('Awaiting payment')}
        </Badge>
    );
}
