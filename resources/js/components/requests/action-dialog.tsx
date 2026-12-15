import { useId, useState } from 'react';
import { FieldError, fieldErrorProps } from '@/components/form-field';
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
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type { RequestAction } from '@/types/requests';
import { useRequestMutation } from './use-request-mutation';

/** Errors a transition can come back with that belong to no field on this form. */
function formErrors(
    errors: Partial<Record<string, string>>,
    failure: string | null,
): string[] {
    const named = ['expected_version', 'transition']
        .map((key) => errors[key])
        .filter((message): message is string => message !== undefined);

    // A refusal that named no field - a stale version, a lost connection - says why once.
    return named.length === 0 &&
        failure !== null &&
        errors.message === undefined
        ? [failure]
        : named;
}

function ActionForm({
    action,
    version,
    messageMax,
    onDone,
}: {
    action: RequestAction;
    version: string;
    messageMax: number;
    onDone: () => void;
}) {
    const id = useId();
    // Captured when the dialog opens, so `version` is the one on screen now.
    const [expectedVersion] = useState(version);
    const [message, setMessage] = useState('');
    const mutation = useRequestMutation();
    const fieldError = mutation.errors.message;
    const processing = mutation.locked;

    return (
        <form
            className="grid grid-cols-1 gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                void mutation.run(
                    'POST',
                    action.url,
                    action.needs_message
                        ? {
                              transition: action.key,
                              expected_version: expectedVersion,
                              message,
                          }
                        : {
                              transition: action.key,
                              expected_version: expectedVersion,
                          },
                    { done: onDone },
                );
            }}
        >
            {action.needs_message && (
                <div className="grid grid-cols-1 gap-1.5">
                    <Label htmlFor={id}>
                        {action.message_label ?? 'Message'}
                    </Label>
                    <Textarea
                        id={id}
                        required
                        rows={5}
                        maxLength={messageMax}
                        disabled={processing}
                        value={message}
                        onChange={(event) => setMessage(event.target.value)}
                        className="min-h-28"
                        {...fieldErrorProps(id, fieldError)}
                    />
                    {fieldError !== undefined && (
                        <FieldError id={id}>{fieldError}</FieldError>
                    )}
                </div>
            )}
            {formErrors(mutation.errors, mutation.failure).map((message) => (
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
                <Button
                    type="submit"
                    variant={
                        action.tone === 'destructive'
                            ? 'destructive'
                            : 'default'
                    }
                    disabled={mutation.pending}
                >
                    {action.label}
                </Button>
            </DialogFooter>
        </form>
    );
}

/**
 * One transition that needs more than a click: a message the other side reads
 * (asking the client, declining with a reason), or a confirmation before an
 * act that ends the request.
 */
export function ActionDialog({
    action,
    version,
    messageMax,
    open,
    onOpenChange,
}: {
    action: RequestAction;
    version: string;
    messageMax: number;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle className="wrap-anywhere">
                        {action.label}
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {action.description}
                    </DialogDescription>
                </DialogHeader>
                {open && (
                    <ActionForm
                        action={action}
                        version={version}
                        messageMax={messageMax}
                        onDone={() => onOpenChange(false)}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}
