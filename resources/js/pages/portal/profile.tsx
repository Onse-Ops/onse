import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Check } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { CountrySelect } from '@/components/country-select';
import InputError from '@/components/input-error';
import {
    DocumentsCard,
    type DocumentType,
    type PersonDocumentRow,
} from '@/components/people/documents-card';
import {
    PayoutForm,
    type PayoutOptions,
} from '@/components/people/payout-form';
import {
    ProfileProgress,
    type ProfileSummary,
} from '@/components/people/profile-progress';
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
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';
import { portal } from '@/routes';
import portalRoutes from '@/routes/portal';

type Step = 'personal' | 'tax' | 'documents' | 'payout' | 'review';

type Props = {
    person: {
        id: number;
        legal_name: string;
        preferred_name: string | null;
        email: string | null;
        phone: string | null;
        date_of_birth: string | null;
        share_birthday: boolean;
        emergency_contact: string | null;
        citizenship: string | null;
        tax_residency: string | null;
        tax_id: string | null;
        address: string | null;
    };
    payout: {
        current: Record<string, string | null> | null;
        pending: Record<string, string | null> | null;
    };
    payoutOptions: PayoutOptions;
    documents: PersonDocumentRow[];
    documentTypes: DocumentType[];
    /** Companies that asked for documents still missing. */
    requested: { company: string; items: string[] }[];
    countries: string[];
    profile: ProfileSummary;
    /** In order; no payout step while employment is off. */
    steps: Step[];
    step: Step;
};

const go = (step: Step) =>
    router.get(
        portalRoutes.profile.url({ query: { step } }),
        {},
        { preserveScroll: false, preserveState: false },
    );

export default function ProfileWizard(props: Props) {
    const { t } = useTrans();
    const index = props.steps.indexOf(props.step);
    const labels: Record<Step, string> = {
        personal: t('About you'),
        tax: t('Citizenship and tax'),
        documents: t('Documents'),
        payout: t('Payout'),
        review: t('Review'),
    };
    const missing = (step: Step) =>
        props.profile.items.some((i) => i.step === step && !i.done);

    return (
        <>
            <Head title={t('My profile')} />
            <div className="flex max-w-3xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('My profile')}
                    description={t(
                        'Your details stay private: only you and the people team can see them.',
                    )}
                />

                <nav aria-label={t('Steps')}>
                    <ol className="flex gap-1.5">
                        {props.steps.map((s, i) => (
                            <li key={s} className="flex-1">
                                <button
                                    type="button"
                                    onClick={() => go(s)}
                                    aria-current={
                                        s === props.step ? 'step' : undefined
                                    }
                                    className="group flex w-full flex-col gap-1.5 text-left"
                                >
                                    <span
                                        className={cn(
                                            'h-1.5 rounded-full',
                                            i <= index
                                                ? 'bg-primary'
                                                : 'bg-muted',
                                        )}
                                    />
                                    <span
                                        className={cn(
                                            'hidden text-xs sm:flex sm:items-center sm:gap-1',
                                            s === props.step
                                                ? 'font-medium'
                                                : 'text-muted-foreground group-hover:text-foreground',
                                        )}
                                    >
                                        {s !== 'review' && !missing(s) && (
                                            <Check className="size-3 text-positive" />
                                        )}
                                        {labels[s]}
                                    </span>
                                </button>
                            </li>
                        ))}
                    </ol>
                    <p className="mt-2 text-sm text-muted-foreground sm:hidden">
                        {t('Step :n of :total: :name', {
                            n: index + 1,
                            total: props.steps.length,
                            name: labels[props.step],
                        })}
                    </p>
                </nav>

                {props.step === 'personal' && <PersonalStep {...props} />}
                {props.step === 'tax' && <TaxStep {...props} />}
                {props.step === 'documents' && <DocumentsStep {...props} />}
                {props.step === 'payout' && <PayoutStep {...props} />}
                {props.step === 'review' && <ReviewStep {...props} />}
            </div>
        </>
    );
}

function StepNav({
    back,
    next,
    processing,
    submit = true,
    nextLabel,
}: {
    back?: Step;
    next?: Step;
    processing?: boolean;
    submit?: boolean;
    nextLabel?: string;
}) {
    const { t } = useTrans();

    return (
        <div className="flex flex-wrap items-center justify-between gap-2">
            {back ? (
                <Button type="button" variant="ghost" onClick={() => go(back)}>
                    <ArrowLeft />
                    {t('Back')}
                </Button>
            ) : (
                <Button variant="ghost" asChild>
                    <Link href={portal()}>{t('Later')}</Link>
                </Button>
            )}
            {submit ? (
                <Button type="submit" disabled={processing}>
                    {processing && <Spinner />}
                    {nextLabel ?? t('Save and continue')}
                    <ArrowRight />
                </Button>
            ) : (
                next && (
                    <Button type="button" onClick={() => go(next)}>
                        {nextLabel ?? t('Continue')}
                        <ArrowRight />
                    </Button>
                )
            )}
        </div>
    );
}

