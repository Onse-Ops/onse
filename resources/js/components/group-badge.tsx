import { cn } from '@/lib/utils';

const palette: Record<string, string> = {
    slate: 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200',
    red: 'bg-red-100 text-red-700 dark:bg-red-950 dark:text-red-200',
    amber: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-200',
    green: 'bg-green-100 text-green-700 dark:bg-green-950 dark:text-green-200',
    teal: 'bg-teal-100 text-teal-700 dark:bg-teal-950 dark:text-teal-200',
    blue: 'bg-blue-100 text-blue-700 dark:bg-blue-950 dark:text-blue-200',
    violet: 'bg-violet-100 text-violet-700 dark:bg-violet-950 dark:text-violet-200',
    pink: 'bg-pink-100 text-pink-700 dark:bg-pink-950 dark:text-pink-200',
};

export function GroupBadge({ name, color }: { name: string; color: string }) {
    return (
        <span
            className={cn(
                'inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium',
                palette[color] ?? palette.slate,
            )}
        >
            {name}
        </span>
    );
}
