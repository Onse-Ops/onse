import { Link, usePage } from '@inertiajs/react';
import {
    ArrowLeftRight,
    Menu,
    Minus,
    Plus,
    type LucideIcon,
} from 'lucide-react';
import { useState, type ReactNode } from 'react';
import {
    Sheet,
    SheetContent,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { useSidebar } from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useNavigation } from '@/hooks/use-navigation';
import { useTrans } from '@/hooks/use-trans';
import { locate, phoneSections, sectionHref } from '@/lib/navigation';
import { cn } from '@/lib/utils';
import transactions from '@/routes/finance/transactions';

const item =
    'relative flex min-w-0 flex-1 flex-col items-center justify-center gap-0.5 rounded-md px-0.5 text-[0.6875rem] leading-4 font-medium outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50';

/**
 * The bottom bar on a phone: the places used most, recording something, and
 * the menu with everything else. Hidden while typing (app.css), where the
 * keyboard needs the room.
 */
export function PhoneBar() {
    const { t } = useTrans();
    const { auth } = usePage().props;
    const { openMobile, setOpenMobile } = useSidebar();
    const { currentUrl } = useCurrentUrl();
    const nav = useNavigation();
    const places = phoneSections(nav);
    const all = [...nav.main.flatMap((g) => g.sections), ...nav.footer];
    const current = locate(all, currentUrl)?.section.key;
    const elsewhere = all.some(
        (s) => (s.badge ?? 0) > 0 && !places.includes(s),
    );
    const links = places.map((section) => {
        const active = section.key === current;

        return (
            <Link
                key={section.key}
                href={sectionHref(section)}
                prefetch
                aria-current={active ? 'page' : undefined}
                className={cn(
                    item,
                    active ? 'text-primary' : 'text-muted-foreground',
                )}
            >
                <section.icon className="size-5" aria-hidden />
                <span className="max-w-full truncate">{section.title}</span>
                {!!section.badge && section.badge > 0 && (
                    <span className="absolute start-1/2 top-1 ms-1.5 rounded-full bg-primary px-1 text-[0.625rem] leading-4 text-primary-foreground tabular-nums">
                        {section.badge > 99 ? '99+' : section.badge}
                    </span>
                )}
            </Link>
        );
    });

    return (
        <nav
            aria-label={t('Main navigation')}
            data-slot="phone-bar"
            className="fixed inset-x-0 bottom-0 z-30 flex h-(--phone-bar) gap-0.5 border-t bg-background px-1 pb-[env(safe-area-inset-bottom)] md:hidden print:hidden"
        >
            {links.slice(0, 2)}
            {auth.can['finance.post'] && <RecordSheet />}
            {links.slice(2)}
            <button
                type="button"
                aria-expanded={openMobile}
                onClick={() => setOpenMobile(true)}
                className={cn(
                    item,
                    current && places.every((s) => s.key !== current)
                        ? 'text-primary'
                        : 'text-muted-foreground',
                )}
            >
                <Menu className="size-5" aria-hidden />
                <span className="max-w-full truncate">{t('Menu')}</span>
                {elsewhere && (
                    <span className="absolute start-1/2 top-1.5 ms-2 size-2 rounded-full bg-primary" />
                )}
            </button>
        </nav>
    );
}

/** What can be recorded, from the + in the middle of the bar. */
function RecordSheet() {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const row = (type: string, Icon: LucideIcon, label: ReactNode) => (
        <Link
            href={transactions.create(type)}
            onClick={() => setOpen(false)}
            className="flex min-h-14 items-center gap-3 rounded-lg px-3 text-base font-medium outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50 active:bg-accent"
        >
            <span className="flex size-9 items-center justify-center rounded-full bg-accent text-accent-foreground">
                <Icon className="size-4" aria-hidden />
            </span>
            {label}
        </Link>
    );

    return (
        <Sheet open={open} onOpenChange={setOpen}>
            <SheetTrigger
                aria-label={t('What to record?')}
                className="flex flex-1 items-center justify-center rounded-md outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
            >
                <span className="flex size-11 items-center justify-center rounded-full bg-primary text-primary-foreground shadow-sm">
                    <Plus className="size-5" aria-hidden />
                </span>
            </SheetTrigger>
            <SheetContent side="bottom" aria-describedby={undefined}>
                <SheetHeader className="pb-0">
                    <SheetTitle>{t('What to record?')}</SheetTitle>
                </SheetHeader>
                <div className="grid gap-1 px-2 pb-2">
                    {row('expense', Minus, t('Expense'))}
                    {row('income', Plus, t('Income'))}
                    {row('transfer', ArrowLeftRight, t('Transfer'))}
                </div>
            </SheetContent>
        </Sheet>
    );
}