function Field({
    id,
    label,
    hint,
    error,
    children,
    className,
}: {
    id: string;
    label: string;
    hint?: string;
    error?: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('grid min-w-0 content-start gap-2', className)}>
            <Label htmlFor={id}>{label}</Label>
            {children}
            {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
            <InputError message={error} />
        </div>
    );
}

function useStepForm(data: Record<string, string>, next: Step) {
    const form = useForm<Record<string, string>>(data);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.put(portalRoutes.profile.update.url(), {
            preserveScroll: true,
            onSuccess: () => go(next),
        });
    };

    return { form, submit };
}

function PersonalStep({ person }: Props) {
    const { t } = useTrans();
    const { form, submit } = useStepForm(
        {
            legal_name: person.legal_name,
            preferred_name: person.preferred_name ?? '',
            date_of_birth: person.date_of_birth ?? '',
            share_birthday: person.share_birthday ? '1' : '0',
            phone: person.phone ?? '',
            emergency_contact: person.emergency_contact ?? '',
        },
        'tax',
    );

    return (
        <form onSubmit={submit} className="flex flex-col gap-6">
            <Card>
                <CardHeader>
                    <CardTitle>{t('About you')}</CardTitle>
                    <CardDescription>
                        {t(
                            'Your name exactly as in your passport: it goes into your contracts.',
                        )}
                    </CardDescription>
                </CardHeader>
                <CardContent className="grid gap-4 sm:grid-cols-2">
                    <Field
                        id="legal_name"
                        label={t('Full legal name')}
                        hint={t('As in your passport, in Latin letters.')}
                        error={form.errors.legal_name}
                    >
                        <Input
                            id="legal_name"
                            autoComplete="name"
                            value={form.data.legal_name}
                            onChange={(e) =>
                                form.setData('legal_name', e.target.value)
                            }
                            required
                        />
                    </Field>
                    <Field
                        id="preferred_name"
                        label={t('Preferred name')}
                        hint={t('What colleagues call you (optional).')}
                        error={form.errors.preferred_name}
                    >
                        <Input
                            id="preferred_name"
                            autoComplete="nickname"
                            value={form.data.preferred_name}
                            onChange={(e) =>
                                form.setData('preferred_name', e.target.value)
                            }
                        />
                    </Field>
                    <Field
                        id="date_of_birth"
                        label={t('Date of birth')}
                        error={form.errors.date_of_birth}
                    >
                        <Input
                            id="date_of_birth"
                            type="date"
                            autoComplete="bday"
                            className="w-full min-w-0 appearance-none"
                            value={form.data.date_of_birth}
                            onChange={(e) =>
                                form.setData('date_of_birth', e.target.value)
                            }
                        />
                        <label className="flex items-start gap-2 text-sm">
                            <Checkbox
                                className="mt-0.5"
                                checked={form.data.share_birthday === '1'}
                                onCheckedChange={(v) =>
                                    form.setData(
                                        'share_birthday',
                                        v === true ? '1' : '0',
                                    )
                                }
                            />
                            {t(
                                'Show my birthday (day and month, not the year) to colleagues on the calendar',
                            )}
                        </label>
                    </Field>
                    <Field
                        id="phone"
                        label={t('Phone')}
                        hint={t('With country code, e.g. +380 67 123 4567.')}
                        error={form.errors.phone}
                    >
                        <Input
                            id="phone"
                            type="tel"
                            autoComplete="tel"
                            value={form.data.phone}
                            onChange={(e) =>
                                form.setData('phone', e.target.value)
                            }
                        />
                    </Field>
                    <Field
                        id="emergency_contact"
                        label={t('Emergency contact')}
                        hint={t(
                            'Name, relation and phone of someone we can call (optional).',
                        )}
                        error={form.errors.emergency_contact}
                        className="sm:col-span-2"
                    >
                        <Textarea
                            id="emergency_contact"
                            rows={2}
                            value={form.data.emergency_contact}
                            onChange={(e) =>
                                form.setData(
                                    'emergency_contact',
                                    e.target.value,
                                )
                            }
                        />
                    </Field>
                </CardContent>
            </Card>
            <StepNav processing={form.processing} />
        </form>
    );
}

