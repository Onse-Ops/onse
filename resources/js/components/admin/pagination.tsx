import { Link } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';
import type { Paginated } from '@/types';

export function Pagination<T>({ page }: { page: Paginated<T> }) {
    const { t } = useTrans();

    if (page.last_page <= 1) {
        return null;
    }

    const prev = page.links[0]?.url ?? null;
    const next = page.links[page.links.length - 1]?.url ?? null;

    return (
        <nav
            className="flex items-center justify-between gap-4 text-sm text-muted-foreground"
            aria-label={t('Pagination')}
        >
            <span>
                {t(':from–:to of :total', {
                    from: page.from ?? 0,
                    to: page.to ?? 0,
                    total: page.total,
                })}
            </span>
            <div className="flex gap-2">
                <Button
                    variant="outline"
                    size="sm"
                    disabled={!prev}
                    asChild={!!prev}
                >
                    {prev ? (
                        <Link href={prev} preserveScroll>
                            {t('Previous')}
                        </Link>
                    ) : (
                        <span>{t('Previous')}</span>
                    )}
                </Button>
                <Button
                    variant="outline"
                    size="sm"
                    disabled={!next}
                    asChild={!!next}
                >
                    {next ? (
                        <Link href={next} preserveScroll>
                            {t('Next')}
                        </Link>
                    ) : (
                        <span>{t('Next')}</span>
                    )}
                </Button>
            </div>
        </nav>
    );
}
