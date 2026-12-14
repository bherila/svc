import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { RequestSteps } from '@/components/requests/request-steps';
import { RequestStatusBadge } from '@/components/requests/status-badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { formatDay, formatTimestampDate } from '@/lib/datetime';
import type { RequestDetail } from '@/types/requests';

/** Reference, kind and requester; the title and its status; the steps. */
export function RequestHeading({ request }: { request: RequestDetail }) {
    return (
        <div className="grid min-w-0 grid-cols-1 gap-2.5">
            <p className="text-sm wrap-anywhere text-muted-foreground">
                {request.reference} · {request.kind_label} · requested by{' '}
                {request.requested_by_name} on{' '}
                {formatTimestampDate(request.submitted_at)}
            </p>
            <div className="flex min-w-0 flex-wrap items-center gap-x-3.5 gap-y-2">
                <h1 className="min-w-0 text-2xl font-semibold tracking-tight wrap-anywhere">
                    {request.title}
                </h1>
                <RequestStatusBadge
                    status={request.status}
                    label={request.status_label}
                />
                {request.waiting_on_label !== null && (
                    <span className="text-sm wrap-anywhere text-muted-foreground">
                        Waiting on {request.waiting_on_label}
                    </span>
                )}
            </div>
            <RequestSteps steps={request.steps} />
            {request.decline_reason !== null && (
                <div
                    role="note"
                    aria-label="Reason for declining"
                    className="grid grid-cols-1 gap-1 border-l-2 border-destructive ps-3 text-sm"
                >
                    <span className="font-medium">Reason for declining</span>
                    <p className="wrap-anywhere whitespace-pre-wrap">
                        {request.decline_reason}
                    </p>
                </div>
            )}
        </div>
    );
}

function Fact({ term, children }: { term: string; children: ReactNode }) {
    return (
        <>
            <dt className="text-muted-foreground">{term}</dt>
            <dd className="min-w-0 wrap-anywhere">{children}</dd>
        </>
    );
}

/** The request's details, beside its conversation. */
export function RequestFacts({
    request,
    showAssignee,
    action,
}: {
    request: RequestDetail;
    showAssignee: boolean;
    /** A control in the card's header, such as "Edit details". */
    action?: ReactNode;
}) {
    return (
        <Card>
            <CardHeader>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <CardTitle>Details</CardTitle>
                    {action}
                </div>
            </CardHeader>
            <CardContent>
                <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm">
                    <Fact term="Type">{request.kind_label}</Fact>
                    <Fact term="Project">
                        {request.project === null ? (
                            '—'
                        ) : request.project.url === null ? (
                            request.project.name
                        ) : (
                            <Link
                                href={request.project.url}
                                className="underline underline-offset-4"
                            >
                                {request.project.name}
                            </Link>
                        )}
                    </Fact>
                    <Fact term="Priority">{request.priority_label}</Fact>
                    <Fact term="Needed by">{formatDay(request.needed_by)}</Fact>
                    <Fact term="Budget">
                        {request.budget_band_label ?? '—'}
                    </Fact>
                    {showAssignee && (
                        <Fact term="Assigned">
                            {request.assignee_name ?? 'Nobody yet'}
                        </Fact>
                    )}
                    <Fact term="Requested by">{request.requested_by_name}</Fact>
                    <Fact term="Updated">
                        {formatTimestampDate(request.updated_at)}
                    </Fact>
                </dl>
            </CardContent>
        </Card>
    );
}
