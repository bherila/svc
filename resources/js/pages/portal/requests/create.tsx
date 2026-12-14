import { Head, useForm } from '@inertiajs/react';
import {
    emptyRequestForm,
    RequestFormFields,
    requestPayload,
} from '@/components/requests/request-form-fields';
import type {
    RequestFormData,
    RequestFormErrors,
} from '@/components/requests/request-form-fields';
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
 * to the new request's own page, where the conversation continues.
 */
export default function PortalRequestCreate({
    store_url: storeUrl,
    options,
    workspace_name: workspaceName,
}: PortalRequestCreateProps) {
    const form = useForm<RequestFormData>(emptyRequestForm(options));
    const errors = form.errors as RequestFormErrors;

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
                        form.transform((data) => requestPayload(data));
                        form.post(storeUrl);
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
                        data={form.data}
                        errors={errors}
                        options={options}
                        disabled={form.processing}
                        setField={(field, value) => form.setData(field, value)}
                    />

                    <div className="flex flex-wrap items-center gap-3 border-t border-border pt-5">
                        <Button type="submit" disabled={form.processing}>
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
        </WorkspaceShell>
    );
}
