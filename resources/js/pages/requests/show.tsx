import { Head, useForm } from '@inertiajs/react';
import { PencilIcon } from 'lucide-react';
import { useState } from 'react';
import { FormField } from '@/components/form-field';
import { RequestFilesPanel } from '@/components/requests/files/request-files-panel';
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
import { RequestTimeline } from '@/components/requests/request-timeline';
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
    const form = useForm<RequestFormData & { assignee: string }>({
        ...requestFormFrom(request, projectValue),
        assignee: assignee ?? '',
    });
    const errors = form.errors as RequestFormErrors;

    return (
        <form
            className="grid grid-cols-1 gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                form.transform((data) => ({
                    ...requestPayload(data),
                    assignee: data.assignee === '' ? null : data.assignee,
                    version: request.version,
                }));
                form.patch(url, { preserveScroll: true, onSuccess: onDone });
            }}
        >
            <RequestFormFields
                layout="compact"
                data={form.data}
                errors={errors}
                options={options}
                disabled={form.processing}
                setField={(field, value) => form.setData(field, value)}
            />
            <FormField label="Assignee" error={errors.assignee}>
                {(id, aria) => (
                    <OptionSelect
                        id={id}
                        {...aria}
                        disabled={form.processing}
                        value={form.data.assignee}
                        options={selectOptions(options.assignees, 'Nobody')}
                        onValueChange={(value) =>
                            form.setData('assignee', value)
                        }
                        className="sm:max-w-md"
                    />
                )}
            </FormField>
            {errors.version !== undefined && (
                <p
                    role="alert"
                    className="text-sm wrap-anywhere text-destructive"
                >
                    {errors.version}
                </p>
            )}
            <DialogFooter>
                <DialogClose
                    render={
                        <Button
                            type="button"
                            variant="outline"
                            disabled={form.processing}
                        >
                            Cancel
                        </Button>
                    }
                />
                <Button type="submit" disabled={form.processing}>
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
    actions,
    files,
    update_url: updateUrl,
    options,
    assignee,
    project_value: projectValue,
}: RequestShowProps) {
    const clientName = request.client?.name ?? 'Client';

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
                            sideLabels={{
                                client: clientName,
                                workspace: 'Your team',
                            }}
                        />
                        {commentUrl !== null && (
                            <RequestComposer
                                url={commentUrl}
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
                                    <EditRequest
                                        url={updateUrl}
                                        request={request}
                                        options={options}
                                        assignee={assignee}
                                        projectValue={projectValue}
                                    />
                                )
                            }
                        />
                        <RequestFilesPanel panel={files} />
                    </aside>
                </div>
            </main>
        </WorkspaceShell>
    );
}
