import { Head } from '@inertiajs/react';
import { PencilIcon } from 'lucide-react';
import { useState } from 'react';
import { FormField } from '@/components/form-field';
import { AssignRequest } from '@/components/requests/assign-request';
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
import {
    RequestFormFields,
    requestFormFrom,
    requestPayload,
    selectOptions,
} from '@/components/requests/request-form-fields';
import type {
    RequestFormData,
    RequestFormErrors,
} from '@/components/requests/request-form-fields';
import { RequestProposalCard } from '@/components/requests/request-proposal-card';
import { RequestTimeline } from '@/components/requests/request-timeline';
import { SubcontractorsCard } from '@/components/requests/subcontractors-card';
import { useRequestMutation } from '@/components/requests/use-request-mutation';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { OptionSelect } from '@/components/ui/option-select';
import WorkspaceShell from '@/layouts/workspace-shell';
import { SHELL_CONTAINER } from '@/lib/layout';
import { cn } from '@/lib/utils';
import type { RequestShowProps } from '@/types/requests';

function EditRequestForm({
    url,
    request,
    options,
    assignee,
    projectValue,
    onDone,
}: {
    url: string;
    request: RequestShowProps['request'];
    options: RequestShowProps['options'];
    assignee: string | null;
    projectValue: string | null;
    onDone: () => void;
}) {
    const [data, setData] = useState<RequestFormData & { assignee: string }>(
        () => ({
            ...requestFormFrom(request, projectValue),
            assignee: assignee ?? '',
        }),
    );
    // Captured when the dialog opens: the version the edits were made against.
    const [expectedVersion] = useState(request.version);
    const mutation = useRequestMutation();
    const errors: RequestFormErrors = mutation.errors;
    const processing = mutation.locked;
    const failure =
        errors.expected_version ??
        (Object.keys(errors).length === 0 ? mutation.failure : null);

    return (
        <form
            className="grid grid-cols-1 gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                void mutation.run(
                    'PATCH',
                    url,
                    {
                        ...requestPayload(data),
                        assignee: data.assignee === '' ? null : data.assignee,
                        expected_version: expectedVersion,
                    },
                    { done: onDone },
                );
            }}
        >
            <RequestFormFields
                layout="compact"
                data={data}
                errors={errors}
                options={options}
                disabled={processing}
                setField={(field, value) =>
                    setData((current) => ({ ...current, [field]: value }))
                }
            />
            <FormField label="Assignee" error={errors.assignee}>
                {(id, aria) => (
                    <OptionSelect
                        id={id}
                        {...aria}
                        disabled={processing}
                        value={data.assignee}
                        options={selectOptions(options.assignees, 'Nobody')}
                        onValueChange={(value) =>
                            setData((current) => ({
                                ...current,
                                assignee: value,
                            }))
                        }
                        className="sm:max-w-md"
                    />
                )}
            </FormField>
            {failure !== null && failure !== undefined && (
                <p
                    role="alert"
                    className="text-sm wrap-anywhere text-destructive"
                >
                    {failure}
                </p>
            )}
            <DialogFooter>
                <DialogClose
                    render={
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                        >
                            Cancel
                        </Button>
                    }
                />
                <Button type="submit" disabled={mutation.pending}>
                    Save details
                </Button>
            </DialogFooter>
        </form>
    );
}

function EditRequest(props: {
    url: string;
    request: RequestShowProps['request'];
    options: RequestShowProps['options'];
    assignee: string | null;
    projectValue: string | null;
}) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setOpen(true)}
            >
                <PencilIcon aria-hidden="true" />
                Edit details
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Edit details</DialogTitle>
                        <DialogDescription className="wrap-anywhere">
                            {props.request.reference} · changes are recorded on
                            the request.
                        </DialogDescription>
                    </DialogHeader>
                    {open && (
                        <EditRequestForm
                            {...props}
                            onDone={() => setOpen(false)}
                        />
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

/**
 * Workspace › Request: one request as the team sees it - the conversation with
 * internal notes in it, the details to triage, and the next step.
 */
export default function RequestShow({
    request,
    timeline,
    comment_url: commentUrl,
    can_comment_internally: canCommentInternally,
    subcontractors,
    actions,
    files,
    interrupted_uploads: interruptedUploads,
    agent,
    update_url: updateUrl,
    options,
    assignee,
    project_value: projectValue,
    proposal,
    where_work_goes: whereWorkGoes,
}: RequestShowProps) {
    const clientName = request.client?.name ?? 'Client';
    const uploadTarget = useUploadTargetOf(
        request.id,
        request.reference,
        files?.upload,
    );

    return (
        <WorkspaceShell activeModule="requests" activeSection="requests">
            <Head title={`${request.reference} ${request.title}`} />

            <main
                className={cn(SHELL_CONTAINER, 'grid grid-cols-1 gap-6 py-7')}
            >
                <RequestHeading request={request} />

                {actions.length > 0 && (
                    <section
                        aria-labelledby="next-step"
                        className="grid grid-cols-1 gap-2"
                    >
                        <h2 id="next-step" className="text-sm font-medium">
                            Next step
                        </h2>
                        <RequestActions
                            actions={actions}
                            version={request.version}
                            messageMax={options.limits.message_max}
                            label="Next step"
                            approve={{
                                request,
                                updateUrl,
                                assignee,
                                projectValue,
                                projects: options.projects,
                                whereWorkGoes,
                            }}
                        />
                    </section>
                )}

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
                                client: clientName,
                                workspace: 'Your team',
                            }}
                        />
                        {commentUrl !== null && (
                            <RequestComposer
                                url={commentUrl}
                                upload={uploadTarget}
                                maxLength={options.limits.body_max}
                                placeholder="Reply to the client…"
                                allowInternal={canCommentInternally}
                            />
                        )}
                    </section>

                    <aside className="grid min-w-0 flex-[1_1_18rem] grid-cols-1 gap-4 lg:max-w-sm">
                        <RequestFacts
                            request={request}
                            showAssignee
                            action={
                                updateUrl === null ? undefined : (
                                    <div className="flex flex-wrap gap-2">
                                        <AssignRequest
                                            url={updateUrl}
                                            reference={request.reference}
                                            version={request.version}
                                            assignees={options.assignees}
                                            assignee={assignee}
                                        />
                                        <EditRequest
                                            url={updateUrl}
                                            request={request}
                                            options={options}
                                            assignee={assignee}
                                            projectValue={projectValue}
                                        />
                                    </div>
                                )
                            }
                        />
                        <RequestProposalCard
                            proposal={proposal}
                            side="workspace"
                        />
                        {subcontractors !== null && (
                            <SubcontractorsCard
                                access={subcontractors}
                                reference={request.reference}
                            />
                        )}
                        <RequestFilesPanel
                            panel={files}
                            interrupted={interruptedUploads}
                            requestId={request.id}
                            requestLabel={request.reference}
                        />
                        <OpenInAgent agent={agent} />
                    </aside>
                </div>
            </main>
            <UploadTray />
        </WorkspaceShell>
    );
}
