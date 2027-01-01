import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Switch } from '@/components/ui/switch';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import moduleRoutes from '@/routes/modules';

type ModuleRow = {
    key: string;
    name: string;
    description: string;
    /** What stops while it is off, beyond its screens; may be empty. */
    stops: string;
    on: boolean;
    needs: string[];
    /** Needed modules that are off: turned on together with it. */
    needsOff: string[];
    /** Modules that are on and can't work without it. */
    usedBy: string[];
    /** Must be finished before it can be turned off. */
    openWork: { total: number; items: { label: string; url: string }[] };
};

/** Settings → Modules: owners turn parts of the app on and off for everyone. */
export default function Modules({ list }: { list: ModuleRow[] }) {
    const { t } = useTrans();
    const [asking, setAsking] = useState<string | null>(null);
    const [saving, setSaving] = useState(false);
    // By key: the dialog follows what the server says now.
    const row = list.find((m) => m.key === asking);

    const save = (m: ModuleRow) =>
        action.put(
            moduleRoutes.update.url(m.key),
            { on: !m.on, with_needed: m.needsOff.length > 0 },
            {
                onStart: () => setSaving(true),
                onFinish: () => {
                    setSaving(false);
                    setAsking(null);
                },
            },
        );

    return (
        <>
            <Head title={t('Modules')} />
            <div className="flex max-w-4xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Modules')}
                    description={t(
                        'Turn off the parts you don’t use. Turning a module off hides it for everyone. Nothing is deleted.',
                    )}
                />
                <Card>
                    <CardContent className="divide-y py-0">
                        {list.map((m) => (
                            <div
                                key={m.key}
                                className="flex items-start justify-between gap-6 py-4"
                            >
                                <div className="min-w-0 space-y-1">
                                    <h2
                                        id={`module-${m.key}`}
                                        className="text-sm font-medium"
                                    >
                                        {m.name}
                                    </h2>
                                    <p
                                        id={`module-${m.key}-about`}
                                        className="text-sm text-muted-foreground"
                                    >
                                        {m.description}
                                    </p>
                                    {m.needs.length > 0 && (
                                        <p className="text-xs text-muted-foreground">
                                            {t('Needs: :modules', {
                                                modules: m.needs.join(', '),
                                            })}
                                        </p>
                                    )}
                                </div>
                                <Switch
                                    checked={m.on}
                                    disabled={saving}
                                    aria-labelledby={`module-${m.key}`}
                                    aria-describedby={`module-${m.key}-about`}
                                    onCheckedChange={(on) =>
                                        on && m.needsOff.length === 0
                                            ? save(m)
                                            : setAsking(m.key)
                                    }
                                />
                            </div>
                        ))}
                    </CardContent>
                </Card>
            </div>
            <Dialog
                open={row !== undefined}
                onOpenChange={(open) => !open && setAsking(null)}
            >
                {row && (
                    <Question
                        row={row}
                        saving={saving}
                        onConfirm={() => save(row)}
                    />
                )}
            </Dialog>
        </>
    );
}

function Question({
    row,
    saving,
    onConfirm,
}: {
    row: ModuleRow;
    saving: boolean;
    onConfirm: () => void;
}) {
    const { t } = useTrans();
    const more = row.openWork.total - row.openWork.items.length;
    const blocked = row.on && (row.usedBy.length > 0 || row.openWork.total > 0);

    return (
        <DialogContent>
            <DialogHeader>
                <DialogTitle>
                    {blocked
                        ? t(':module can’t be turned off yet', {
                              module: row.name,
                          })
                        : row.on
                          ? t('Turn off :module?', { module: row.name })
                          : t('Turn on :module?', { module: row.name })}
                </DialogTitle>
                <DialogDescription>
                    {blocked
                        ? row.usedBy.length > 0
                            ? t('Turn these off first: :modules.', {
                                  modules: row.usedBy.join(', '),
                              })
                            : t('Finish this first:')
                        : row.on
                          ? t(
                                'It disappears for everyone, and its background work stops. Nothing is deleted: turn it on again and everything is back, role permissions included.',
                            )
                          : t('This is turned on with it: :modules.', {
                                modules: row.needsOff.join(', '),
                            })}
                </DialogDescription>
            </DialogHeader>
            {blocked && row.openWork.total > 0 && (
                <div className="space-y-2 text-sm">
                    {row.usedBy.length > 0 && <p>{t('Then finish this:')}</p>}
                    <ul className="list-disc space-y-1 ps-5">
                        {row.openWork.items.map((item, i) => (
                            <li key={`${item.url}-${i}`}>
                                <Link
                                    href={item.url}
                                    className="break-words underline underline-offset-2"
                                >
                                    {item.label}
                                </Link>
                            </li>
                        ))}
                        {more > 0 && (
                            <li className="text-muted-foreground">
                                {t('and :n more', { n: more })}
                            </li>
                        )}
                    </ul>
                </div>
            )}
            {row.on && !blocked && row.stops && (
                <p className="text-sm">{row.stops}</p>
            )}
            <DialogFooter>
                <DialogClose asChild>
                    <Button variant="outline">
                        {blocked ? t('Close') : t('Cancel')}
                    </Button>
                </DialogClose>
                {!blocked && (
                    <Button
                        variant={row.on ? 'destructive' : 'default'}
                        disabled={saving}
                        onClick={onConfirm}
                    >
                        {row.on ? t('Turn off') : t('Turn on')}
                    </Button>
                )}
            </DialogFooter>
        </DialogContent>
    );
}

Modules.layout = {
    breadcrumbs: [{ title: 'Modules', href: moduleRoutes.index() }],
};
