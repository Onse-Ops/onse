import InputError from '@/components/input-error';
import { Checkbox } from '@/components/ui/checkbox';
import { useTrans } from '@/hooks/use-trans';

/** Whether a bank rule books by itself, and what that means. */
export function AutoPost({
    checked,
    onChange,
    error,
}: {
    checked: boolean;
    onChange: (v: boolean) => void;
    error?: string;
}) {
    const { t } = useTrans();

    return (
        <label className="flex items-start gap-2 text-sm">
            <Checkbox
                className="mt-0.5"
                checked={checked}
                onCheckedChange={(v) => onChange(v === true)}
            />
            <span>
                {t('Book new lines by itself')}
                <span className="block text-xs text-muted-foreground">
                    {checked
                        ? t(
                              'Lines imported from now on are posted right away. What may be in the books already still waits for you: possible duplicates, recorded payments, open invoices, salaries.',
                          )
                        : t(
                              'The category and counterparty are filled in; you book the line.',
                          )}
                </span>
                <InputError message={error} />
            </span>
        </label>
    );
}
