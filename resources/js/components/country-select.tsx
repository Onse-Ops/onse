import { useMemo } from 'react';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import { countryName } from '@/lib/intl';

export function CountrySelect({
    codes,
    value,
    onChange,
    id,
    allowEmpty = true,
}: {
    codes: string[];
    value: string;
    onChange: (code: string) => void;
    id?: string;
    allowEmpty?: boolean;
}) {
    const { t, locale } = useTrans();

    const options = useMemo(
        () =>
            codes
                .map((code) => ({ code, name: countryName(code, locale) }))
                .sort((a, b) => a.name.localeCompare(b.name, locale)),
        [codes, locale],
    );

    return (
        <NativeSelect
            id={id}
            value={value}
            onChange={(e) => onChange(e.target.value)}
        >
            {allowEmpty && <option value="">{t('Not set')}</option>}
            {options.map((o) => (
                <option key={o.code} value={o.code}>
                    {o.name} ({o.code})
                </option>
            ))}
        </NativeSelect>
    );
}
