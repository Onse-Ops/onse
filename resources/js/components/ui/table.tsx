import * as React from 'react';
import { cn } from '@/lib/utils';

/**
 * On a phone, `<Table phone="lines">` shows each row as a line of a list: every
 * cell says what it is there (styles in app.css, product/mobile.md §4). Cells
 * without a role take the full width, such as "nothing here".
 * - title, amount: the first line; `data-row-link` on the title's link makes
 *   the whole line open it
 * - detail, status, actions: the line below
 * - group: a small heading above, when it isn't empty
 * - select: the checkbox at the start
 * - hidden: not on a phone
 */
type PhoneRole =
    | 'title'
    | 'amount'
    | 'detail'
    | 'status'
    | 'actions'
    | 'group'
    | 'select'
    | 'hidden';

/** Lines lose the roles a browser gives a table, so each part names its own. */
const Lines = React.createContext(false);
const useRole = (role: string) => (React.useContext(Lines) ? role : undefined);

function Table({
    className,
    phone,
    ...props
}: React.ComponentProps<'table'> & { phone?: 'lines' }) {
    return (
        <Lines.Provider value={phone === 'lines'}>
            <div
                data-slot="table-container"
                className="relative w-full overflow-x-auto"
            >
                <table
                    role={phone && 'table'}
                    data-phone={phone}
                    className={cn('w-full caption-bottom text-sm', className)}
                    {...props}
                />
            </div>
        </Lines.Provider>
    );
}

function TableHeader({ className, ...props }: React.ComponentProps<'thead'>) {
    const role = useRole('rowgroup');

    return (
        <thead
            role={role}
            className={cn(
                '[&_tr]:border-b [&_tr]:hover:bg-transparent',
                className,
            )}
            {...props}
        />
    );
}

function TableBody({ className, ...props }: React.ComponentProps<'tbody'>) {
    const role = useRole('rowgroup');

    return (
        <tbody
            role={role}
            className={cn('[&_tr:last-child]:border-0', className)}
            {...props}
        />
    );
}

function TableRow({ className, ...props }: React.ComponentProps<'tr'>) {
    const role = useRole('row');

    return (
        <tr
            role={role}
            className={cn(
                'border-b border-border/70 transition-colors hover:bg-accent/40 data-[state=selected]:bg-accent/60',
                className,
            )}
            {...props}
        />
    );
}

/** Column names are not shown on a phone, only what works: select all, sort. */
function TableHead({
    className,
    phone,
    ...props
}: React.ComponentProps<'th'> & { phone?: 'select' | 'sort' }) {
    const role = useRole('columnheader');

    return (
        <th
            role={role}
            data-phone={phone}
            className={cn(
                'h-9 px-3 text-start align-middle text-xs font-semibold whitespace-nowrap text-foreground first:ps-4 last:pe-4',
                className,
            )}
            {...props}
        />
    );
}

function TableCell({
    className,
    phone,
    phoneLabel,
    ...props
}: React.ComponentProps<'td'> & {
    phone?: PhoneRole;
    /** The column's name, where the value alone doesn't say what it is. */
    phoneLabel?: string;
}) {
    const role = useRole('cell');

    return (
        <td
            role={role}
            data-phone={phone}
            data-phone-label={phoneLabel}
            className={cn('px-3 py-2.5 align-middle first:ps-4 last:pe-4', className)}
            {...props}
        />
    );
}

/** Totals row(s): a heavier rule and bold figures. */
function TableFooter({ className, ...props }: React.ComponentProps<'tfoot'>) {
    const role = useRole('rowgroup');

    return (
        <tfoot
            role={role}
            className={cn(
                'border-t-2 border-border bg-muted/40 font-semibold [&_tr]:border-0 [&_tr]:hover:bg-transparent',
                className,
            )}
            {...props}
        />
    );
}

export {
    Table,
    TableBody,
    TableCell,
    TableFooter,
    TableHead,
    TableHeader,
    TableRow,
};
