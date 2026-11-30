import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';

export function RoleBadge({
    role,
    entity,
    source,
}: {
    role: string;
    entity: string | null;
    source?: string;
}) {
    const { t } = useTrans();

    return (
        <Badge
            variant={source === 'sso' ? 'outline' : 'secondary'}
            title={source === 'sso' ? t('From Authentik groups') : undefined}
        >
            {role}
            <span className="text-muted-foreground">
                {entity ?? t('All entities')}
            </span>
            {source === 'sso' && (
                <span className="text-muted-foreground">· SSO</span>
            )}
        </Badge>
    );
}
