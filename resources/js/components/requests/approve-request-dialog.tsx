import type { Errors, Page } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { CheckIcon } from 'lucide-react';
import { useState } from 'react';
import { FormField } from '@/components/form-field';
import {
    requestFormFrom,
    requestPayload,
    selectOptions,
} from '@/components/requests/request-form-fields';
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
import type {
    RequestAction,
    RequestDetail,
    RequestOption,
    RequestShowProps,
} from '@/types/requests';

function versionOf(page: Page): number | null {
    const request = (page.props as unknown as Partial<RequestShowProps>)
        .request;

    return typeof request?.version === 'number' ? request.version : null;
}

function ApproveForm({
    action,
    request,
    updateUrl,
    assignee,
    projectValue,
    projects,
    onDone,
}: {
    action: RequestAction;
    request: RequestDetail;
    updateUrl: string | null;
    assignee: string | null;
    projectValue: string | null;
    projects: RequestOption[];
    onDone: () => void;
}) {
    const [project, setProject] = useState(projectValue ?? '');
    const [errors, setErrors] = useState<Errors>({});
    const [processing, setProcessing] = useState(false);
    const failed = (next: Errors) => {
        setErrors(next);
        setProcessing(false);
    };

    const approve = (version: number) =>
        router.post(
            action.url,
            { transition: action.key, version },
            {
                preserveScroll: true,
                onSuccess: () => onDone(),
                onError: failed,
                onFinish: () => setProcessing(false),
            },
        );

    const submit = () => {
        if (project === '') {
            setErrors({ project: 'Choose the project this work goes to.' });

            return;
        }

        setErrors({});
        setProcessing(true);

        if (project === (projectValue ?? '') || updateUrl === null) {
            approve(request.version);

            return;
        }

        // The project first, then the approval against the version that save
        // produced: approving with the version on screen would be refused as
        // stale the moment the project change landed.
        router.patch(
            updateUrl,
            {
                ...requestPayload(requestFormFrom(request, project)),
                assignee,
                version: request.version,
            },
            {
                preserveState: true,
                preserveScroll: true,
                onSuccess: (page) => {
                    const version = versionOf(page);

                    if (version === null) {
                        failed({
                            version:
                                'The project was saved, but the request could not be reloaded. Approve it again.',
                        });

                        return;
                    }

                    approve(version);
                },
                onError: failed,
            },
        );
    };

    const otherErrors = ['version', 'transition', 'message']
        .map((key) => errors[key])
        .filter((message): message is string => message !== undefined);

    return (
        <form
            className="grid grid-cols-1 gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                submit();
            }}
        >
            <fieldset className="grid min-w-0 grid-cols-1 gap-3">
                <legend className="mb-3 text-sm font-medium">
                    Where does this work go?
                </legend>
                <div
                    data-selected="true"
                    className="grid grid-cols-1 gap-3 rounded-lg p-3 ring-2 ring-foreground"
                >
                    <p className="flex items-center gap-2 text-sm font-medium">
                        <CheckIcon aria-hidden="true" className="size-4" />
                        Add to existing work
                    </p>
                    <FormField label="Project" error={errors.project}>
                        {(id, aria) => (
                            <OptionSelect
                                id={id}
                                {...aria}
                                disabled={processing || updateUrl === null}
                                placeholder="Choose a project"
                                value={project}
                                options={selectOptions(projects)}
                                onValueChange={setProject}
                            />
                        )}
                    </FormField>
                </div>
                <div
                    aria-disabled="true"
                    className="grid grid-cols-1 gap-1 rounded-lg p-3 text-muted-foreground ring-1 ring-border"
                >
                    <p className="text-sm font-medium">
                        New engagement — send a proposal
                    </p>
                    <p className="text-xs">Coming soon</p>
                </div>
            </fieldset>
            {otherErrors.map((message) => (
                <p
                    key={message}
                    role="alert"
                    className="text-sm wrap-anywhere text-destructive"
                >
                    {message}
                </p>
            ))}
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
                <Button type="submit" disabled={processing}>
                    {action.label}
                </Button>
            </DialogFooter>
        </form>
    );
}

/**
 * Approving a request, which is also deciding where its work lives.
 *
 * Slice 1 offers one destination: a project the client already has. Changing
 * the project saves the request first and approves it against the version that
 * save produced. Kept apart from the detail page so the inbox can open it from
 * a row later.
 */
export function ApproveRequestDialog({
    open,
    onOpenChange,
    ...props
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    action: RequestAction;
    request: RequestDetail;
    updateUrl: string | null;
    assignee: string | null;
    projectValue: string | null;
    projects: RequestOption[];
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Approve request</DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {props.action.description}
                    </DialogDescription>
                </DialogHeader>
                {open && (
                    <ApproveForm
                        {...props}
                        onDone={() => onOpenChange(false)}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}
