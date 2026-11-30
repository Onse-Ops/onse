import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';

export function StatusBadge({ status }: { status: string }) {
    const { t } = useTrans();

    return status === 'posted' ? (
        <Badge variant="positive">{t('Posted')}</Badge>
    ) : (
        <Badge variant="muted">{t('Draft')}</Badge>
    );
}
