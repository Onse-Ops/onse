import { Head, router, usePage } from '@inertiajs/react';
import AppearanceTabs from '@/components/appearance-tabs';
import Heading from '@/components/heading';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import { edit as editAppearance } from '@/routes/appearance';
import { update as updateLocale } from '@/routes/locale';

export default function Appearance() {
    const { t } = useTrans();
    const { locale, locales } = usePage().props;

    return (
        <>
            <Head title={t('Appearance & language')} />

            <h1 className="sr-only">{t('Appearance & language')}</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('Appearance')}
                    description={t(
                        'Update the appearance settings for your account',
                    )}
                />
                <AppearanceTabs />
            </div>

            <div className="mt-10 max-w-xs space-y-3">
                <Heading
                    variant="small"
                    title={t('Language')}
                    description={t('Language of the interface and emails')}
                />
                <Label htmlFor="locale" className="sr-only">
                    {t('Language')}
                </Label>
                <NativeSelect
                    id="locale"
                    value={locale}
                    onChange={(e) =>
                        router.patch(
                            updateLocale().url,
                            { locale: e.target.value },
                            { preserveScroll: true },
                        )
                    }
                >
                    {Object.entries(locales).map(([code, label]) => (
                        <option key={code} value={code}>
                            {label}
                        </option>
                    ))}
                </NativeSelect>
            </div>
        </>
    );
}

Appearance.layout = {
    breadcrumbs: [
        {
            title: 'Appearance & language',
            href: editAppearance(),
        },
    ],
};
