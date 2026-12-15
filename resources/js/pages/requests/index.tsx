import { Head } from '@inertiajs/react';
import { PlusIcon } from 'lucide-react';
import { useState } from 'react';
import { AttachmentPicker } from '@/components/requests/files/attachment-picker';
import { queueForNewRequest } from '@/components/requests/files/new-request-uploads';
import type { PickedFile } from '@/components/requests/files/upload-plan';
import { UploadTray } from '@/components/requests/files/upload-tray';
import { RequestFilters } from '@/components/requests/request-filters';
import {
    emptyRequestForm,
    RequestFormFields,
    requestPayload,
} from '@/components/requests/request-form-fields';
import type {
    RequestFormData,
    RequestFormErrors,
} from '@/components/requests/request-form-fields';
import {
    NextPage,
    RequestTable,
    RequestTabs,
} from '@/components/requests/request-list';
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
import { StatTile } from '@/components/ui/stat-tile';
import WorkspaceShell from '@/layouts/workspace-shell';
import { SHELL_CONTAINER } from '@/lib/layout';
import { cn } from '@/lib/utils';
import type { RequestFileUploadLimits } from '@/types/request-files';
import type { RequestFormOptions, RequestsIndexProps } from '@/types/requests';

function LogRequestForm({
    url,
    options,
    uploadLimits,
}: {
    url: string;
    options: RequestFormOptions;
    uploadLimits: RequestFileUploadLimits | null;
}) {
    const [data, setData] = useState<RequestFormData>(() =>
        emptyRequestForm(options),
    );
    const [files, setFiles] = useState<PickedFile[]>([]);
    const mutation = useRequestMutation();
    const errors: RequestFormErrors = mutation.errors;
    const processing = mutation.locked;
    const failure = Object.keys(errors).length === 0 ? mutation.failure : null;

    return (
        <form
            className="grid grid-cols-1 gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                // The new request's own page is where the conversation continues.
                void mutation.run('POST', url, requestPayload(data), {
                    navigate: true,
                    // Chosen files go up once the request's page is open.
                    done: (saved) => {
                        queueForNewRequest(saved, files);
                    },
                });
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
            {uploadLimits !== null && (
                <AttachmentPicker
                    maxFileBytes={uploadLimits.max_file_bytes}
                    value={files}
                    onChange={setFiles}
                    disabled={processing}
                />
            )}
            {failure !== null && (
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
                    Log request
                </Button>
            </DialogFooter>
        </form>
    );
}

/**
 * A request taken by phone or email, written down for the client. It is
 * recorded as the operator's, and opens like any other request.
 */
function LogRequest({
    url,
    options,
    uploadLimits,
    clientName,
}: {
    url: string;
    options: RequestFormOptions;
    uploadLimits: RequestFileUploadLimits | null;
    clientName: string | null;
}) {
    const [open, setOpen] = useState(false);

    return (
        <>
            <Button
                type="button"
                variant="outline"
                onClick={() => setOpen(true)}
            >
                <PlusIcon aria-hidden="true" />
                Log a request
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>Log a request</DialogTitle>
                        <DialogDescription className="wrap-anywhere">
                            {clientName === null
                                ? 'Something a client asked for by phone or email. It is recorded as yours.'
                                : `Something ${clientName} asked for by phone or email. It is recorded as yours.`}
                        </DialogDescription>
                    </DialogHeader>
                    {open && (
                        <LogRequestForm
                            url={url}
                            options={options}
                            uploadLimits={uploadLimits}
                        />
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

/**
 * Workspace › Requests: every request the viewer may triage, across clients or
 * for one client. The counts say where the queue stands; the tabs filter it.
 */
export default function RequestsIndex({
    scope,
    client,
    requests,
    next_url: nextUrl,
    tabs,
    filters,
    counts,
    empty,
    create,
}: RequestsIndexProps) {
    const clientName = client?.name ?? null;

    return (
        <WorkspaceShell activeModule="requests" activeSection="requests">
            <Head
                title={
                    clientName === null ? 'Requests' : `${clientName} requests`
                }
            />

            <main
                className={cn(SHELL_CONTAINER, 'grid grid-cols-1 gap-6 py-7')}
            >
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div className="grid min-w-0 flex-1 basis-80 grid-cols-1 gap-1.5">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Requests
                        </h1>
                        <p className="wrap-anywhere text-muted-foreground">
                            {scope === 'workspace' || clientName === null
                                ? 'Across all clients.'
                                : `From ${clientName}.`}
                        </p>
                    </div>
                    {create !== null && (
                        <LogRequest
                            url={create.url}
                            options={create.options}
                            uploadLimits={create.upload_limits}
                            clientName={clientName}
                        />
                    )}
                </div>

                <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,11rem),1fr))] gap-3">
                    <StatTile
                        label="New, not triaged"
                        value={counts.submitted}
                    />
                    <StatTile
                        label="Waiting on us"
                        value={counts.waiting_on_us}
                    />
                    <StatTile
                        label="Waiting on the client"
                        value={counts.waiting_on_client}
                    />
                    <StatTile label="In progress" value={counts.in_progress} />
                </div>

                <section
                    aria-label="Request list"
                    className="grid grid-cols-1 gap-3.5"
                >
                    <div className="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2">
                        <RequestTabs tabs={tabs} />
                        <RequestFilters filters={filters} />
                    </div>

                    {empty === 'none_matching' ? (
                        <p className="text-sm text-muted-foreground">
                            No requests match these filters. Clear them to see
                            the rest.
                        </p>
                    ) : empty === 'none_yet' ? (
                        <p className="text-sm wrap-anywhere text-muted-foreground">
                            {clientName === null
                                ? 'No requests yet. What clients ask for in the portal, and what you log for them, appears here.'
                                : `No requests from ${clientName} yet.`}
                        </p>
                    ) : empty === 'none_in_tab' ? (
                        <p className="text-sm text-muted-foreground">
                            Nothing in this tab right now. The other tabs have
                            the rest.
                        </p>
                    ) : (
                        <RequestTable
                            requests={requests}
                            showClient={scope === 'workspace'}
                            showAssignee
                            showPriority
                        />
                    )}

                    <NextPage url={nextUrl} />
                </section>
            </main>
            <UploadTray />
        </WorkspaceShell>
    );
}
