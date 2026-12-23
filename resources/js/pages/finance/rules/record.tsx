import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { EntryPreview } from '@/components/finance/entry-preview';
import { RuleFields } from '@/components/finance/rule-fields';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { isFilledIn, type RuleField } from '@/lib/posting-rules';
import { portal } from '@/routes';
import drafts from '@/routes/finance/drafts';
import rules from '@/routes/finance/rules';
import transactions from '@/routes/finance/transactions';

type Props = {
    rule: {
        id: number;
        name: string;
        description: string | null;
        versionId: number;
        fields: RuleField[];
        entity: { id: number; name: string; currency: string };
    };
    entry: {
        id: number;
        date: string;
        description: string;
        values: Record<string, string>;
        ruleChanged: boolean;
    } | null;
    back: 'drafts' | null;
    today: string;
    mayPost: boolean;
    mayPreview: boolean;
    mayAttach: boolean;
    moneyAccounts: { id: number; name: string; currency: string }[];
    counterparties: { id: number; name: string }[];
    currencies: string[];
};

/** Recording an operation by a posting rule: plain fields, the entry beside. */
export default function RecordByRule(props: Props) {
    const { rule, entry, mayPost } = props;
    const { t } = useTrans();
    const form = useForm<{
        date: string;
        description: string;
        values: Record<string, string>;
        files: File[];
    }>({
        date: entry?.date ?? props.today,
        description: entry?.description ?? '',
        values: Object.fromEntries(
            rule.fields.map((f) => [f.key, entry?.values[f.key] ?? '']),
        ),
        files: [],
    });
    const errors = form.errors as Record<string, string | undefined>;
    // Anything the form has no field for (a line, the rule itself, a closed month).
    const other = Object.entries(errors).find(
        ([k]) =>
            k !== 'date' &&
            k !== 'description' &&
            k !== 'missing_rate' &&
            !k.startsWith('values.') &&
            !k.startsWith('files'),
    )?.[1];

    const submit = (post: boolean) => (e?: FormEvent) => {
        e?.preventDefault();
        form.transform(({ files, ...d }) => ({
            ...d,
            version_id: rule.versionId,
            post,
            ...(entry || files.length === 0 ? {} : { files }),
        }));
        if (entry) {
            form.put(
                rules.entries.update.url(
                    entry.id,
                    props.back ? { query: { back: props.back } } : undefined,
                ),
                { preserveScroll: true },
            );
        } else {
            form.post(rules.entries.store.url(rule.id), {
                preserveScroll: true,
            });
        }
    };

    const cancel = !mayPost
        ? portal()
        : props.back === 'drafts'
          ? drafts.index()
          : entry
            ? transactions.show(entry.id)
            : transactions.index();

    return (
        <>
            <Head title={rule.name} />
            <form
                onSubmit={submit(false)}
                className="flex max-w-4xl flex-col gap-6 p-4"
            >
                <PageHeader
                    title={rule.name}
                    description={[
                        rule.entity.name,
                        rule.description,
                        entry ? t('Editing a draft') : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                />
                {entry?.ruleChanged && (
                    <Alert>
                        <AlertDescription>
                            {t(
                                'The rule was changed after this draft was made. Saving books it by the current rule.',
                            )}
                        </AlertDescription>
                    </Alert>
                )}
                <Card>
                    <CardContent className="grid gap-4">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="date">{t('Date')}</Label>
                                <Input
                                    id="date"
                                    type="date"
                                    required
                                    value={form.data.date}
                                    onChange={(e) =>
                                        form.setData('date', e.target.value)
                                    }
                                />
                                <InputError message={errors.date} />
                            </div>
                        </div>
                        <RuleFields
                            fields={rule.fields}
                            values={form.data.values}
                            onChange={(key, value) =>
                                form.setData((d) => ({
                                    ...d,
                                    values: { ...d.values, [key]: value },
                                }))
                            }
                            errors={errors}
                            moneyAccounts={props.moneyAccounts}
                            counterparties={props.counterparties}
                            currencies={props.currencies}
                            books={rule.entity.currency}
                            canAddCounterparty={mayPost}
                        />
                        <div className="grid gap-2">
                            <Label htmlFor="description">
                                {t('Description (optional)')}
                            </Label>
                            <Textarea
                                id="description"
                                rows={2}
                                maxLength={500}
                                value={form.data.description}
                                placeholder={t(
                                    'Left empty, the rule describes it.',
                                )}
                                onChange={(e) =>
                                    form.setData('description', e.target.value)
                                }
                            />
                            <InputError message={errors.description} />
                        </div>
                        {props.mayAttach && (
                            <div className="grid gap-2">
                                <Label htmlFor="files">
                                    {t('Files (optional)')}
                                </Label>
                                <Input
                                    id="files"
                                    type="file"
                                    multiple
                                    accept=".pdf,.jpg,.jpeg,.png,.webp,.heic,.xlsx,.xls,.csv,.docx,.doc,.txt"
                                    onChange={(e) =>
                                        form.setData(
                                            'files',
                                            Array.from(e.target.files ?? []),
                                        )
                                    }
                                />
                                <InputError
                                    message={
                                        Object.entries(errors).find(([k]) =>
                                            k.startsWith('files'),
                                        )?.[1]
                                    }
                                />
                            </div>
                        )}
                    </CardContent>
                </Card>

                {props.mayPreview && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('The entry')}</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <EntryPreview
                                url={rules.entries.preview.url(rule.id)}
                                payload={{
                                    version_id: rule.versionId,
                                    date: form.data.date,
                                    description: form.data.description,
                                    values: form.data.values,
                                }}
                                ready={
                                    !!form.data.date &&
                                    isFilledIn(rule.fields, form.data.values)
                                }
                                waiting={t(
                                    'Fill in the form to see the entry before you save it.',
                                )}
                            />
                        </CardContent>
                    </Card>
                )}

                <InputError message={other} />
                <div className="flex flex-wrap gap-2">
                    {mayPost ? (
                        <>
                            <Button
                                type="button"
                                onClick={submit(true)}
                                disabled={form.processing}
                            >
                                {form.processing && <Spinner />}
                                {t('Post')}
                            </Button>
                            <Button
                                type="submit"
                                variant="outline"
                                disabled={form.processing}
                            >
                                {t('Save as draft')}
                            </Button>
                        </>
                    ) : (
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && <Spinner />}
                            {t('Send to finance')}
                        </Button>
                    )}
                    <Button variant="ghost" asChild>
                        <Link href={cancel}>{t('Cancel')}</Link>
                    </Button>
                </div>
                <p className="text-xs text-muted-foreground">
                    {mayPost
                        ? t(
                              'Posted entries are final: to correct one, reverse it and record it again.',
                          )
                        : t('Finance checks it before it goes into the books.')}
                </p>
            </form>
        </>
    );
}
