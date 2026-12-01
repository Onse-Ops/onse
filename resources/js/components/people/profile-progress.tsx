import { Check, Circle } from 'lucide-react';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';

export type ProfileSummary = {
    items: { key: string; label: string; step: string; done: boolean }[];
    done: number;
    total: number;
    complete: boolean;
    completedAt: string | null;
};

/** "5 of 8 filled in" with a bar and, optionally, the checklist. */
export function ProfileProgress({
    profile,
    showItems = true,
}: {
    profile: ProfileSummary;
    showItems?: boolean;
}) {
    const { t } = useTrans();
    const pct = Math.round((profile.done / Math.max(profile.total, 1)) * 100);

    return (
        <div className="space-y-3">
            <div className="flex items-center gap-3">
                <div
                    className="h-2 flex-1 overflow-hidden rounded-full bg-muted"
                    role="progressbar"
                    aria-valuemin={0}
                    aria-valuemax={profile.total}
                    aria-valuenow={profile.done}
                    aria-label={t('Profile')}
                >
                    <div
                        className={cn(
                            'h-full rounded-full transition-[width]',
                            profile.complete ? 'bg-positive' : 'bg-primary',
                        )}
                        style={{ width: `${pct}%` }}
                    />
                </div>
                <span className="text-sm text-muted-foreground tabular-nums">
                    {t(':done of :total', {
                        done: profile.done,
                        total: profile.total,
                    })}
                </span>
            </div>
            {showItems && (
                <ul className="grid gap-1.5 text-sm sm:grid-cols-2">
                    {profile.items.map((i) => (
                        <li key={i.key} className="flex items-center gap-2">
                            {i.done ? (
                                <Check className="size-4 shrink-0 text-positive" />
                            ) : (
                                <Circle className="size-4 shrink-0 text-muted-foreground" />
                            )}
                            <span
                                className={cn(
                                    !i.done && 'text-muted-foreground',
                                )}
                            >
                                {i.label}
                            </span>
                            <span className="sr-only">
                                {i.done ? t('Done') : t('Missing')}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
