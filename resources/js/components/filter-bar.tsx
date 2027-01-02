import { SlidersHorizontal } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetClose,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { useIsMobile } from '@/hooks/use-mobile';
import { useTrans } from '@/hooks/use-trans';

/**
 * A list's filters: side by side on a computer, behind one button on a phone
 * that says how many are set. Keep the search field outside of it.
 */
export function FilterBar({
    count,
    children,
}: {
    /** How many filters are set. */
    count: number;
    children: ReactNode;
}) {
    const { t } = useTrans();
    const phone = useIsMobile();

    if (!phone) {
        return children;
    }

    return (
        <Sheet>
            <SheetTrigger asChild>
                <Button type="button" variant="outline">
                    <SlidersHorizontal />
                    {t('Filters')}
                    {count > 0 && (
                        <span className="rounded-full bg-primary px-1.5 text-xs leading-5 text-primary-foreground tabular-nums">
                            {count}
                        </span>
                    )}
                </Button>
            </SheetTrigger>
            <SheetContent side="bottom">
                <SheetHeader className="pb-0">
                    <SheetTitle>{t('Filters')}</SheetTitle>
                    <SheetDescription className="sr-only">
                        {t('The list changes as you choose.')}
                    </SheetDescription>
                </SheetHeader>
                <div className="grid gap-3 px-4 *:w-full">{children}</div>
                <SheetFooter>
                    <SheetClose asChild>
                        <Button type="button">{t('Done')}</Button>
                    </SheetClose>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}
