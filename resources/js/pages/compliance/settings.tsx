import { Head, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import complianceSettings from '@/routes/compliance/settings';

type Settings = {
    ubo_threshold: number;
    address_max_age_months: number | null;
    directors_manage: boolean;
    officer: string[];
    owner: string[];
};

type Role = 'officer' | 'owner';

/**
 * Settings → Compliance: who counts as a beneficial owner, and what
 * officers and owners must provide. Applies to every company.
 */
export default function ComplianceSettings({
    settings,
    requirements,
}: {
    settings: Settings;
    requirements: { value: string; label: string }[];
}) {
    const { t } = useTrans();
    const form = useForm({
        ubo_threshold: String(settings.ubo_threshold),
        address_max_age_months:
            settings.address_max_age_months === null
                ? ''
                : String(settings.address_max_age_months),
        directors_manage: settings.directors_manage,
        officer: settings.officer,
        owner: settings.owner,
    });

    const toggle = (role: Role, key: string, on: boolean) =>
        form.setData(
            role,
            on
                ? [...form.data[role], key]
                : form.data[role].filter((k) => k !== key),
        );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            ubo_threshold: Number(d.ubo_threshold),
            address_max_age_months:
                d.address_max_age_months === ''
                    ? null
                    : Number(d.address_max_age_months),
        }));
        form.put(complianceSettings.update.url(), { preserveScroll: true });
    };

    return (
        <>
            <Head title={t('Compliance')} />
            <form onSubmit={submit} className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Compliance')}
                    description={t(
                        "What every company's officers and beneficial owners must provide. The Compliance tab of each company shows who is complete.",
                    )}
                />

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Beneficial owners')}</CardTitle>
                        <CardDescription>
                            {t(
                                'A person who holds at least this share, directly or through other companies, counts as a beneficial owner.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid max-w-md gap-4 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="ubo-threshold">
                                {t('Threshold, %')}
                            </Label>
                            <Input
                                id="ubo-threshold"
                                type="number"
                                inputMode="numeric"
                                min={1}
                                max={100}
                                required
                                value={form.data.ubo_threshold}
                                onChange={(e) =>
                                    form.setData(
                                        'ubo_threshold',
                                        e.target.value,
                                    )
                                }
                            />
                            <InputError message={form.errors.ubo_threshold} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="address-age">
                                {t('Proof of address valid for, months')}
                            </Label>
                            <Input
                                id="address-age"
                                type="number"
                                inputMode="numeric"
                                min={1}
                                max={36}
                                placeholder={t('until it expires')}
                                value={form.data.address_max_age_months}
                                onChange={(e) =>
                                    form.setData(
                                        'address_max_age_months',
                                        e.target.value,
                                    )
                                }
                            />
                            <InputError
                                message={form.errors.address_max_age_months}
                            />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Who handles the files')}</CardTitle>
                        <CardDescription>
                            {t(
                                'Roles with the compliance permissions (Settings → Roles) handle the files of their companies. By default: Compliance and Finance.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="directors-manage"
                                checked={form.data.directors_manage}
                                onCheckedChange={(v) =>
                                    form.setData('directors_manage', v === true)
                                }
                            />
                            <div className="grid gap-1">
                                <Label htmlFor="directors-manage">
                                    {t('Directors handle their own company')}
                                </Label>
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        'A user linked to an active director of a company can see it and handle its compliance files, while the office lasts. No role needed.',
                                    )}
                                </p>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('Required documents')}</CardTitle>
                        <CardDescription>
                            {t(
                                'Someone who is both an officer and an owner needs both lists. Source of funds kept for one company counts only there.',
                            )}
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <table className="w-full text-sm wrap-anywhere hyphens-auto sm:w-auto">
                            <thead>
                                <tr className="text-left text-muted-foreground">
                                    <th className="py-2 pe-3 font-normal sm:pe-6">
                                        {t('Document')}
                                    </th>
                                    <th className="px-2 py-2 text-center font-normal sm:px-3">
                                        {t('Officers')}
                                    </th>
                                    <th className="px-2 py-2 text-center font-normal sm:px-3">
                                        {t('Beneficial owners')}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {requirements.map((r) => (
                                    <tr key={r.value} className="border-t">
                                        <td className="py-2 pe-3 sm:pe-6">
                                            {r.label}
                                        </td>
                                        {(['officer', 'owner'] as Role[]).map(
                                            (role) => (
                                                <td
                                                    key={role}
                                                    className="px-2 py-2 text-center sm:px-3"
                                                >
                                                    <Checkbox
                                                        aria-label={`${r.label}: ${role === 'officer' ? t('Officers') : t('Beneficial owners')}`}
                                                        checked={form.data[
                                                            role
                                                        ].includes(r.value)}
                                                        onCheckedChange={(v) =>
                                                            toggle(
                                                                role,
                                                                r.value,
                                                                v === true,
                                                            )
                                                        }
                                                    />
                                                </td>
                                            ),
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        <InputError
                            message={form.errors.officer ?? form.errors.owner}
                        />
                    </CardContent>
                </Card>

                <div>
                    <Button type="submit" disabled={form.processing}>
                        {form.processing && <Spinner />}
                        {t('Save')}
                    </Button>
                </div>
            </form>
        </>
    );
}

ComplianceSettings.layout = {
    breadcrumbs: [{ title: 'Compliance', href: complianceSettings.edit() }],
};
