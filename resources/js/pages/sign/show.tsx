import { Head, router, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, FileText } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import InputError from '@/components/input-error';
import { SignaturePad } from '@/components/signature-pad';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { PdfPages } from '@/components/agreements/pdf-pages';
import { useTrans } from '@/hooks/use-trans';
import { formatDate } from '@/lib/intl';
import type { Box } from '@/lib/placement-math';
import sign from '@/routes/sign';

type Props = {
    token: string;
    active: boolean;
    signer: { name: string; email: string; status: string; role: string };
    agreement: {
        title: string;
        entity: string;
        status: string;
        documentSha256: string | null;
        signedOn: string | null;
    };
    codeSent: boolean;
    signedIn: boolean;
    status: string | null;
    /** Where this signer's signature, name and date will be stamped. */
    boxes: Box[];
};

export default function SignPage({
    token,
    active,
    signer,
    agreement,
    codeSent,
    signedIn,
    status,
    boxes,
}: Props) {
    const { t, locale } = useTrans();
    // Signed earlier on paper: the person confirms the uploaded copy.
    const signedOn = agreement.signedOn
        ? formatDate(agreement.signedOn, locale)
        : null;
    const page = usePage().props as { errors: Record<string, string> };
    const [declining, setDeclining] = useState(false);
    const form = useForm({
        code: '',
        type: (signedOn ? 'confirm' : 'drawn') as 'drawn' | 'typed' | 'confirm',
        image: null as string | null,
        typed_name: signer.name,
        consent: false,
    });
    const decline = useForm({ reason: '' });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(sign.submit.url(token), { preserveScroll: true });
    };

    return (
        <>
            <Head
                title={
                    signedOn
                        ? t('Confirm: :title', { title: agreement.title })
                        : t('Sign: :title', { title: agreement.title })
                }
            />
            <div className="mx-auto flex min-h-svh max-w-3xl flex-col gap-6 p-4 sm:p-8">
                <div className="flex items-center gap-2 text-sm text-muted-foreground">
                    <AppLogoIcon className="size-6 fill-current" />
                    {agreement.entity}
                </div>
                <div>
                    <h1 className="text-2xl font-medium tracking-tight">
                        {agreement.title}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        {t('For :name', { name: signer.name })}
                    </p>
                </div>

                {(status || page.errors.agreement || page.errors.document) && (
                    <Alert
                        variant={
                            page.errors.agreement || page.errors.document
                                ? 'destructive'
                                : 'default'
                        }
                    >
                        <AlertDescription>
                            {page.errors.agreement ??
                                page.errors.document ??
                                status}
                        </AlertDescription>
                    </Alert>
                )}

                {!active ? (
                    <Card>
                        <CardContent className="flex items-center gap-3 pt-6">
                            <CheckCircle2 className="size-6 text-muted-foreground" />
                            <p className="text-sm">
                                {signer.status === 'signed' && signedOn
                                    ? t('You have confirmed this agreement.')
                                    : signer.status === 'signed'
                                      ? t(
                                            'You have signed this document. A copy is emailed when everyone has signed.',
                                        )
                                      : signer.status === 'declined' && signedOn
                                        ? t(
                                              'You said this is not the agreement you signed.',
                                          )
                                        : signer.status === 'declined'
                                          ? t(
                                                'You declined to sign this document.',
                                            )
                                          : t(
                                                'This signing link is no longer active.',
                                            )}
                            </p>
                        </CardContent>
                    </Card>
                ) : (
                    <>
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('1. Read the document')}
                                </CardTitle>
                                {signedOn && (
                                    <CardDescription>
                                        {t(
                                            'This is the copy of the agreement you signed on :date, as uploaded by :entity. Check that it is the same agreement.',
                                            {
                                                date: signedOn,
                                                entity: agreement.entity,
                                            },
                                        )}
                                    </CardDescription>
                                )}
                            </CardHeader>
                            <CardContent className="space-y-3">
                                {boxes.length > 0 ? (
                                    <>
                                        <p className="text-sm text-muted-foreground">
                                            {t(
                                                'Your signature, name and date go in the highlighted boxes.',
                                            )}
                                        </p>
                                        <div className="max-h-[70vh] overflow-y-auto rounded-md border bg-muted/40 p-3">
                                            <PdfPages
                                                url={sign.document.url(token)}
                                                overlay={(page) =>
                                                    boxes
                                                        .filter(
                                                            (b) =>
                                                                b.page === page,
                                                        )
                                                        .map((b, i) => (
                                                            <div
                                                                key={i}
                                                                className="absolute rounded-sm border-2 border-amber-500 bg-amber-300/30"
                                                                style={{
                                                                    left: `${b.x * 100}%`,
                                                                    top: `${b.y * 100}%`,
                                                                    width: `${b.w * 100}%`,
                                                                    height: `${b.h * 100}%`,
                                                                }}
                                                            />
                                                        ))
                                                }
                                            />
                                        </div>
                                    </>
                                ) : (
                                    <iframe
                                        title={agreement.title}
                                        src={sign.document.url(token)}
                                        className="h-[70vh] w-full rounded-md border"
                                    />
                                )}
                                <Button variant="outline" size="sm" asChild>
                                    <a
                                        href={sign.document.url(token)}
                                        target="_blank"
                                        rel="noreferrer noopener"
                                    >
                                        <FileText />
                                        {t('Open the PDF')}
                                    </a>
                                </Button>
                                {agreement.documentSha256 && (
                                    <p className="text-xs break-all text-muted-foreground">
                                        SHA-256 {agreement.documentSha256}
                                    </p>
                                )}
                            </CardContent>
                        </Card>

                        {!signedIn && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>
                                        {t('2. Confirm it is you')}
                                    </CardTitle>
                                    <CardDescription>
                                        {t(
                                            'We send a 6-digit code to :email.',
                                            {
                                                email: signer.email,
                                            },
                                        )}
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            router.post(
                                                sign.code.url(token),
                                                {},
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {codeSent
                                            ? t('Send a new code')
                                            : t('Send me the code')}
                                    </Button>
                                </CardContent>
                            </Card>
                        )}

                        <form onSubmit={submit}>
                            <Card>
                                <CardHeader>
                                    <CardTitle>
                                        {signedOn
                                            ? signedIn
                                                ? t('2. Confirm')
                                                : t('3. Confirm')
                                            : signedIn
                                              ? t('2. Sign')
                                              : t('3. Sign')}
                                    </CardTitle>
                                    {signedIn && (
                                        <CardDescription>
                                            {t(
                                                'You are signed in as :name, so no email code is needed.',
                                                { name: signer.name },
                                            )}
                                        </CardDescription>
                                    )}
                                </CardHeader>
                                <CardContent className="space-y-4">
                                    {!signedIn && (
                                        <div className="grid max-w-xs gap-2">
                                            <Label htmlFor="code">
                                                {t('Code from the email')}
                                            </Label>
                                            <Input
                                                id="code"
                                                inputMode="numeric"
                                                autoComplete="one-time-code"
                                                maxLength={6}
                                                value={form.data.code}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'code',
                                                        e.target.value.replace(
                                                            /\D/g,
                                                            '',
                                                        ),
                                                    )
                                                }
                                            />
                                            <InputError message={errors.code} />
                                        </div>
                                    )}
                                    {!signedOn && (
                                        <>
                                            <ToggleGroup
                                                type="single"
                                                variant="outline"
                                                value={form.data.type}
                                                onValueChange={(v) =>
                                                    v &&
                                                    form.setData(
                                                        'type',
                                                        v as 'drawn' | 'typed',
                                                    )
                                                }
                                            >
                                                <ToggleGroupItem value="drawn">
                                                    {t('Draw')}
                                                </ToggleGroupItem>
                                                <ToggleGroupItem value="typed">
                                                    {t('Type')}
                                                </ToggleGroupItem>
                                            </ToggleGroup>
                                            {form.data.type === 'drawn' ? (
                                                <SignaturePad
                                                    onChange={(png) =>
                                                        form.setData(
                                                            'image',
                                                            png,
                                                        )
                                                    }
                                                />
                                            ) : (
                                                <Input
                                                    aria-label={t(
                                                        'Your full name',
                                                    )}
                                                    value={form.data.typed_name}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'typed_name',
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="font-serif text-xl italic"
                                                />
                                            )}
                                            <InputError
                                                message={
                                                    errors.image ??
                                                    errors.typed_name
                                                }
                                            />
                                        </>
                                    )}
                                    <label className="flex items-start gap-2 text-sm">
                                        <Checkbox
                                            checked={form.data.consent}
                                            onCheckedChange={(v) =>
                                                form.setData(
                                                    'consent',
                                                    v === true,
                                                )
                                            }
                                            className="mt-0.5"
                                        />
                                        <span>
                                            {signedOn
                                                ? t(
                                                      'I confirm this is the agreement I signed on :date.',
                                                      { date: signedOn },
                                                  )
                                                : t(
                                                      'I have read the document and agree to sign it electronically. My electronic signature has the same effect as my handwritten one.',
                                                  )}
                                        </span>
                                    </label>
                                    <InputError message={errors.consent} />
                                    <div className="flex flex-wrap gap-2">
                                        <Button
                                            type="submit"
                                            disabled={
                                                form.processing ||
                                                (!signedIn &&
                                                    form.data.code.length !==
                                                        6) ||
                                                !form.data.consent
                                            }
                                        >
                                            {signedOn
                                                ? t('Confirm')
                                                : t('Sign')}
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            onClick={() =>
                                                setDeclining((v) => !v)
                                            }
                                        >
                                            {signedOn
                                                ? t('This is not my agreement')
                                                : t('Decline')}
                                        </Button>
                                    </div>
                                </CardContent>
                            </Card>
                        </form>

                        {declining && (
                            <form
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    decline.post(sign.decline.url(token), {
                                        preserveScroll: true,
                                    });
                                }}
                                className="grid gap-2"
                            >
                                <Label htmlFor="reason">
                                    {signedOn
                                        ? t('What is different?')
                                        : t('Why are you declining?')}
                                </Label>
                                <Input
                                    id="reason"
                                    value={decline.data.reason}
                                    onChange={(e) =>
                                        decline.setData(
                                            'reason',
                                            e.target.value,
                                        )
                                    }
                                    required
                                />
                                <div>
                                    <Button
                                        type="submit"
                                        variant="destructive"
                                        disabled={decline.processing}
                                    >
                                        {signedOn
                                            ? t('Tell the sender')
                                            : t('Decline to sign')}
                                    </Button>
                                </div>
                            </form>
                        )}
                    </>
                )}
            </div>
        </>
    );
}
