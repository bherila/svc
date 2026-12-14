import { useForm } from '@inertiajs/react';
import { useId } from 'react';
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

/** Errors a transition can come back with that belong to no field on this form. */
function formErrors(errors: Partial<Record<string, string>>): string[] {
    return ['version', 'transition']
        .map((key) => errors[key])
        .filter((message): message is string => message !== undefined);
}

function ActionForm({
    action,
    version,
    messageMax,
    onDone,
}: {
    action: RequestAction;
    version: number;
    messageMax: number;
    onDone: () => void;
}) {
    const id = useId();
    // Initialised when the dialog opens, so `version` is the one on screen now.
    const form = useForm({
        transition: action.key,
        version,
        message: '',
    });
    const errors = form.errors as Partial<Record<string, string>>;

    return (
        <form
            className="grid grid-cols-1 gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                form.transform((data) =>
                    action.needs_message
                        ? data
                        : {
                              transition: data.transition,
                              version: data.version,
                          },
                );
                form.post(action.url, {
                    preserveScroll: true,
                    onSuccess: onDone,
                });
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
                        disabled={form.processing}
                        value={form.data.message}
                        onChange={(event) =>
                            form.setData('message', event.target.value)
                        }
                        className="min-h-28"
                        {...fieldErrorProps(id, errors.message)}
                    />
                    {errors.message !== undefined && (
                        <FieldError id={id}>{errors.message}</FieldError>
                    )}
                </div>
            )}
            {formErrors(errors).map((message) => (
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
                            disabled={form.processing}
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
                    disabled={form.processing}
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
    version: number;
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
