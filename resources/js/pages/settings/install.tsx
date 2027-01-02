import { Head } from '@inertiajs/react';
import { Download } from 'lucide-react';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';
import { isInstalled, useInstallOffer } from '@/lib/install';
import { install as installPage } from '@/routes/settings';

export default function Install() {
    const { t } = useTrans();
    const install = useInstallOffer();

    const ways = [
        {
            title: t('iPhone and iPad'),
            steps: [
                t('Open this page in Safari.'),
                t('Tap Share, then “Add to Home Screen”.'),
                t('Open the app and sign in once more.'),
            ],
        },
        {
            title: t('Android'),
            steps: [
                t('Open this page in Chrome.'),
                t('Open the browser menu (⋮) and tap “Install app”.'),
            ],
        },
        {
            title: t('Computer'),
            steps: [
                t(
                    'In Chrome or Edge, click the install icon in the address bar.',
                ),
            ],
        },
    ];

    return (
        <>
            <Head title={t('Install the app')} />

            <h1 className="sr-only">{t('Install the app')}</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('Install the app')}
                    description={t(
                        'An icon on your home screen that opens without the browser around it.',
                    )}
                />

                {isInstalled() ? (
                    <p className="text-sm">
                        {t('You are using the installed app.')}
                    </p>
                ) : (
                    <>
                        {!window.isSecureContext && (
                            <p className="rounded-lg border p-4 text-sm">
                                {t(
                                    'This address is not secure (http). Android and computers install the app only from an https address; on an iPhone it works without the “no connection” page.',
                                )}
                            </p>
                        )}
                        {install && (
                            <Button onClick={install}>
                                <Download />
                                {t('Install the app')}
                            </Button>
                        )}
                        {ways.map((way) => (
                            <section key={way.title} className="space-y-2">
                                <h3 className="text-sm font-medium">
                                    {way.title}
                                </h3>
                                <ol className="list-decimal space-y-1 pl-5 text-sm text-muted-foreground">
                                    {way.steps.map((step) => (
                                        <li key={step}>{step}</li>
                                    ))}
                                </ol>
                            </section>
                        ))}
                    </>
                )}
            </div>

            <div className="space-y-2">
                <Heading
                    variant="small"
                    title={t('What stays on the device')}
                    description={t(
                        'The app needs a connection and keeps none of your figures or documents on the device. Files you download yourself stay there.',
                    )}
                />
            </div>
        </>
    );
}

Install.layout = {
    breadcrumbs: [
        {
            title: 'Install the app',
            href: installPage(),
        },
    ],
};
