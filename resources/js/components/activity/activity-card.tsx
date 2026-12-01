import { Link } from '@inertiajs/react';
import { History } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTrans } from '@/hooks/use-trans';
import activity from '@/routes/activity';
import { ActivityList, type ActivityRow } from './activity-list';

/** The latest activity lines with a link to the full, filtered log. */
export function ActivityCard({
    rows,
    title,
    description,
    query,
}: {
    rows: ActivityRow[];
    title?: string;
    description?: string;
    query?: Record<string, string | number>;
}) {
    const { t } = useTrans();

    return (
        <Card>
            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-2">
                <div className="space-y-1.5">
                    <CardTitle>{title ?? t('Activity')}</CardTitle>
                    {description && (
                        <CardDescription>{description}</CardDescription>
                    )}
                </div>
                <Button variant="ghost" size="sm" asChild>
                    <Link href={activity.index.url({ query })}>
                        <History />
                        {t('All activity')}
                    </Link>
                </Button>
            </CardHeader>
            <CardContent className="pt-0">
                <ActivityList rows={rows} compact />
            </CardContent>
        </Card>
    );
}

/** "History" button for an object's page. */
export function HistoryButton({ subject }: { subject: string }) {
    const { t } = useTrans();

    return (
        <Button variant="outline" asChild>
            <Link href={activity.index.url({ query: { subject } })}>
                <History />
                {t('History')}
            </Link>
        </Button>
    );
}
