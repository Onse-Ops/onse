import { Checkbox } from '@/components/ui/checkbox';
import { useTrans } from '@/hooks/use-trans';

/** Whether a bank rule books by itself, and what that means. */
export function AutoPost({
    checked,
    onChange,
}: {
    checked: boolean;
    onChange: (v: boolean) => void;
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
                              'Lines imported from now on are posted right away. Possible duplicates, payments already recorded and payments of open invoices still wait for you.',
                          )
                        : t(
                              'The category and counterparty are filled in; you book the line.',
                          )}
                </span>
            </span>
        </label>
    );
}
