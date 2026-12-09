import InputError from '@/components/input-error';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { formatDate, localeTag } from '@/lib/intl';

/** A field defined in Settings → Company fields. */
export type CustomFieldDefinition = {
    id: number;
    label: string;
    type: string;
    options: string[];
};

export type CustomFieldValue = string | boolean | null;

/** An input for one custom field, by its kind. */
export function CustomFieldInput({
    field,
    value,
    onChange,
    error,
}: {
    field: CustomFieldDefinition;
    value: CustomFieldValue | undefined;
    onChange: (value: CustomFieldValue) => void;
    error?: string;
}) {
    const id = `custom-field-${field.id}`;
    const text = typeof value === 'string' ? value : '';

    if (field.type === 'yes_no') {
        return (
            <div className="grid gap-2">
                <label className="flex items-center gap-2 pt-7 text-sm">
                    <Checkbox
                        id={id}
                        checked={value === true}
                        onCheckedChange={(on) => onChange(on === true)}
                    />
                    {field.label}
                </label>
                <InputError message={error} />
            </div>
        );
    }

    return (
        <div
            className={
                field.type === 'long_text'
                    ? 'grid gap-2 sm:col-span-2'
                    : 'grid gap-2'
            }
        >
            <Label htmlFor={id}>{field.label}</Label>
            {field.type === 'long_text' ? (
                <Textarea
                    id={id}
                    rows={3}
                    value={text}
                    onChange={(e) => onChange(e.target.value)}
                />
            ) : field.type === 'select' ? (
                <NativeSelect
                    id={id}
                    value={text}
                    onChange={(e) => onChange(e.target.value)}
                >
                    <option value="">—</option>
                    {/* A value whose choice was renamed or removed stays visible. */}
                    {text !== '' && !field.options.includes(text) && (
                        <option value={text}>{text}</option>
                    )}
                    {field.options.map((o) => (
                        <option key={o} value={o}>
                            {o}
                        </option>
                    ))}
                </NativeSelect>
            ) : (
                <Input
                    id={id}
                    type={
                        field.type === 'number'
                            ? 'number'
                            : field.type === 'date'
                              ? 'date'
                              : field.type === 'url'
                                ? 'url'
                                : 'text'
                    }
                    step={field.type === 'number' ? 'any' : undefined}
                    placeholder={field.type === 'url' ? 'https://' : undefined}
                    value={text}
                    onChange={(e) => onChange(e.target.value)}
                />
            )}
            <InputError message={error} />
        </div>
    );
}

/** A custom field's value as text (or a link) for the details list. */
export function CustomFieldDisplay({
    type,
    value,
}: {
    type: string;
    value: CustomFieldValue;
}) {
    const { t, locale } = useTrans();

    if (value === null || value === '') {
        return null;
    }
    if (type === 'yes_no') {
        return <>{value === true ? t('Yes') : t('No')}</>;
    }
    if (typeof value !== 'string') {
        return null;
    }
    if (type === 'date') {
        return <>{formatDate(value, locale)}</>;
    }
    if (
        type === 'number' &&
        value.trim() !== '' &&
        !Number.isNaN(Number(value))
    ) {
        return (
            <>
                {new Intl.NumberFormat(localeTag(locale), {
                    maximumFractionDigits: 6,
                }).format(Number(value))}
            </>
        );
    }
    if (type === 'url' && /^https?:\/\//i.test(value)) {
        return (
            <a
                href={value}
                target="_blank"
                rel="noreferrer noopener"
                className="break-all hover:underline"
            >
                {value}
            </a>
        );
    }

    return <span className="whitespace-pre-line">{value}</span>;
}
