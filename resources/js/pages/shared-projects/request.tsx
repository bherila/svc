import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { CommentAttachments } from '@/components/requests/files/comment-attachments';
import { RequestFilesPanel } from '@/components/requests/files/request-files-panel';
import { UploadTray } from '@/components/requests/files/upload-tray';
import { useUploadTargetOf } from '@/components/requests/files/use-uploads';
import { RequestComposer } from '@/components/requests/request-composer';
import { RequestTimeline } from '@/components/requests/request-timeline';
import { RequestStatusBadge } from '@/components/requests/status-badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import WorkspaceShell from '@/layouts/workspace-shell';
import { formatDay, formatTimestampDate } from '@/lib/datetime';
import { SHELL_CONTAINER } from '@/lib/layout';
import { cn } from '@/lib/utils';
import type { SharedRequestShowProps } from '@/types/shared-projects';

function Fact({ term, children }: { term: string; children: ReactNode }) {
    return (
        <>
            <dt className="text-muted-foreground">{term}</dt>
            <dd className="min-w-0 wrap-anywhere">{children}</dd>
        </>
    );
}

/**
 * A client request opened to this workspace by the business it works for: what
 * was asked, the conversation with the client, and the files. What the host
 * keeps to itself - the budget, the proposal, its internal notes - is not on
 * this page and is not sent to it.
 */
export default function SharedRequestShow({
    request,
    timeline,
    comment_url: commentUrl,
    body_max: bodyMax,
    files,
    interrupted_uploads: interruptedUploads,
    project_url: projectUrl,
}: SharedRequestShowProps) {
    const uploadTarget = useUploadTargetOf(
        request.id,
        request.reference,
        files?.upload,
    );

    return (
        <WorkspaceShell>
            <Head title={`${request.reference} ${request.title}`} />
            <main
                className={cn(SHELL_CONTAINER, 'grid grid-cols-1 gap-6 py-8')}
            >
                <section className="grid min-w-0 grid-cols-1 gap-2">
                    <p className="text-sm wrap-anywhere text-muted-foreground">
                        <Link
                            href={projectUrl}
                            className="underline-offset-4 hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {request.project.name}
                        </Link>
                        {' · '}
                        {request.reference} · shared by{' '}
                        {request.host_workspace_name}
                    </p>
                    <div className="flex min-w-0 flex-wrap items-center gap-x-3.5 gap-y-2">
                        <h1 className="min-w-0 text-2xl font-semibold tracking-tight wrap-anywhere">
                            {request.title}
                        </h1>
                        <RequestStatusBadge
                            status={request.status}
                            label={request.status_label}
                        />
                    </div>
                </section>

                <div className="flex flex-wrap items-start gap-8">
                    <section
                        aria-labelledby="conversation"
                        className="grid min-w-0 flex-[999_1_32rem] grid-cols-1 gap-3"
                    >
                        <h2
                            id="conversation"
                            className="text-base font-semibold"
                        >
                            Conversation
                        </h2>
                        {request.comments_truncated && (
                            <p className="text-sm text-muted-foreground">
                                Only the newest {timeline.length} comments are
                                shown.
                            </p>
                        )}
                        <RequestTimeline
                            opening={{
                                author_name: request.requested_by_name,
                                body: request.body,
                                created_at: request.submitted_at,
                            }}
                            items={timeline}
                            renderAttachments={(item) =>
                                files !== null &&
                                (item.attachments ?? []).length > 0 ? (
                                    <CommentAttachments
                                        files={item.attachments ?? []}
                                        downloadUrlsUrl={
                                            files.download_urls_url
                                        }
                                    />
                                ) : null
                            }
                            sideLabels={{
                                client: 'Client',
                                workspace: request.host_workspace_name,
                            }}
                        />
                        {commentUrl === null ? (
                            <p className="text-sm text-muted-foreground">
                                This request is finished, so its conversation is
                                closed.
                            </p>
                        ) : (
                            <>
                                <RequestComposer
                                    url={commentUrl}
                                    upload={uploadTarget}
                                    maxLength={bodyMax}
                                    placeholder="Reply to the client…"
                                />
                                <p className="text-xs wrap-anywhere text-muted-foreground">
                                    The client and {request.host_workspace_name}{' '}
                                    read your replies and files.
                                </p>
                            </>
                        )}
                    </section>

                    <aside className="grid min-w-0 flex-[1_1_18rem] grid-cols-1 gap-4 lg:max-w-sm">
                        <Card>
                            <CardHeader>
                                <CardTitle>Details</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-2 text-sm">
                                    <Fact term="Type">
                                        {request.kind_label}
                                    </Fact>
                                    <Fact term="Priority">
                                        {request.priority_label}
                                    </Fact>
                                    <Fact term="Needed by">
                                        {formatDay(request.needed_by)}
                                    </Fact>
                                    <Fact term="Requested by">
                                        {request.requested_by_name}
                                    </Fact>
                                    <Fact term="Updated">
                                        {formatTimestampDate(
                                            request.updated_at,
                                        )}
                                    </Fact>
                                </dl>
                            </CardContent>
                        </Card>
                        <RequestFilesPanel
                            panel={files}
                            interrupted={interruptedUploads}
                            requestId={request.id}
                            requestLabel={request.reference}
                        />
                    </aside>
                </div>
            </main>
            <UploadTray />
        </WorkspaceShell>
    );
}
