import { Head } from '@inertiajs/react';
import { useState } from 'react';
import { AttachmentPicker } from '@/components/requests/files/attachment-picker';
import { queueForNewRequest } from '@/components/requests/files/new-request-uploads';
import type { PickedFile } from '@/components/requests/files/upload-plan';
import { UploadTray } from '@/components/requests/files/upload-tray';
import {
    emptyRequestForm,
    RequestFormFields,
    requestPayload,
} from '@/components/requests/request-form-fields';
import type {
    RequestFormData,
    RequestFormErrors,
} from '@/components/requests/request-form-fields';
import { useRequestMutation } from '@/components/requests/use-request-mutation';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import WorkspaceShell from '@/layouts/workspace-shell';
import { SHELL_CONTAINER } from '@/lib/layout';
import { cn } from '@/lib/utils';
import type { PortalRequestCreateProps } from '@/types/requests';

/**
 * Portal › New request: what the client needs, in their own words.
 *
 * Everything but the kind, title and description is optional. Submitting goes
 * to the new request's own page, where the conversation continues. Files
 * chosen here go up once the request exists, while that page is open.
 */
export default function PortalRequestCreate({
    store_url: storeUrl,
    upload_limits: uploadLimits,
    options,
    workspace_name: workspaceName,
}: PortalRequestCreateProps) {
    const [data, setData] = useState<RequestFormData>(() =>
        emptyRequestForm(options),
    );
    const [files, setFiles] = useState<PickedFile[]>([]);
    const mutation = useRequestMutation();
    const errors: RequestFormErrors = mutation.errors;
    const processing = mutation.locked;
    const failure = Object.keys(errors).length === 0 ? mutation.failure : null;

    return (
        <WorkspaceShell activeModule="requests">
            <Head title="New request" />

            <main
                className={cn(
                    SHELL_CONTAINER,
                    'flex flex-wrap items-start gap-10 py-8',
                )}
            >
                <form
                    className="grid min-w-0 flex-[999_1_32rem] grid-cols-1 gap-7"
                    onSubmit={(event) => {
                        event.preventDefault();
                        void mutation.run(
                            'POST',
                            storeUrl,
                            requestPayload(data),
                            {
                                navigate: true,
                                done: (saved) => {
                                    queueForNewRequest(saved, files);
                                },
                            },
                        );
                    }}
                >
                    <div className="grid grid-cols-1 gap-1.5">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            New request
                        </h1>
                        <p className="text-muted-foreground">
                            Tell us what you need. Rough is fine; we will ask if
                            anything is unclear.
                        </p>
                    </div>

                    <RequestFormFields
                        data={data}
                        errors={errors}
                        options={options}
                        disabled={processing}
                        setField={(field, value) =>
                            setData((current) => ({
                                ...current,
                                [field]: value,
                            }))
                        }
                    />

                    {uploadLimits !== null && (
                        <section
                            aria-labelledby="request-files"
                            className="grid min-w-0 grid-cols-1 gap-2"
                        >
                            <h2
                                id="request-files"
                                className="text-sm font-medium"
                            >
                                Files (optional)
                            </h2>
                            <AttachmentPicker
                                maxFileBytes={uploadLimits.max_file_bytes}
                                value={files}
                                onChange={setFiles}
                                disabled={processing}
                            />
                        </section>
                    )}

                    {failure !== null && (
                        <p
                            role="alert"
                            className="text-sm wrap-anywhere text-destructive"
                        >
                            {failure}
                        </p>
                    )}

                    <div className="flex flex-wrap items-center gap-3 border-t border-border pt-5">
                        <Button type="submit" disabled={mutation.pending}>
                            Submit request
                        </Button>
                        <span className="min-w-0 flex-1 basis-64 text-sm wrap-anywhere text-muted-foreground">
                            {workspaceName} is notified and the request opens
                            here for questions and answers.
                        </span>
                    </div>
                </form>

                <aside className="grid min-w-0 flex-[1_1_18rem] grid-cols-1 gap-4 lg:max-w-sm">
                    <Card>
                        <CardHeader>
                            <CardTitle>What happens next</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ol className="grid list-decimal grid-cols-1 gap-2.5 ps-4 leading-snug text-muted-foreground">
                                <li className="wrap-anywhere">
                                    {workspaceName} reviews it.
                                </li>
                                <li>
                                    If anything is unclear, the question comes
                                    back here on the request.
                                </li>
                                <li>
                                    Paid work can come back as a proposal you
                                    accept, question or decline.
                                </li>
                                <li>
                                    Once approved, progress shows on the
                                    request.
                                </li>
                            </ol>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader>
                            <CardTitle>Who can see this</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <p className="leading-snug wrap-anywhere text-muted-foreground">
                                People at your company with portal access, and{' '}
                                {workspaceName}.
                            </p>
                        </CardContent>
                    </Card>
                </aside>
            </main>
            <UploadTray />
        </WorkspaceShell>
    );
}
