import * as React from 'react';

import { cn } from '@/lib/utils';

/** An on/off switch: a button, so it needs an accessible name. */
function Switch({
    checked,
    onCheckedChange,
    className,
    ...props
}: Omit<React.ComponentProps<'button'>, 'onClick' | 'role' | 'type'> & {
    checked: boolean;
    onCheckedChange: (checked: boolean) => void;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            data-slot="switch"
            className={cn(
                'relative inline-flex h-6 w-10 shrink-0 cursor-pointer items-center rounded-full border border-transparent transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 motion-reduce:transition-none',
                checked ? 'bg-primary' : 'bg-muted-foreground/40',
                className,
            )}
            onClick={() => onCheckedChange(!checked)}
            {...props}
        >
            <span
                aria-hidden
                className={cn(
                    'pointer-events-none block size-5 rounded-full bg-background shadow-sm transition-transform motion-reduce:transition-none',
                    checked
                        ? 'translate-x-4 rtl:-translate-x-4'
                        : 'translate-x-0',
                )}
            />
        </button>
    );
}

export { Switch };
