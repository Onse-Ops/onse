import { Head, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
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
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import templatesRoutes from '@/routes/people/templates';

type Template = {
    id: number;
    name: string;
    type: string;
    typeLabel: string;
    body: string;
    isActive: boolean;
};

export default function Templates({
    templates,
    types,
    fields,
}: {
    templates: Template[];
    /** `offered` false: an archived type kept only for the templates that have it. */
    types: { value: string; label: string; offered?: boolean }[];
    fields: string[];
}) {
    const { t } = useTrans();
    const [editing, setEditing] = useState<Template | null>(null);
    // A new template gets an offered type; one being edited also keeps its own.
    const offered = types.filter((ty) => ty.offered !== false);
    const form = useForm({
        name: '',
        type: offered[0]?.value ?? 'employment_contract',
        body: '',
        is_active: true,
    });

    const start = (tpl: Template | null) => {
        setEditing(tpl);
        form.setData(
            tpl
                ? {
                      name: tpl.name,
                      type: tpl.type,
                      body: tpl.body,
                      is_active: tpl.isActive,
                  }
                : {
                      name: '',
                      type: offered[0]?.value ?? 'employment_contract',
                      body: '',
                      is_active: true,
                  },
        );
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const o = { preserveScroll: true, onSuccess: () => start(null) };
        if (editing) {
            form.put(templatesRoutes.update.url(editing.id), o);
        } else {
            form.post(templatesRoutes.store.url(), o);
        }
    };

    return (
        <>
            <Head title={t('Agreement templates')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Agreement templates')}
                    description={t(
                        'HTML with merge fields like {{person.legal_name}}. Fields are filled when an agreement is drafted.',
                    )}
                />
                <div className="grid gap-6 lg:grid-cols-[16rem_1fr]">
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Templates')}</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-1">
                            <Button
                                variant="outline"
                                size="sm"
                                className="mb-2 w-full"
                                onClick={() => start(null)}
                            >
                                {t('New template')}
                            </Button>
                            {templates.map((tpl) => (
                                <button
                                    key={tpl.id}
                                    type="button"
                                    onClick={() => start(tpl)}
                                    className="block w-full rounded px-2 py-1.5 text-left text-sm hover:bg-accent"
                                >
                                    {tpl.name}
                                    {!tpl.isActive && (
                                        <Badge
                                            variant="outline"
                                            className="ml-1"
                                        >
                                            {t('Inactive')}
                                        </Badge>
                                    )}
                                    <div className="text-xs text-muted-foreground">
                                        {tpl.typeLabel}
                                    </div>
                                </button>
                            ))}
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {editing ? editing.name : t('New template')}
                            </CardTitle>
                            <CardDescription className="font-mono text-xs leading-relaxed">
                                {fields.map((f) => `{{${f}}}`).join('  ')}
                            </CardDescription>
                            <CardDescription className="text-xs">
                                {t(
                                    'Add your own blanks with {{fill.project_name}}: the agreement form asks for them.',
                                )}
                            </CardDescription>
                            <CardDescription className="text-xs">
                                {t(
                                    'Text for some cases only: {{#if engagement.title = "CTO", "QA"}} … {{#elseif engagement.title = "HR"}} … {{#else}} … {{/if}}. The first match is kept.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={submit} className="grid gap-4">
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="tpl-name">
                                            {t('Name')}
                                        </Label>
                                        <Input
                                            id="tpl-name"
                                            value={form.data.name}
                                            onChange={(e) =>
                                                form.setData(
                                                    'name',
                                                    e.target.value,
                                                )
                                            }
                                            required
                                        />
                                        <InputError
                                            message={form.errors.name}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="tpl-type">
                                            {t('Type')}
                                        </Label>
                                        <NativeSelect
                                            id="tpl-type"
                                            value={form.data.type}
                                            onChange={(e) =>
                                                form.setData(
                                                    'type',
                                                    e.target.value,
                                                )
                                            }
                                        >
                                            {types
                                                .filter(
                                                    (ty) =>
                                                        ty.offered !== false ||
                                                        ty.value ===
                                                            editing?.type,
                                                )
                                                .map((ty) => (
                                                    <option
                                                        key={ty.value}
                                                        value={ty.value}
                                                    >
                                                        {ty.label}
                                                    </option>
                                                ))}
                                        </NativeSelect>
                                    </div>
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="tpl-body">
                                        {t('Text (HTML)')}
                                    </Label>
                                    <Textarea
                                        id="tpl-body"
                                        rows={18}
                                        className="font-mono text-xs"
                                        value={form.data.body}
                                        onChange={(e) =>
                                            form.setData('body', e.target.value)
                                        }
                                        required
                                    />
                                    <InputError message={form.errors.body} />
                                </div>
                                <label className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        checked={form.data.is_active}
                                        onCheckedChange={(v) =>
                                            form.setData(
                                                'is_active',
                                                v === true,
                                            )
                                        }
                                    />
                                    {t('Active')}
                                </label>
                                <div>
                                    <Button
                                        type="submit"
                                        disabled={form.processing}
                                    >
                                        {t('Save')}
                                    </Button>
                                </div>
                            </form>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}

Templates.layout = {
    breadcrumbs: [
        { title: 'Agreement templates', href: templatesRoutes.index() },
    ],
};
