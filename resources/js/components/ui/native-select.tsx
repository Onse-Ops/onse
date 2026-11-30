import * as React from 'react';
import { cn } from '@/lib/utils';

/**
 * Styled native <select>: accessible, works with plain form posts and
 * useForm without extra wiring. Use Radix Select only when you need custom
 * option rendering.
 */
function NativeSelect({ className, ...props }: React.ComponentProps<'select'>) {
    return (
        <select
            data-slot="native-select"
            className={cn(
                'h-9 w-full appearance-none rounded-md border border-input bg-transparent bg-[url("data:image/svg+xml,%3Csvg%20xmlns%3D%27http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%27%20viewBox%3D%270%200%2024%2024%27%20fill%3D%27none%27%20stroke%3D%27%23888%27%20stroke-width%3D%272%27%20stroke-linecap%3D%27round%27%20stroke-linejoin%3D%27round%27%3E%3Cpath%20d%3D%27m6%209%206%206%206-6%27%2F%3E%3C%2Fsvg%3E")] bg-[length:1rem] bg-[position:right_0.75rem_center] bg-no-repeat ps-3 pe-9 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive dark:bg-input/30',
                className,
            )}
            {...props}
        />
    );
}

export { NativeSelect };
