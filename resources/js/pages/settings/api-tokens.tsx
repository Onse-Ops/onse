import { Head, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Copy, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import { formatDateTime } from '@/lib/format';
import apiTokens from '@/routes/api-tokens';

type Props = {
    tokens: {
        id: number;
        name: string;
        lastUsedAt: string | null;
        expiresAt: string | null;
        createdAt: string | null;
    }[];
    mcpUrl: string;
    plainToken: string | null;
};

export default function ApiTokens({ tokens, mcpUrl, plainToken }: Props) {
    const { t, locale } = useTrans();
    const form = useForm({ name: '', expires_in_days: '90' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            expires_in_days: d.expires_in_days || null,
        }));
        form.post(apiTokens.store.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset('name'),
        });
    };

    return (
        <>
            <Head title={t('API tokens')} />
            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('API tokens')}
                    description={t(
                        'Connect an AI assistant over MCP. A token acts as you, with your permissions; write tools create drafts unless asked to post.',
                    )}
                />
                <div className="rounded-md border p-3 text-sm">
                    <div className="text-muted-foreground">
                        {t('MCP server address')}
                    </div>
                    <code className="break-all">{mcpUrl}</code>
                    <div className="mt-1 text-xs text-muted-foreground">
                        {t(
                            'Send the token as "Authorization: Bearer <token>".',
                        )}
                    </div>
                </div>

                {plainToken && (
                    <Alert>
                        <AlertDescription className="space-y-2">
                            <p>
                                {t(
                                    'Copy the token now: it is shown only once.',
                                )}
                            </p>
                            <div className="flex items-center gap-2">
                                <code className="rounded bg-muted px-2 py-1 text-xs break-all">
                                    {plainToken}
                                </code>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="outline"
                                    aria-label={t('Copy')}
                                    onClick={() =>
                                        void navigator.clipboard.writeText(
                                            plainToken,
                                        )
                                    }
                                >
                                    <Copy />
                                </Button>
                            </div>
                        </AlertDescription>
                    </Alert>
                )}

                <form
                    onSubmit={submit}
                    className="flex flex-wrap items-end gap-3"
                >
                    <div className="grid gap-2">
                        <Label htmlFor="token-name">{t('Name')}</Label>
                        <Input
                            id="token-name"
                            className="w-56"
                            placeholder="Claude Desktop"
                            value={form.data.name}
                            onChange={(e) =>
                                form.setData('name', e.target.value)
                            }
                            required
                        />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="token-exp">{t('Expires')}</Label>
                        <NativeSelect
                            id="token-exp"
                            value={form.data.expires_in_days}
                            onChange={(e) =>
                                form.setData('expires_in_days', e.target.value)
                            }
                        >
                            <option value="30">
                                {t(':n days', { n: 30 })}
                            </option>
                            <option value="90">
                                {t(':n days', { n: 90 })}
                            </option>
                            <option value="365">
                                {t(':n days', { n: 365 })}
                            </option>
                        </NativeSelect>
                    </div>
                    <Button type="submit" disabled={form.processing}>
                        {t('Create token')}
                    </Button>
                    <InputError message={form.errors.name} />
                </form>

                <ul className="divide-y rounded-md border text-sm">
                    {tokens.length === 0 && (
                        <li className="p-4 text-muted-foreground">
                            {t('No tokens yet.')}
                        </li>
                    )}
                    {tokens.map((tok) => (
                        <li
                            key={tok.id}
                            className="flex items-center justify-between gap-2 p-3"
                        >
                            <span>
                                <span className="font-medium">{tok.name}</span>
                                <span className="block text-xs text-muted-foreground">
                                    {tok.lastUsedAt
                                        ? t('Last used :date', {
                                              date: formatDateTime(
                                                  tok.lastUsedAt,
                                                  locale,
                                              ),
                                          })
                                        : t('Never used')}
                                    {tok.expiresAt &&
                                        ` · ${t('expires :date', { date: formatDateTime(tok.expiresAt, locale) })}`}
                                </span>
                            </span>
                            <ConfirmButton
                                variant="ghost"
                                size="icon"
                                aria-label={t('Revoke')}
                                title={t('Revoke this token?')}
                                description={t(
                                    'Assistants using it lose access at once.',
                                )}
                                confirmLabel={t('Revoke')}
                                onConfirm={() =>
                                    action.delete(
                                        apiTokens.destroy.url(tok.id),
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <Trash2 />
                            </ConfirmButton>
                        </li>
                    ))}
                </ul>
            </div>
        </>
    );
}