function TaxStep({ person, countries }: Props) {
    const { t } = useTrans();
    const { form, submit } = useStepForm(
        {
            citizenship: person.citizenship ?? '',
            tax_residency: person.tax_residency ?? '',
            tax_id: person.tax_id ?? '',
            address: person.address ?? '',
        },
        'documents',
    );

    return (
        <form onSubmit={submit} className="flex flex-col gap-6">
            <Card>
                <CardHeader>
                    <CardTitle>{t('Citizenship and tax')}</CardTitle>
                    <CardDescription>
                        {t(
                            'Where you pay taxes decides how your pay is handled. Ask the people team if you are not sure.',
                        )}
                    </CardDescription>
                </CardHeader>
                <CardContent className="grid gap-4 sm:grid-cols-2">
                    <Field
                        id="citizenship"
                        label={t('Citizenship')}
                        error={form.errors.citizenship}
                    >
                        <CountrySelect
                            id="citizenship"
                            codes={countries}
                            value={form.data.citizenship}
                            onChange={(v) => form.setData('citizenship', v)}
                        />
                    </Field>
                    <Field
                        id="tax_residency"
                        label={t('Tax residency')}
                        hint={t(
                            'The country where you live most of the year and file taxes.',
                        )}
                        error={form.errors.tax_residency}
                    >
                        <CountrySelect
                            id="tax_residency"
                            codes={countries}
                            value={form.data.tax_residency}
                            onChange={(v) => form.setData('tax_residency', v)}
                        />
                    </Field>
                    <Field
                        id="tax_id"
                        label={t('Tax ID')}
                        hint={t(
                            'Your personal tax number in that country (e.g. RNOKPP in Ukraine, NIF in Portugal).',
                        )}
                        error={form.errors.tax_id}
                        className="sm:col-span-2"
                    >
                        <Input
                            id="tax_id"
                            className="font-mono"
                            autoComplete="off"
                            value={form.data.tax_id}
                            onChange={(e) =>
                                form.setData('tax_id', e.target.value)
                            }
                        />
                    </Field>
                    <Field
                        id="address"
                        label={t('Residential address')}
                        hint={t(
                            'Street, building, apartment, postcode, city and country.',
                        )}
                        error={form.errors.address}
                        className="sm:col-span-2"
                    >
                        <Textarea
                            id="address"
                            rows={3}
                            autoComplete="street-address"
                            value={form.data.address}
                            onChange={(e) =>
                                form.setData('address', e.target.value)
                            }
                        />
                    </Field>
                </CardContent>
            </Card>
            <StepNav back="personal" processing={form.processing} />
        </form>
    );
}

function DocumentsStep({
    steps,
    person,
    documents,
    documentTypes,
    countries,
    profile,
    requested,
}: Props) {
    const { t } = useTrans();
    const hasIdentity = profile.items.find(
        (i) => i.key === 'identity_document',
    )?.done;

    return (
        <div className="flex flex-col gap-6">
            {requested.map((r) => (
                <Alert key={r.company}>
                    <AlertDescription>
                        {t(':company asks for: :items.', {
                            company: r.company,
                            items: r.items.join(', '),
                        })}
                    </AlertDescription>
                </Alert>
            ))}
            {!hasIdentity && (
                <Alert>
                    <AlertDescription>
                        {t(
                            'Upload your passport or national ID card (the page with your photo). Add a residence permit or tax number certificate if you have one.',
                        )}
                    </AlertDescription>
                </Alert>
            )}
            <DocumentsCard
                personId={person.id}
                documents={documents}
                types={documentTypes}
                countries={countries}
                description={t(
                    'Files are encrypted. Only you, the people team and the compliance team of your companies can open them.',
                )}
            />
            <StepNav
                back="tax"
                next={steps[steps.indexOf('documents') + 1]}
                submit={false}
            />
        </div>
    );
}

function PayoutStep({ payout, payoutOptions }: Props) {
    const { t } = useTrans();
    const shown = payout.pending ?? payout.current;

    return (
        <div className="flex flex-col gap-6">
            {payout.pending && (
                <Alert>
                    <AlertDescription>
                        {t(
                            'Your payout details are waiting for approval by the people team.',
                        )}
                    </AlertDescription>
                </Alert>
            )}
            <PayoutForm
                current={shown}
                options={payoutOptions}
                onSaved={() => go('review')}
                submitLabel={t('Send for approval')}
            />
            <StepNav
                back="documents"
                next="review"
                submit={false}
                nextLabel={t('Skip')}
            />
        </div>
    );
}

function ReviewStep({ profile, steps }: Props) {
    const { t } = useTrans();
    const complete = useForm({});
    const firstMissing = profile.items.find((i) => !i.done);

    return (
        <div className="flex flex-col gap-6">
            <Card>
                <CardHeader>
                    <CardTitle>
                        {profile.complete ? t('All set') : t('Almost there')}
                    </CardTitle>
                    <CardDescription>
                        {profile.complete
                            ? t(
                                  'Thank you. The people team will check your documents.',
                              )
                            : t(
                                  'Some details are still missing. You can finish now and add them later.',
                              )}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <ProfileProgress profile={profile} />
                </CardContent>
            </Card>
            <div className="flex flex-wrap items-center justify-between gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    onClick={() => go(steps[steps.indexOf('review') - 1])}
                >
                    <ArrowLeft />
                    {t('Back')}
                </Button>
                <div className="flex flex-wrap gap-2">
                    {firstMissing && (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => go(firstMissing.step as Step)}
                        >
                            {t('Fill in what is missing')}
                        </Button>
                    )}
                    <Button
                        type="button"
                        disabled={complete.processing}
                        onClick={() =>
                            complete.post(portalRoutes.profile.complete.url())
                        }
                    >
                        {complete.processing && <Spinner />}
                        <Check />
                        {t('Finish')}
                    </Button>
                </div>
            </div>
        </div>
    );
}

ProfileWizard.layout = {
    breadcrumbs: [
        { title: 'My portal', href: portal() },
        { title: 'My profile', href: portalRoutes.profile() },
    ],
};
