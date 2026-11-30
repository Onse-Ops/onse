import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import roles from '@/routes/admin/roles';

type RoleRow = {
    id: number;
    name: string;
    label: string;
    description: string | null;
    isSystem: boolean;
    isOwner: boolean;
    assignmentsCount: number;
    permissionsCount: number;
};

export default function RolesIndex({ roles: rows }: { roles: RoleRow[] }) {
    const { t } = useTrans();

    return (
        <>
            <Head title={t('Roles')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Roles')}
                    description={t(
                        'Bundles of permissions. Grant them to users globally or per entity.',
                    )}
                    actions={
                        <Button asChild>
                            <Link href={roles.create()}>
                                <Plus />
                                {t('Add role')}
                            </Link>
                        </Button>
                    }
                />
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Role')}</TableHead>
                                <TableHead>{t('Permissions')}</TableHead>
                                <TableHead>{t('Assigned')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((role) => (
                                <TableRow key={role.id}>
                                    <TableCell>
                                        <div className="flex items-center gap-2">
                                            <Link
                                                href={roles.edit(role.id)}
                                                className="font-medium hover:underline"
                                            >
                                                {role.label}
                                            </Link>
                                            {role.isSystem && (
                                                <Badge variant="outline">
                                                    {t('System')}
                                                </Badge>
                                            )}
                                        </div>
                                        {role.description && (
                                            <div className="text-xs text-muted-foreground">
                                                {role.description}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {role.isOwner
                                            ? t('All')
                                            : role.permissionsCount}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {role.assignmentsCount}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>
        </>
    );
}

RolesIndex.layout = {
    breadcrumbs: [{ title: 'Roles', href: roles.index() }],
};
