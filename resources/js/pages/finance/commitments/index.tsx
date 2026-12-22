import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import {
    CommitmentTable,
    CommitmentTotals,
    type CommitmentMonthly,
    type CommitmentRow,
} from '@/components/finance/commitment-table';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';
import commitments from '@/routes/finance/commitments';

/** Everything paid or received on repeat, in the companies the viewer reads. */
export default function Commitments({
    rows,
    monthly,
    canCreate,
}: {
    rows: CommitmentRow[];
    monthly: CommitmentMonthly;
    canCreate: boolean;
}) {
    const { t } = useTrans();
    const income = rows.filter((r) => r.type === 'income');

    return (
        <>
            <Head title={t('Commitments')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Commitments')}
                    description={t(
                        'Subscriptions, rent, retainers: what we pay and are paid on repeat, how, and who looks after it.',
                    )}
                    actions={
                        canCreate && (
                            <Button asChild>
                                <Link href={commitments.create()}>
                                    <Plus />
                                    {t('Add commitment')}
                                </Link>
                            </Button>
                        )
                    }
                />
                <CommitmentTotals monthly={monthly} />
                <section className="grid gap-2">
                    <h2 className="text-sm font-medium">{t('We pay')}</h2>
                    <CommitmentTable
                        rows={rows.filter((r) => r.type === 'expense')}
                        empty={t('Nothing we pay on repeat yet.')}
                    />
                </section>
                {income.length > 0 && (
                    <section className="grid gap-2">
                        <h2 className="text-sm font-medium">
                            {t('We receive')}
                        </h2>
                        <CommitmentTable rows={income} empty="" />
                    </section>
                )}
            </div>
        </>
    );
}

Commitments.layout = {
    breadcrumbs: [{ title: 'Commitments', href: commitments.index() }],
};
