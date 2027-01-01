import { usePage } from '@inertiajs/react';
import { Check, Copy } from 'lucide-react';
import { useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/hooks/use-trans';

type PasswordLink = { email: string; url: string; minutes: number };

/** A password link the server couldn't email, shown once to pass it on. */
export function PasswordLinkCard() {
    const { t } = useTrans();
    const link = usePage().flash.passwordLink as
        | PasswordLink
        | null
        | undefined;
    const input = useRef<HTMLInputElement>(null);
    const [copied, setCopied] = useState<string | null>(null);

    if (!link) {
        return null;
    }

    const copy = () => {
        // Browsers offer the clipboard only over https; a home server often has none.
        if (navigator.clipboard) {
            void navigator.clipboard
                .writeText(link.url)
                .then(() => setCopied(link.url));

            return;
        }
        input.current?.select();
        if (document.execCommand('copy')) {
            setCopied(link.url);
        }
    };

    return (
        <section className="grid gap-3 surface p-4" role="status">
            <div>
                <h2 className="text-sm font-medium">
                    {t('Send this link to :email', { email: link.email })}
                </h2>
                <p className="mt-1 text-sm text-muted-foreground">
                    {t(
                        'The email could not be sent from here. Whoever opens the link sets the password, so send it only to them. It works for :n minutes and is shown once.',
                        { n: link.minutes },
                    )}
                </p>
            </div>
            <div className="flex gap-2">
                <Input
                    ref={input}
                    readOnly
                    value={link.url}
                    aria-label={t('Link')}
                    onFocus={(e) => e.target.select()}
                    className="font-mono text-xs"
                />
                <Button type="button" variant="outline" onClick={copy}>
                    {copied === link.url ? <Check /> : <Copy />}
                    {copied === link.url ? t('Copied') : t('Copy')}
                </Button>
            </div>
        </section>
    );
}
