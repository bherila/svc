import { CheckIcon } from 'lucide-react';
import { useRef, useState } from 'react';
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
import { useUnknownWriteGuard } from '@/hooks/use-unknown-write-guard';
import { apiRequest, newIdempotencyKey } from '@/lib/api';
import type { ApiResult } from '@/lib/api';
import { refreshPageProps } from '@/lib/refresh-page-props';
import type {
    RequestAction,
    RequestDetail,
    RequestOption,
} from '@/types/requests';

type Saved = { version: string };
type Errors = Partial<Record<string, string>>;

/**
 * One approval, held until its outcome is known: the project save and the
 * approval each keep their idempotency key, so a retry after a lost answer
 * replays what already happened instead of doing it again.
 */
type Attempt = {
    project: string;
    saveKey: string;
    approveKey: string;
    uncertain: boolean;
    /** The version the project save produced, once it is confirmed. */
    saved?: string;
    approved: boolean;
};

function versionOf(result: Extract<ApiResult<Saved>, { ok: true }>) {
    return typeof result.data?.version === 'string' &&
        result.data.version.trim() !== ''
        ? result.data.version
        : null;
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
    const [unresolved, setUnresolved] = useState(false);
    const attempt = useRef<Attempt | null>(null);

    useUnknownWriteGuard(
        () => attempt.current !== null && !attempt.current.approved,
        () =>
            setErrors({
                expected_version:
                    'Check the original change before leaving this page.',
            }),
    );

    const refused = (
        original: Attempt,
        result: Extract<ApiResult<Saved>, { ok: false }>,
    ) => {
        setErrors({
            expected_version: result.message,
            ...Object.fromEntries(
                Object.entries(result.errors ?? {}).map(([field, messages]) => [
                    field,
                    messages[0],
                ]),
            ),
        });
        original.uncertain ||=
            result.status === 0 ||
            result.status === 408 ||
            result.status >= 500;
        setUnresolved(original.uncertain);

        if (!original.uncertain) {
            attempt.current = null;
        }
    };

    const submit = async () => {
        if (project === '') {
            setErrors({ project: 'Choose the project this work goes to.' });

            return;
        }

        attempt.current ??= {
            project,
            saveKey: newIdempotencyKey(),
            approveKey: newIdempotencyKey(),
            uncertain: false,
            approved: false,
        };
        const original = attempt.current;
        setErrors({});
        setProcessing(true);

        try {
            let version = original.saved ?? request.version;

            // The project first, then the approval against the version that
            // save produced: approving with the version on screen would be
            // refused as stale the moment the project change landed.
            if (
                original.saved === undefined &&
                original.project !== (projectValue ?? '') &&
                updateUrl !== null
            ) {
                const saved = await apiRequest<Saved>(
                    'PATCH',
                    updateUrl,
                    {
                        ...requestPayload(
                            requestFormFrom(request, original.project),
                        ),
                        assignee,
                        expected_version: request.version,
                    },
                    original.saveKey,
                );

                if (!saved.ok) {
                    refused(original, saved);

                    return;
                }

                const next = versionOf(saved);

                if (next === null) {
                    original.uncertain = true;
                    setUnresolved(true);
                    setErrors({
                        expected_version:
                            'The project was saved, but the request could not be reloaded. Check it before approving again.',
                    });

                    return;
                }

                original.saved = next;
                version = next;
            }

            if (!original.approved) {
                const approved = await apiRequest<Saved>(
                    'POST',
                    action.url,
                    { transition: action.key, expected_version: version },
                    original.approveKey,
                );

                if (!approved.ok) {
                    refused(original, approved);

                    return;
                }

                original.approved = true;
            }

            await refreshPageProps({ requireSuccess: true });
            attempt.current = null;
            setUnresolved(false);
            onDone();
        } catch {
            original.uncertain = true;
            setUnresolved(true);
            setErrors({
                expected_version:
                    'The approval could not be confirmed on this page. Check the request before approving again.',
            });
        } finally {
            setProcessing(false);
        }
    };

    const locked = processing || unresolved;
    const otherErrors = ['expected_version', 'transition', 'message']
        .map((key) => errors[key])
        .filter((message): message is string => message !== undefined);

    return (
        <form
            className="grid grid-cols-1 gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                void submit();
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
                                disabled={locked || updateUrl === null}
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
