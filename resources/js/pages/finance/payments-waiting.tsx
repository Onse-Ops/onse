import { Head, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/admin/page-header';
import { PaymentTable, type Payment } from '@/components/finance/payment-table';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';
import paymentRoutes from '@/routes/finance/payments';

/** Inbox → Payments: past their date, waiting for this person's answer. */
export default function PaymentsWaiting({
    payments,
    today,
}: {
    payments: Payment[];
    today: string;
}) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Payments')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Payments')}
                    description={t(
                        'Regular payments past their date that nothing confirmed yet.',
                    )}
                    actions={
                        <Button variant="outline" asChild>
                            <Link href={paymentRoutes.index()}>
                                {t('Payments calendar')}
                            </Link>
                        </Button>
                    }
                />
                {payments.length === 0 ? (
                    <p className="rounded-md border border-dashed px-3 py-6 text-center text-sm text-muted-foreground">
                        {t('Nothing waits for your answer.')}
                    </p>
                ) : (
                    <PaymentTable rows={payments} today={today} />
                )}
            </div>
        </>
    );
}

PaymentsWaiting.layout = {
    breadcrumbs: [{ title: 'Payments', href: paymentRoutes.waiting() }],
};
