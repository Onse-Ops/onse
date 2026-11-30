import { Head, Link, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import type { FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import budgets from '@/routes/budgets';

type Version = {
    id: number;
    year: number;
    name: string;
    status: string;
    statusLabel: string;
};

export default function BudgetsIndex({
    versions,
    canCreate,
    nextYear,
}: {
    versions: Version[];
    canCreate: boolean;
    nextYear: number;
}) {
    const { t } = useTrans();
    const form = useForm({
        year: String(nextYear),
        name: `${nextYear} Budget v1`,
        copy_from: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({ ...d, copy_from: d.copy_from || null }));
        form.post(budgets.store.url());
    };

    return (
        <>
            <Head title={t('Budgets')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Budgets')}
                    description={t(
                        'One version per fiscal year: draft, then approved, then locked.',
                    )}
                />
                {canCreate && (
                    <Card>
                        <CardContent className="pt-6">
                            <form
                                onSubmit={submit}
                                className="flex flex-wrap items-end gap-3"
                            >
                                <div className="grid gap-2">
                                    <Label htmlFor="year">{t('Year')}</Label>
                                    <Input
                                        id="year"
                                        type="number"
                                        className="w-28"
                                        value={form.data.year}
                                        onChange={(e) =>
                                            form.setData('year', e.target.value)
                                        }
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="name">{t('Name')}</Label>
                                    <Input
                                        id="name"
                                        className="w-56"
                                        value={form.data.name}
                                        onChange={(e) =>
                                            form.setData('name', e.target.value)
                                        }
                                        required
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="copy_from">
                                        {t('Start from')}
                                    </Label>
                                    <NativeSelect
                                        id="copy_from"
                                        value={form.data.copy_from}
                                        onChange={(e) =>
                                            form.setData(
                                                'copy_from',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="">{t('Empty')}</option>
                                        {versions.map((v) => (
                                            <option key={v.id} value={v.id}>
                                                {t('Copy of :name', {
                                                    name: v.name,
                                                })}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                </div>
                                <Button
                                    type="submit"
                                    disabled={form.processing}
                                >
                                    <Plus />
                                    {t('New budget')}
                                </Button>
                                <InputError
                                    message={
                                        form.errors.name ?? form.errors.year
                                    }
                                />
                            </form>
                        </CardContent>
                    </Card>
                )}
                <ul className="divide-y rounded-lg border">
                    {versions.length === 0 && (
                        <li className="p-6 text-center text-sm text-muted-foreground">
                            {t('No budgets yet.')}
                        </li>
                    )}
                    {versions.map((v) => (
                        <li
                            key={v.id}
                            className="flex items-center justify-between p-3"
                        >
                            <Link
                                href={budgets.show(v.id)}
                                className="font-medium hover:underline"
                            >
                                {v.name}
                            </Link>
                            <span className="flex items-center gap-2 text-sm text-muted-foreground">
                                {v.year}
                                <Badge
                                    variant={
                                        v.status === 'draft'
                                            ? 'outline'
                                            : 'secondary'
                                    }
                                >
                                    {v.statusLabel}
                                </Badge>
                            </span>
                        </li>
                    ))}
                </ul>
            </div>
        </>
    );
}

BudgetsIndex.layout = {
    breadcrumbs: [{ title: 'Budgets', href: budgets.index() }],
};
