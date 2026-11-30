import { useEffect, useId, useRef, useState } from 'react';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/hooks/use-trans';
import { lookup } from '@/routes/persons';

export type PersonOption = { id: number; name: string; legalName?: string };

/**
 * Search-as-you-type person picker backed by /persons/lookup.
 */
export function PersonPicker({
    value,
    onChange,
    id,
}: {
    value: PersonOption | null;
    onChange: (person: PersonOption | null) => void;
    id?: string;
}) {
    const { t } = useTrans();
    const listId = useId();
    const [query, setQuery] = useState(value?.name ?? '');
    const [results, setResults] = useState<PersonOption[]>([]);
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const requestId = useRef(0);

    useEffect(() => {
        if (!open) {
            return;
        }

        const current = ++requestId.current;
        const timer = setTimeout(() => {
            fetch(lookup({ query: { q: query } }).url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            })
                .then((r) => (r.ok ? r.json() : []))
                .then((rows: PersonOption[]) => {
                    if (current === requestId.current) {
                        setResults(rows);
                        setActive(0);
                    }
                })
                .catch(() => setResults([]));
        }, 200);

        return () => clearTimeout(timer);
    }, [query, open]);

    const choose = (person: PersonOption) => {
        onChange(person);
        setQuery(person.name);
        setOpen(false);
    };

    return (
        <div className="relative">
            <Input
                id={id}
                role="combobox"
                aria-expanded={open}
                aria-controls={listId}
                aria-autocomplete="list"
                autoComplete="off"
                placeholder={t('Search people')}
                value={query}
                onChange={(e) => {
                    setQuery(e.target.value);
                    setOpen(true);
                    if (value) {
                        onChange(null);
                    }
                }}
                onFocus={() => setOpen(true)}
                onBlur={() => setTimeout(() => setOpen(false), 150)}
                onKeyDown={(e) => {
                    if (!open || results.length === 0) {
                        return;
                    }
                    if (e.key === 'ArrowDown') {
                        e.preventDefault();
                        setActive((i) => Math.min(i + 1, results.length - 1));
                    } else if (e.key === 'ArrowUp') {
                        e.preventDefault();
                        setActive((i) => Math.max(i - 1, 0));
                    } else if (e.key === 'Enter') {
                        e.preventDefault();
                        choose(results[active]);
                    } else if (e.key === 'Escape') {
                        setOpen(false);
                    }
                }}
            />
            {open && (
                <ul
                    id={listId}
                    role="listbox"
                    className="absolute z-50 mt-1 max-h-60 w-full overflow-auto rounded-md border bg-popover p-1 text-sm shadow-md"
                >
                    {results.length === 0 && (
                        <li className="px-2 py-1.5 text-muted-foreground">
                            {t('No matches')}
                        </li>
                    )}
                    {results.map((person, i) => (
                        <li
                            key={person.id}
                            role="option"
                            aria-selected={i === active}
                            className={`cursor-pointer rounded px-2 py-1.5 ${i === active ? 'bg-accent text-accent-foreground' : ''}`}
                            onMouseDown={(e) => {
                                e.preventDefault();
                                choose(person);
                            }}
                            onMouseEnter={() => setActive(i)}
                        >
                            {person.name}
                            {person.legalName &&
                                person.legalName !== person.name && (
                                    <span className="ml-1 text-muted-foreground">
                                        ({person.legalName})
                                    </span>
                                )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
