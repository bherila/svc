import { Link } from '@inertiajs/react';
import { RequestStatusBadge } from '@/components/requests/status-badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDay } from '@/lib/datetime';
import type { SharedRequestSummary } from '@/types/shared-projects';

/** The client requests the host opened to this workspace, newest first. */
export function SharedRequestList({
    requests,
    hasMore,
}: {
    requests: SharedRequestSummary[];
    hasMore: boolean;
}) {
    return (
        <Card data-test="shared-requests">
            <CardHeader>
                <CardTitle>Client requests</CardTitle>
            </CardHeader>
            <CardContent className="grid grid-cols-1 gap-3">
                <ul className="grid grid-cols-1 divide-y divide-border">
                    {requests.map((request) => (
                        <li
                            key={request.id}
                            className="grid min-w-0 grid-cols-1 gap-1 py-3 first:pt-0 last:pb-0"
                        >
                            <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1">
                                <Link
                                    href={request.web_url}
                                    className="min-w-0 text-sm font-medium wrap-anywhere underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                                >
                                    {request.title}
                                </Link>
                                <RequestStatusBadge
                                    status={request.status}
                                    label={request.status_label}
                                />
                            </div>
                            <p className="text-xs wrap-anywhere text-muted-foreground">
                                {request.reference} · {request.kind_label}
                                {request.needed_by !== null &&
                                    ` · needed by ${formatDay(request.needed_by)}`}
                                {request.comment_count > 0 &&
                                    ` · ${request.comment_count} ${request.comment_count === 1 ? 'comment' : 'comments'}`}
                            </p>
                        </li>
                    ))}
                </ul>
                {hasMore && (
                    <p className="text-xs text-muted-foreground">
                        Only the newest {requests.length} are listed here.
                    </p>
                )}
            </CardContent>
        </Card>
    );
}
