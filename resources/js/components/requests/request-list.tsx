import { Link } from '@inertiajs/react';
import { RequestStatusBadge } from '@/components/requests/status-badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatTimestampDate } from '@/lib/datetime';
import { cn } from '@/lib/utils';
import type { RequestSummary, RequestTab } from '@/types/requests';

/**
 * The list's filters, as links: each tab is a URL the server sent, so the
 * filter survives a reload and a shared link.
 */
export function RequestTabs({
    tabs,
    label = 'Filter requests',
}: {
    tabs: RequestTab[];
    label?: string;
}) {
    if (tabs.length === 0) {
        return null;
    }

    return (
        <nav
            aria-label={label}
            className="flex w-fit max-w-full flex-wrap gap-0.5 rounded-lg bg-muted p-0.5"
        >
            {tabs.map((tab) => (
                <Link
                    key={tab.key}
                    href={tab.url}
                    aria-current={tab.active ? 'page' : undefined}
                    className={cn(
                        'inline-flex min-h-8 items-center rounded-md px-3 text-sm whitespace-nowrap transition-colors pointer-coarse:min-h-11',
                        'focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                        tab.active
                            ? 'bg-background font-medium text-foreground shadow-xs'
                            : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    {tab.label} · {tab.count}
                </Link>
            ))}
        </nav>
    );
}

/** "REQ-0147 · New feature · Urgent · 3 comments" under a request's title. */
export function requestMeta(
    request: RequestSummary,
    { withPriority = false }: { withPriority?: boolean } = {},
): string {
    const parts = [request.reference, request.kind_label];

    if (withPriority && request.priority !== 'normal') {
        parts.push(request.priority_label);
    }

    if (request.comment_count > 0) {
        parts.push(
            `${request.comment_count} ${request.comment_count === 1 ? 'comment' : 'comments'}`,
        );
    }

    return parts.join(' · ');
}

/**
 * A page of requests. The title is the one column that wraps; the rest are
 * short and stay on one line.
 */
export function RequestTable({
    requests,
    showClient = false,
    showAssignee = false,
    showPriority = false,
    label = 'Requests',
}: {
    requests: RequestSummary[];
    showClient?: boolean;
    showAssignee?: boolean;
    showPriority?: boolean;
    label?: string;
}) {
    return (
        <Table scrollLabel={label}>
            <TableHeader>
                <TableRow>
                    <TableHead scope="col" className="min-w-64">
                        Request
                    </TableHead>
                    {showClient && <TableHead scope="col">Client</TableHead>}
                    <TableHead scope="col">Status</TableHead>
                    <TableHead scope="col">Waiting on</TableHead>
                    {showAssignee && (
                        <TableHead scope="col">Assignee</TableHead>
                    )}
                    <TableHead scope="col">Project</TableHead>
                    <TableHead scope="col">Updated</TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {requests.map((request) => (
                    <TableRow key={request.id}>
                        <TableCell className="max-w-0 align-top wrap-anywhere whitespace-normal">
                            <div className="grid grid-cols-1 gap-0.5">
                                <Link
                                    href={request.url}
                                    className="font-medium underline-offset-4 hover:underline"
                                >
                                    {request.title}
                                </Link>
                                <span className="text-xs text-muted-foreground">
                                    {requestMeta(request, {
                                        withPriority: showPriority,
                                    })}
                                </span>
                            </div>
                        </TableCell>
                        {showClient && (
                            <TableCell className="align-top">
                                {request.client === null ? (
                                    '—'
                                ) : (
                                    <IdentityLink
                                        name={request.client.name}
                                        url={request.client.url}
                                    />
                                )}
                            </TableCell>
                        )}
                        <TableCell className="align-top">
                            <RequestStatusBadge
                                status={request.status}
                                label={request.status_label}
                            />
                        </TableCell>
                        <TableCell
                            className={cn(
                                'align-top',
                                request.waiting_on === 'client'
                                    ? 'font-medium'
                                    : 'text-muted-foreground',
                            )}
                        >
                            {request.waiting_on_label ?? '—'}
                        </TableCell>
                        {showAssignee && (
                            <TableCell className="align-top text-muted-foreground">
                                {request.assignee_name === null ? (
                                    '—'
                                ) : (
                                    <IdentityLink
                                        name={request.assignee_name}
                                        url={null}
                                    />
                                )}
                            </TableCell>
                        )}
                        <TableCell className="align-top">
                            {request.project === null ? (
                                <span className="text-muted-foreground">—</span>
                            ) : (
                                <IdentityLink
                                    name={request.project.name}
                                    url={request.project.url}
                                />
                            )}
                        </TableCell>
                        <TableCell className="align-top text-muted-foreground tabular-nums">
                            {formatTimestampDate(request.updated_at)}
                        </TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

/** The link to the next page of a list, when there is one. */
export function NextPage({ url }: { url: string | null }) {
    if (url === null) {
        return null;
    }

    return (
        <nav aria-label="Request pages" className="flex flex-wrap gap-4">
            <Link href={url} className="text-sm underline underline-offset-4">
                More requests
            </Link>
        </nav>
    );
}

/**
 * A client, project or person named in a row: an identity string, so it is
 * cut short in the table and the full value is its title and one click away.
 */
function IdentityLink({ name, url }: { name: string; url: string | null }) {
    const className = 'block max-w-48 truncate';

    if (url === null) {
        return (
            <span className={className} title={name}>
                {name}
            </span>
        );
    }

    return (
        <Link
            href={url}
            title={name}
            className={cn(className, 'underline-offset-4 hover:underline')}
        >
            {name}
        </Link>
    );
}
