import { useTrans } from '@/hooks/use-trans';

export type PayrollProgress = {
    paid: number;
    total: number;
    owedBack: boolean;
};

/** "6 of 8 people paid" on an approved payroll; refunds still due on any. */
export function PayrollProgressNote({
    status,
    progress,
}: {
    status: string;
    progress: PayrollProgress;
}) {
    const { t } = useTrans();
    const paying = status === 'approved' && progress.total > 0;
    if (!paying && !progress.owedBack) {
        return null;
    }

    return (
        <span className="text-xs text-muted-foreground">
            {paying &&
                t(':paid of :total people paid', {
                    paid: String(progress.paid),
                    total: String(progress.total),
                })}
            {paying && progress.owedBack && ' · '}
            {progress.owedBack && t('a refund is still due')}
        </span>
    );
}
