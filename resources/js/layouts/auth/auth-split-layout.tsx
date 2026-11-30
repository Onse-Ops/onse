import { Link, usePage } from '@inertiajs/react';
import { Building2, FileSignature, LineChart } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { useTrans } from '@/hooks/use-trans';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

/**
 * Sign-in pages: the brand on the left (large screens), the form on the right.
 */
export default function AuthSplitLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    const { t } = useTrans();
    const { name } = usePage().props;
    const highlights = [
        {
            icon: Building2,
            text: t(
                'Every entity of the holding, its owners and its books in one place',
            ),
        },
        {
            icon: LineChart,
            text: t('Live P&L against budget, consolidated across the group'),
        },
        {
            icon: FileSignature,
            text: t(
                'Contracts, payroll and equity, signed and paid in the app',
            ),
        },
    ];

    return (
        <div className="grid min-h-svh bg-background lg:grid-cols-[1fr_minmax(28rem,40%)]">
            <aside className="relative hidden overflow-hidden bg-zinc-950 p-12 text-zinc-50 lg:flex lg:flex-col">
                {/* Soft brand glow; decorative only. */}
                <div
                    aria-hidden
                    className="pointer-events-none absolute -top-40 -left-40 size-[36rem] rounded-full bg-[radial-gradient(circle,oklch(0.55_0.12_250/0.35),transparent_65%)]"
                />
                <div
                    aria-hidden
                    className="pointer-events-none absolute -right-24 -bottom-48 size-[30rem] rounded-full bg-[radial-gradient(circle,oklch(0.6_0.1_160/0.25),transparent_65%)]"
                />

                <Link
                    href={home()}
                    className="relative flex items-center gap-3 text-lg font-semibold tracking-tight"
                >
                    <span className="flex size-10 items-center justify-center rounded-xl bg-white text-zinc-950">
                        <AppLogoIcon className="size-6 fill-current" />
                    </span>
                    {name}
                </Link>

                <div className="relative mt-auto max-w-md space-y-8">
                    <p className="text-3xl leading-tight font-semibold tracking-tight text-balance">
                        {t('Run the whole group from one control panel.')}
                    </p>
                    <ul className="space-y-4">
                        {highlights.map(({ icon: Icon, text }) => (
                            <li
                                key={text}
                                className="flex items-start gap-3 text-sm text-zinc-300"
                            >
                                <Icon
                                    className="mt-0.5 size-4 shrink-0 text-zinc-400"
                                    aria-hidden
                                />
                                {text}
                            </li>
                        ))}
                    </ul>
                </div>
                <p className="relative mt-12 text-xs text-zinc-500">
                    © {new Date().getFullYear()} {name}
                </p>
            </aside>

            <main className="flex items-center justify-center p-6 sm:p-12">
                <div className="w-full max-w-sm space-y-8">
                    <Link
                        href={home()}
                        className="flex items-center gap-2 text-base font-semibold tracking-tight lg:hidden"
                    >
                        <span className="flex size-9 items-center justify-center rounded-lg bg-primary text-primary-foreground">
                            <AppLogoIcon className="size-5 fill-current" />
                        </span>
                        {name}
                    </Link>
                    <div className="space-y-2">
                        <h1 className="text-2xl font-semibold tracking-tight text-balance">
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
