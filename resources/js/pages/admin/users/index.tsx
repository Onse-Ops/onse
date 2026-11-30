import { Head, Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { RoleBadge } from '@/components/admin/role-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatDateTime } from '@/lib/format';
import users from '@/routes/admin/users';
import type { Paginated } from '@/types';

type UserRow = {
    id: number;
    name: string;
    email: string;
    isActive: boolean;
    ssoLinked: boolean;
    lastLoginAt: string | null;
    roles: { role: string; entity: string | null; source: string }[];
};

type Props = {
    users: Paginated<UserRow>;
    filters: { search: string; status: string | null };
};

export default function UsersIndex({ users: page, filters }: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search);

    const applyFilters = (next: Partial<Props['filters']>) => {
        router.get(
            users.index().url,
            { ...filters, search, ...next },
            { preserveState: true, replace: true },
        );
    };

    return (
        <>
            <Head title={t('Users')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Users')}
                    description={t(
                        'People who can sign in, and what they can access.',
                    )}
                    actions={
                        <Button asChild>
                            <Link href={users.create()}>
                                <Plus />
                                {t('Add user')}
                            </Link>
                        </Button>
                    }
                />

                <form
                    className="flex flex-wrap gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        applyFilters({});
                    }}
                >
                    <Input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Search name or email')}
                        aria-label={t('Search name or email')}
                        className="max-w-xs"
                    />
                    <NativeSelect
                        value={filters.status ?? ''}
                        onChange={(e) =>
                            applyFilters({ status: e.target.value || null })
                        }
                        aria-label={t('Status')}
                        className="w-40"
                    >
                        <option value="">{t('All statuses')}</option>
                        <option value="active">{t('Active')}</option>
                        <option value="inactive">{t('Deactivated')}</option>
                    </NativeSelect>
                </form>

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Name')}</TableHead>
                                <TableHead>{t('Roles')}</TableHead>
                                <TableHead>{t('Sign-in')}</TableHead>
                                <TableHead>{t('Last login')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {page.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No users match these filters.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {page.data.map((user) => (
                                <TableRow key={user.id}>
                                    <TableCell>
                                        <Link
                                            href={users.edit(user.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {user.name}
                                        </Link>
                                        <div className="text-xs text-muted-foreground">
                                            {user.email}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap gap-1">
                                            {user.roles.map((r, i) => (
                                                <RoleBadge key={i} {...r} />
                                            ))}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap gap-1">
                                            {!user.isActive && (
                                                <Badge variant="destructive">
                                                    {t('Deactivated')}
                                                </Badge>
                                            )}
                                            {user.ssoLinked && (
                                                <Badge variant="outline">
                                                    SSO
                                                </Badge>
                                            )}
                                        </div>
                                    </TableCell>
                                    <TableCell className="text-muted-foreground tabular-nums">
                                        {formatDateTime(
                                            user.lastLoginAt,
                                            locale,
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>

                <Pagination page={page} />
            </div>
        </>
    );
}

UsersIndex.layout = {
    breadcrumbs: [{ title: 'Users', href: users.index() }],
};
