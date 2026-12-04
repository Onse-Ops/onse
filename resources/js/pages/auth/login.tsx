import { Form, Head, router } from '@inertiajs/react';
import { KeyRound, LogIn } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import PasskeyVerify from '@/components/passkey-verify';
import PasswordInput from '@/components/password-input';
import TextLink from '@/components/text-link';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/hooks/use-trans';
import { store } from '@/routes/login';
import { request } from '@/routes/password';

type Props = {
    status?: string;
    error?: string;
    canResetPassword: boolean;
    /** enabled: normal form; break_glass: hidden behind ?local=1; disabled: no form */
    localLogin: 'enabled' | 'break_glass' | 'disabled';
    sso: { label: string; url: string } | null;
    /** Public demo instance: its shared accounts, one per role. */
    demoAccounts: { email: string; password: string; role: string }[] | null;
};

export default function Login({
    status,
    error,
    canResetPassword,
    localLogin,
    sso,
    demoAccounts,
}: Props) {
    const { t } = useTrans();
    const [showBreakGlass] = useState(
        () =>
            typeof window !== 'undefined' &&
            new URLSearchParams(window.location.search).has('local'),
    );
    const showPasswordForm =
        localLogin === 'enabled' ||
        (localLogin === 'break_glass' && showBreakGlass);

    return (
        <>
            <Head title={t('Log in')} />

            <div className="space-y-6">
                {status && (
                    <Alert>
                        <AlertDescription>{status}</AlertDescription>
                    </Alert>
                )}
                {error && (
                    <Alert variant="destructive">
                        <AlertDescription>{error}</AlertDescription>
                    </Alert>
                )}

                {demoAccounts && demoAccounts.length > 0 && (
                    <DemoAccounts accounts={demoAccounts} />
                )}

                {sso && (
                    <Button asChild size="lg" className="w-full">
                        {/* Full-page navigation: the OAuth redirect leaves the SPA. */}
                        <a href={sso.url} data-test="sso-login-button">
                            <KeyRound aria-hidden />
                            {t('Continue with :provider', {
                                provider: sso.label,
                            })}
                        </a>
                    </Button>
                )}

                {sso && showPasswordForm && (
                    <Divider label={t('or sign in with email')} />
                )}

                {showPasswordForm && (
                    <Form
                        {...store.form()}
                        resetOnSuccess={['password']}
                        className="grid gap-5"
                    >
                        {({ processing, errors }) => (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="email">
                                        {t('Email address')}
                                    </Label>
                                    <Input
                                        id="email"
                                        type="email"
                                        name="email"
                                        required
                                        autoFocus={!sso}
                                        autoComplete="username webauthn"
                                        placeholder="name@company.com"
                                        aria-invalid={!!errors.email}
                                        aria-describedby={
                                            errors.email
                                                ? 'email-error'
                                                : undefined
                                        }
                                        className="h-10"
                                    />
                                    <InputError
                                        id="email-error"
                                        message={errors.email}
                                    />
                                </div>

                                <div className="grid gap-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <Label htmlFor="password">
                                            {t('Password')}
                                        </Label>
                                        {canResetPassword && (
                                            <TextLink
                                                href={request()}
                                                className="text-sm"
                                            >
                                                {t('Forgot your password?')}
                                            </TextLink>
                                        )}
                                    </div>
                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        required
                                        autoComplete="current-password"
                                        aria-invalid={!!errors.password}
                                        aria-describedby={
                                            errors.password
                                                ? 'password-error'
                                                : undefined
                                        }
                                        className="h-10"
                                    />
                                    <InputError
                                        id="password-error"
                                        message={errors.password}
                                    />
                                </div>

                                <label
                                    htmlFor="remember"
                                    className="flex w-fit items-center gap-2 text-sm"
                                >
                                    <Checkbox id="remember" name="remember" />
                                    {t('Keep me signed in')}
                                </label>

                                <Button
                                    type="submit"
                                    size="lg"
                                    variant={sso ? 'outline' : 'default'}
                                    className="w-full"
                                    disabled={processing}
                                    data-test="login-button"
                                >
                                    {processing && <Spinner />}
                                    {t('Log in')}
                                </Button>
                            </>
                        )}
                    </Form>
                )}

                {showPasswordForm && localLogin === 'enabled' && (
                    <PasskeyVerify placement="after" />
                )}

                {!sso && !showPasswordForm && (
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Sign-in is not configured. Contact an administrator.',
                        )}
                    </p>
                )}
            </div>
        </>
    );
}

function DemoAccounts({
    accounts,
}: {
    accounts: NonNullable<Props['demoAccounts']>;
}) {
    const { t } = useTrans();
    const [busy, setBusy] = useState<string | null>(null);

    return (
        <section aria-labelledby="demo-accounts" className="grid gap-3">
            <div className="grid gap-1">
                <h2 id="demo-accounts" className="text-sm font-medium">
                    {t('Try the demo')}
                </h2>
                <p className="text-sm text-pretty text-muted-foreground">
                    {t(
                        'Sign in as any role to see what it can do. Data resets every night.',
                    )}
                </p>
            </div>
            <div className="grid gap-2 sm:grid-cols-2">
                {accounts.map((account) => (
                    <Button
                        key={account.email}
                        type="button"
                        variant="outline"
                        className="h-auto justify-start py-2 text-left"
                        disabled={busy !== null}
                        onClick={() =>
                            router.post(
                                store.url(),
                                {
                                    email: account.email,
                                    password: account.password,
                                },
                                {
                                    onStart: () => setBusy(account.email),
                                    onFinish: () => setBusy(null),
                                },
                            )
                        }
                    >
                        {busy === account.email ? (
                            <Spinner />
                        ) : (
                            <LogIn aria-hidden />
                        )}
                        <span className="grid min-w-0">
                            <span className="font-medium">{account.role}</span>
                            <span className="truncate text-xs font-normal text-muted-foreground">
                                {account.email}
                            </span>
                        </span>
                    </Button>
                ))}
            </div>
            <Divider label={t('or sign in with email')} />
        </section>
    );
}

function Divider({ label }: { label: string }) {
    return (
        <div className="flex items-center gap-3 text-xs text-muted-foreground">
            <span className="h-px flex-1 bg-border" />
            {label}
            <span className="h-px flex-1 bg-border" />
        </div>
    );
}

Login.layout = {
    title: 'Welcome back',
    description: 'Sign in to manage your holding.',
};
