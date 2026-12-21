import { Head } from '@inertiajs/react';
import { CommentAttachments } from '@/components/requests/files/comment-attachments';
import { RequestFilesPanel } from '@/components/requests/files/request-files-panel';
import { UploadTray } from '@/components/requests/files/upload-tray';
import { useUploadTargetOf } from '@/components/requests/files/use-uploads';
import { OpenInAgent } from '@/components/requests/open-in-agent';
import { RequestActions } from '@/components/requests/request-actions';
import { RequestComposer } from '@/components/requests/request-composer';
import {
    RequestFacts,
    RequestHeading,
} from '@/components/requests/request-detail';
import { RequestProposalCard } from '@/components/requests/request-proposal-card';
import { RequestTimeline } from '@/components/requests/request-timeline';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import WorkspaceShell from '@/layouts/workspace-shell';
import { SHELL_CONTAINER } from '@/lib/layout';
import { cn } from '@/lib/utils';
import type { PortalRequestShowProps } from '@/types/requests';

/**
 * The comment and transition-message limits from the route rules. This page's
 * props carry no form options, so the browser's own cap is set here; the server
 * validates either way.
 */
const BODY_MAX = 20000;
const MESSAGE_MAX = 5000;

/**
 * Portal › Request: one request, its conversation, and what the client can do
 * with it - reply, or withdraw it while it has not been approved.
 */
export default function PortalRequestShow({
    request,
    timeline,
    comment_url: commentUrl,
    actions,
    files,
    interrupted_uploads: interruptedUploads,
    agent,
    proposal,
    workspace_name: workspaceName,
}: PortalRequestShowProps) {
    const uploadTarget = useUploadTargetOf(
        request.id,
        request.reference,
        files?.upload,
    );

    return (
        <WorkspaceShell activeModule="requests">
            <Head title={`${request.reference} ${request.title}`} />

            <main
                className={cn(SHELL_CONTAINER, 'grid grid-cols-1 gap-6 py-7')}
            >
                <RequestHeading request={request} />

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
                                client: 'Your team',
                                workspace: workspaceName,
                            }}
                        />
                        {commentUrl !== null && (
                            <RequestComposer
                                url={commentUrl}
                                upload={uploadTarget}
                                maxLength={BODY_MAX}
                                placeholder={`Reply to ${workspaceName}…`}
                            />
                        )}
                    </section>

                    <aside className="grid min-w-0 flex-[1_1_18rem] grid-cols-1 gap-4 lg:max-w-sm">
                        <RequestFacts request={request} showAssignee={false} />
                        <RequestProposalCard
                            proposal={proposal}
                            side="client"
                        />
                        <RequestFilesPanel
                            panel={files}
                            interrupted={interruptedUploads}
                            requestId={request.id}
                            requestLabel={request.reference}
                        />
                        <OpenInAgent agent={agent} />
                        {actions.length > 0 && (
                            <Card>
                                <CardHeader>
                                    <CardTitle>Changed your mind?</CardTitle>
                                </CardHeader>
                                <CardContent className="grid grid-cols-1 gap-3">
                                    {actions.map((action) => (
                                        <p
                                            key={action.key}
                                            className="leading-snug wrap-anywhere text-muted-foreground"
                                        >
                                            {action.description}
                                        </p>
                                    ))}
                                    <RequestActions
                                        actions={actions}
                                        version={request.version}
                                        messageMax={MESSAGE_MAX}
                                        label="Request actions"
                                    />
                                </CardContent>
                            </Card>
                        )}
                    </aside>
                </div>
            </main>
            <UploadTray />
        </WorkspaceShell>
    );
}
