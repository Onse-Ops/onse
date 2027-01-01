import type { ReactNode } from 'react';
import { useSectionTabs } from '@/components/section-tabs';

/**
 * The page title, its one-line description and the page's actions.
 * Under a section header (title + tabs) it shrinks to a subheading, and
 * drops a title that only repeats the section's.
 */
export function PageHeader({
    title,
    description,
    actions,
}: {
    title: string;
    description?: string;
    actions?: ReactNode;
}) {
    const section = useSectionTabs();
    const sub = section !== null;
    const showTitle = !sub || title !== section.section.title;

    if (sub && !showTitle && !description && !actions) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-start justify-between gap-4">
            <div className="space-y-0.5">
                {showTitle &&
                    (sub ? (
                        <h2 className="text-lg font-semibold tracking-tight">
                            {title}
                        </h2>
                    ) : (
                        <h1 className="text-[1.75rem] leading-tight font-semibold tracking-[-0.02em]">
                            {title}
                        </h1>
                    ))}
                {description && (
                    <p className="text-sm text-muted-foreground">
                        {description}
                    </p>
                )}
            </div>
            {actions && <div className="flex flex-wrap gap-2">{actions}</div>}
        </div>
    );
}
