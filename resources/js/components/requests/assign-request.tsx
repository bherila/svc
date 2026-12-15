import { UserRoundIcon } from 'lucide-react';
import { useState } from 'react';
import { FormField } from '@/components/form-field';
import { selectOptions } from '@/components/requests/request-form-fields';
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
import type { RequestOption } from '@/types/requests';

/**
 * The `requests.update` body for an assignment: the assignee alone (only what
 * is sent changes), `null` for nobody, against the version the dialog opened on.
 */
export function assignPayload(
    assignee: string,
    expectedVersion: string,
): { assignee: string | null; expected_version: string } {
    return {
        assignee: assignee === '' ? null : assignee,
        expected_version: expectedVersion,
    };
}

function AssignForm({
    url,
    version,
    assignees,
    assignee,
    onDone,
}: {
    url: string;
    version: string;
    assignees: RequestOption[];
    assignee: string | null;
    onDone: () => void;
}) {
    const current = assignee ?? '';
    const [value, setValue] = useState(current);
    // Captured when the dialog opens: the version the choice was made against.
    const [expectedVersion] = useState(version);
    const mutation = useRequestMutation();
    const failure =
        mutation.errors.expected_version ??
        (mutation.errors.assignee === undefined ? mutation.failure : null);

    return (
        <form
            className="grid grid-cols-1 gap-5"
            onSubmit={(event) => {
                event.preventDefault();
                void mutation.run(
                    'PATCH',
                    url,
                    assignPayload(value, expectedVersion),
                    { done: onDone },
                );
            }}
        >
            <FormField label="Assignee" error={mutation.errors.assignee}>
                {(id, aria) => (
                    <OptionSelect
                        id={id}
                        {...aria}
                        disabled={mutation.locked}
                        value={value}
                        options={selectOptions(assignees, 'Nobody')}
                        onValueChange={setValue}
                        className="overflow-hidden"
                    />
                )}
            </FormField>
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
                            disabled={mutation.locked}
                        >
                            Cancel
                        </Button>
                    }
                />
                <Button
                    type="submit"
                    disabled={
                        mutation.pending ||
                        (value === current && !mutation.unresolved)
                    }
                >
                    Save assignee
                </Button>
            </DialogFooter>
        </form>
    );
}

/**
 * "Assign" on an open request: who on the team holds it, without the whole
 * "Edit details" form. Saves through `requests.update` with the current
 * version; the people offered are the server's, who work with this client.
 */
export function AssignRequest({
    url,
    reference,
    version,
    assignees,
    assignee,
}: {
    /** The request's `update_url`: null once it is finished, and then there is no button. */
    url: string | null;
    reference: string;
    version: string;
    assignees: RequestOption[];
    assignee: string | null;
}) {
    const [open, setOpen] = useState(false);

    if (url === null) {
        return null;
    }

    return (
        <>
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setOpen(true)}
            >
                <UserRoundIcon aria-hidden="true" />
                Assign
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Assign</DialogTitle>
                        <DialogDescription className="wrap-anywhere">
                            {reference} · who on the team holds this request.
                            The change is recorded on it.
                        </DialogDescription>
                    </DialogHeader>
                    {open && (
                        <AssignForm
                            url={url}
                            version={version}
                            assignees={assignees}
                            assignee={assignee}
                            onDone={() => setOpen(false)}
                        />
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}
