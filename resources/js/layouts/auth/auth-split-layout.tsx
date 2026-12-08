import { Link, usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { useTrans } from '@/hooks/use-trans';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

/** Illustration rows of the sign-in panel: company code, figure, bar share. */
const SAMPLE = [
    { code: 'HQ', amount: '412 300', share: 100 },
    { code: 'OPS', amount: '186 950', share: 45 },
    { code: 'LABS', amount: '74 120', share: 18 },
];

/**
 * Sign-in pages: the colour field and a glimpse of the product on the left
 * (large screens), the form on the right.
 */
export default function AuthSplitLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const { t } = useTrans();
    const { name } = usePage().props;

    return (
        <div className="grid min-h-svh bg-background lg:grid-cols-[1fr_minmax(28rem,40%)]">
            <aside className="relative hidden overflow-hidden p-3 lg:flex">
                <div className="glow-field relative flex flex-1 flex-col overflow-hidden rounded-2xl p-10 text-white">
                    <Link
                        href={home()}
                        className="relative flex items-center gap-2.5 text-lg font-medium tracking-tight"
                    >
                        <AppLogoIcon className="size-7 fill-current" />
                        {name}
                    </Link>

                    {/* A glimpse of the dashboard; decorative only. */}
                    <div
                        aria-hidden
                        className="relative my-auto w-full max-w-sm self-center rounded-xl border border-white/40 bg-background/90 p-5 text-foreground shadow-2xl shadow-black/20 backdrop-blur"
                    >
                        <div className="eyebrow">{t('Cash and wallets')}</div>
                        <div className="mt-1 text-[1.75rem] leading-tight font-medium tracking-[-0.02em] tabular-nums">
                            673 370
                            <span className="ms-1 text-[0.6em] font-normal text-muted-foreground">
                                EUR
                            </span>
                        </div>
                        <ul className="mt-4 space-y-2.5 text-xs">
                            {SAMPLE.map((row) => (
                                <li key={row.code} className="space-y-1">
                                    <div className="flex justify-between gap-2">
                                        <span className="font-mono text-muted-foreground">
                                            {row.code}
                                        </span>
                                        <span className="tabular-nums">
                                            {row.amount}
                                        </span>
                                    </div>
                                    <div className="h-1.5 overflow-hidden rounded-full bg-muted">
                                        <div
                                            className="h-full rounded-full bg-chart-1"
                                            style={{ width: `${row.share}%` }}
                                        />
                                    </div>
                                </li>
                            ))}
                        </ul>
                        <div className="mt-4 flex items-baseline justify-between border-t pt-3 text-sm">
                            <span className="text-muted-foreground">
                                {t('Net profit')}
                            </span>
                            <span className="font-medium text-positive tabular-nums double-rule">
                                +48 210
                            </span>
                        </div>
                    </div>

                    <div className="relative max-w-md space-y-3">
                        <p className="text-3xl leading-tight font-medium tracking-tight text-balance">
                            {t('The back office for every company you run.')}
                        </p>
                        <p className="text-sm text-pretty text-white/80">
                            {t(
                                'Books, people and payroll for one company or twenty.',
                            )}
                        </p>
                    </div>
                </div>
            </aside>

            <main className="flex items-center justify-center p-6 sm:p-12">
                <div className="w-full max-w-sm space-y-8">
                    <Link
                        href={home()}
                        className="flex items-center gap-2 text-base font-medium tracking-tight lg:hidden"
                    >
                        <AppLogoIcon className="size-6 fill-current text-primary" />
                        {name}
                    </Link>
                    <div className="space-y-2">
                        <h1 className="text-2xl font-medium tracking-tight text-balance">
                            {t(title ?? '')}
                        </h1>
                        {description && (
                            <p className="text-sm text-pretty text-muted-foreground">
                                {t(description)}
                            </p>
                        )}
                    </div>
                    {children}
                </div>
            </main>
        </div>
    );
}
