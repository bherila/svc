import { Head, Link } from '@inertiajs/react';
import { PlusIcon } from 'lucide-react';
import {
    NextPage,
    RequestTable,
    RequestTabs,
} from '@/components/requests/request-list';
import { RequestStatusBadge } from '@/components/requests/status-badge';
import { buttonVariants } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import WorkspaceShell from '@/layouts/workspace-shell';
import { SHELL_CONTAINER } from '@/lib/layout';
import { cn } from '@/lib/utils';
import type {
    PortalRequestsIndexProps,
    RequestSummary,
} from '@/types/requests';

/** What the client is being asked to do on a request waiting on them. */
function nextStepLabel(request: RequestSummary): string {
    switch (request.status) {
        case 'needs_info':
            return 'Answer';
        case 'proposal_sent':
            return 'Review the proposal';
        default:
            return 'Open';
    }
}

function WaitingOnYou({ requests }: { requests: RequestSummary[] }) {
    if (requests.length === 0) {
        return null;
    }

    return (
        <section
            aria-labelledby="waiting-on-you"
            className="grid grid-cols-1 gap-3"
        >
            <h2 id="waiting-on-you" className="text-base font-semibold">
                Waiting on you{' '}
                <span className="font-normal text-muted-foreground">
                    · {requests.length}
                </span>
            </h2>
            <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,20rem),1fr))] gap-3">
                {requests.map((request) => (
                    <Card key={request.id}>
                        <CardContent className="flex flex-wrap items-center justify-between gap-4">
                            <div className="grid min-w-0 flex-1 basis-56 grid-cols-1 gap-1">
                                <RequestStatusBadge
                                    status={request.status}
                                    label={request.status_label}
                                />
                                <Link
                                    href={request.url}
                                    className="font-medium wrap-anywhere underline-offset-4 hover:underline"
                                >
                                    {request.title}
                                </Link>
                                <span className="text-xs wrap-anywhere text-muted-foreground">
                                    {request.reference} · {request.kind_label}
                                </span>
                            </div>
                            <Link
                                href={request.url}
                                aria-label={`${nextStepLabel(request)}: ${request.title}`}
                                className="text-sm font-medium underline underline-offset-4"
                            >
                                {nextStepLabel(request)}
                            </Link>
                        </CardContent>
                    </Card>
                ))}
            </div>
        </section>
    );
}

/**
 * Portal › Requests: what the client has asked their provider for.
 *
 * What is waiting on the client comes first, because that is the one thing on
 * the page they can move; then every request, filtered by the tabs the server
 * sends. An empty list says which kind of empty it is: nothing asked yet is an
 * invitation, nothing in this tab is not.
 */
export default function PortalRequestsIndex({
    requests,
    next_url: nextUrl,
    waiting_on_you: waitingOnYou,
    tabs,
    empty,
    create_url: createUrl,
    workspace_name: workspaceName,
}: PortalRequestsIndexProps) {
    return (
        <WorkspaceShell activeModule="requests">
            <Head title="Requests" />

            <main
                className={cn(SHELL_CONTAINER, 'grid grid-cols-1 gap-7 py-8')}
            >
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div className="grid min-w-0 flex-1 basis-80 grid-cols-1 gap-1.5">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Requests
                        </h1>
                        <p className="max-w-prose wrap-anywhere text-muted-foreground">
                            Ask {workspaceName} for a proposal, a new feature, a
                            change or help. Every question and answer stays with
                            the request.
                        </p>
                    </div>
                    {createUrl !== null && (
                        <Link href={createUrl} className={buttonVariants()}>
                            <PlusIcon aria-hidden="true" />
                            New request
                        </Link>
                    )}
                </div>

                <WaitingOnYou requests={waitingOnYou} />

                <section
                    aria-label="All requests"
                    className="grid grid-cols-1 gap-3.5"
                >
                    <RequestTabs tabs={tabs} />

                    {empty === 'none_yet' ? (
                        <p className="text-sm wrap-anywhere text-muted-foreground">
                            You have not asked {workspaceName} for anything yet.
                            {createUrl !== null && (
                                <>
                                    {' '}
                                    <Link
                                        href={createUrl}
                                        className="font-medium text-foreground underline underline-offset-4"
                                    >
                                        Start your first request
                                    </Link>
                                    .
                                </>
                            )}
                        </p>
                    ) : empty === 'none_in_tab' ? (
                        <p className="text-sm text-muted-foreground">
                            No requests in this tab. The other tabs have the
                            rest.
                        </p>
                    ) : (
                        <RequestTable requests={requests} />
                    )}

                    <NextPage url={nextUrl} />
                </section>
            </main>
        </WorkspaceShell>
    );
}
