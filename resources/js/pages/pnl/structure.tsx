import { Head, router, useForm } from '@inertiajs/react';
import { action } from '@/lib/action';
import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import type { FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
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
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import pnl from '@/routes/pnl';
import { Combobox } from '@/components/ui/combobox';

type Line = {
    id: number;
    code: string;
    name: string;
    label: string;
    kind: 'line' | 'subtotal';
    type: 'revenue' | 'expense';
    accounts: number;
};
type Account = {
    id: number;
    code: string;
    name: string;
    type: string;
    lineId: number | null;
    inheritedLineId: number | null;
    intercompany: boolean;
};

type Props = {
    lines: Line[];
    entities: { id: number; code: string; name: string }[];
    entityId: number | null;
    accounts: Account[];
    canEditStructure: boolean;
    canMap: boolean;
};

export default function PnlStructure({
    lines,
    entities,
    entityId,
    accounts,
    canEditStructure,
    canMap,
}: Props) {
    const { t } = useTrans();
    const form = useForm({ name: '', kind: 'line', type: 'expense' });
    const postable = lines.filter((l) => l.kind === 'line');

    const add = (e: FormEvent) => {
        e.preventDefault();
        form.post(pnl.structure.store.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <>
            <Head title={t('P&L structure')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('P&L structure')}
                    description={t(
                        'The lines of the profit and loss statement, and which accounts feed each line.',
                    )}
                />
                <div className="grid gap-6 lg:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Lines')}</CardTitle>
                            <CardDescription>
                                {t(
                                    'A subtotal is the result of every line above it.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-1">
                            {lines.map((l, i) => (
                                <div
                                    key={l.id}
                                    className={`flex items-center gap-2 rounded px-2 py-1 ${l.kind === 'subtotal' ? 'bg-muted font-semibold' : ''}`}
                                >
                                    {canEditStructure ? (
                                        <Input
                                            aria-label={t('Name')}
                                            defaultValue={l.name}
                                            className="h-8"
                                            onBlur={(e) =>
                                                e.target.value !== l.name &&
                                                action.put(
                                                    pnl.structure.update.url(
                                                        l.id,
                                                    ),
                                                    {
                                                        name: e.target.value,
                                                        kind: l.kind,
                                                        type: l.type,
                                                    },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        />
                                    ) : (
                                        <span className="flex-1">
                                            {l.label}
                                        </span>
                                    )}
                                    {l.kind === 'line' && (
                                        <Badge variant="outline">
                                            {l.type === 'revenue'
                                                ? t('Income')
                                                : t('Cost')}
                                        </Badge>
                                    )}
                                    <span className="w-8 text-right text-xs text-muted-foreground tabular-nums">
                                        {l.kind === 'line' ? l.accounts : ''}
                                    </span>
                                    {canEditStructure && (
                                        <>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                disabled={i === 0}
                                                aria-label={t('Move up')}
                                                onClick={() =>
                                                    action.post(
                                                        pnl.structure.move.url(
                                                            l.id,
                                                        ),
                                                        { direction: 'up' },
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                <ArrowUp />
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                disabled={
                                                    i === lines.length - 1
                                                }
                                                aria-label={t('Move down')}
                                                onClick={() =>
                                                    action.post(
                                                        pnl.structure.move.url(
                                                            l.id,
                                                        ),
                                                        { direction: 'down' },
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                <ArrowDown />
                                            </Button>
                                            <ConfirmButton
                                                variant="ghost"
                                                size="icon"
                                                aria-label={t('Delete')}
                                                title={t('Delete :name?', {
                                                    name: l.label,
                                                })}
                                                confirmLabel={t('Delete')}
                                                onConfirm={() =>
                                                    action.delete(
                                                        pnl.structure.destroy.url(
                                                            l.id,
                                                        ),
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                            >
                                                <Trash2 />
                                            </ConfirmButton>
                                        </>
                                    )}
                                </div>
                            ))}
                            {canEditStructure && (
                                <form
                                    onSubmit={add}
                                    className="flex flex-wrap items-center gap-2 pt-3"
                                >
                                    <Input
                                        aria-label={t('Name')}
                                        placeholder={t('New line')}
                                        className="w-52"
                                        value={form.data.name}
                                        onChange={(e) =>
                                            form.setData('name', e.target.value)
                                        }
                                        required
                                    />
                                    <NativeSelect
                                        aria-label={t('Kind')}
                                        value={form.data.kind}
                                        onChange={(e) =>
                                            form.setData('kind', e.target.value)
                                        }
                                    >
                                        <option value="line">
                                            {t('Line')}
                                        </option>
                                        <option value="subtotal">
                                            {t('Subtotal')}
                                        </option>
                                    </NativeSelect>
                                    <NativeSelect
                                        aria-label={t('Type')}
                                        value={form.data.type}
                                        onChange={(e) =>
                                            form.setData('type', e.target.value)
                                        }
                                    >
                                        <option value="expense">
                                            {t('Cost')}
                                        </option>
                                        <option value="revenue">
                                            {t('Income')}
                                        </option>
                                    </NativeSelect>
                                    <Button
                                        type="submit"
                                        size="sm"
                                        disabled={form.processing}
                                    >
                                        <Plus />
                                        {t('Add')}
                                    </Button>
                                    <InputError message={form.errors.name} />
                                </form>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle>{t('Account mapping')}</CardTitle>
                            <CardDescription>
                                {t(
                                    'Every income and cost account belongs to one line. Sub-accounts follow their parent unless set.',
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <Combobox
                                aria-label={t('Entity')}
                                value={String(entityId ?? '')}
                                onChange={(v) =>
                                    router.get(
                                        pnl.structure().url,
                                        { entity: v },
                                        { preserveState: true, replace: true },
                                    )
                                }
                                options={entities.map((e) => ({
                                    value: String(e.id),
                                    label: e.name,
                                    hint: e.code,
                                }))}
                            />
                            <div className="divide-y text-sm">
                                {accounts.map((a) => {
                                    const unmapped =
                                        a.lineId === null &&
                                        a.inheritedLineId === null;

                                    return (
                                        <div
                                            key={a.id}
                                            className="flex items-center justify-between gap-2 py-1.5"
                                        >
                                            <span
                                                className={
                                                    unmapped
                                                        ? 'text-warning'
                                                        : ''
                                                }
                                            >
                                                <span className="font-mono text-xs">
                                                    {a.code}
                                                </span>{' '}
                                                {a.name}
                                                {a.intercompany && (
                                                    <Badge
                                                        variant="outline"
                                                        className="ml-1"
                                                    >
                                                        {t('Intercompany')}
                                                    </Badge>
                                                )}
                                            </span>
                                            <Combobox
                                                aria-label={t(
                                                    'P&L line for :account',
                                                    { account: a.code },
                                                )}
                                                className="w-56"
                                                disabled={!canMap}
                                                value={
                                                    a.lineId == null
                                                        ? ''
                                                        : String(a.lineId)
                                                }
                                                onChange={(v) =>
                                                    action.put(
                                                        pnl.accounts.map.url(
                                                            a.id,
                                                        ),
                                                        {
                                                            pnl_line_id: v
                                                                ? Number(v)
                                                                : null,
                                                        },
                                                        {
                                                            preserveScroll: true,
                                                        },
                                                    )
                                                }
                                                clearable
                                                clearLabel={
                                                    a.inheritedLineId
                                                        ? t(
                                                              'As parent: :line',
                                                              {
                                                                  line:
                                                                      postable.find(
                                                                          (l) =>
                                                                              l.id ===
                                                                              a.inheritedLineId,
                                                                      )
                                                                          ?.label ??
                                                                      '',
                                                              },
                                                          )
                                                        : t('Not mapped')
                                                }
                                                placeholder={
                                                    a.inheritedLineId
                                                        ? t(
                                                              'As parent: :line',
                                                              {
                                                                  line:
                                                                      postable.find(
                                                                          (l) =>
                                                                              l.id ===
                                                                              a.inheritedLineId,
                                                                      )
                                                                          ?.label ??
                                                                      '',
                                                              },
                                                          )
                                                        : t('Not mapped')
                                                }
                                                options={postable.map((l) => ({
                                                    value: String(l.id),
                                                    label: l.label,
                                                }))}
                                            />
                                        </div>
                                    );
                                })}
                            </div>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </>
    );
}

PnlStructure.layout = {
    breadcrumbs: [{ title: 'P&L structure', href: pnl.structure() }],
};
