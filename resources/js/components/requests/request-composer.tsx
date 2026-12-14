import { SendIcon } from 'lucide-react';
import { useId, useState } from 'react';
import { FieldError, fieldErrorProps } from '@/components/form-field';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import { useRequestMutation } from './use-request-mutation';

/**
 * The reply box under a request's conversation.
 *
 * `internal` is offered only when the server says this viewer may write
 * internal notes, and is not sent at all otherwise: a client's side of the
 * request takes a body and nothing else.
 */
export function RequestComposer({
    url,
    placeholder,
    maxLength,
    allowInternal = false,
}: {
    url: string;
    placeholder: string;
    maxLength: number;
    allowInternal?: boolean;
}) {
    const id = useId();
    const [data, setData] = useState({ body: '', internal: false });
    const mutation = useRequestMutation();
    const error = mutation.errors.body ?? mutation.failure ?? undefined;
    const internal = allowInternal && data.internal;
    const processing = mutation.locked;

    return (
        <form
            aria-label="Reply"
            className={cn(
                'grid min-w-0 grid-cols-1 gap-3 rounded-xl p-3 ring-1 ring-border',
                internal && 'bg-amber-500/10 ring-amber-500',
            )}
            onSubmit={(event) => {
                event.preventDefault();
                void mutation.run(
                    'POST',
                    url,
                    allowInternal
                        ? { body: data.body, internal: data.internal }
                        : { body: data.body },
                    {
                        done: () =>
                            setData((current) => ({ ...current, body: '' })),
                    },
                );
            }}
        >
            <Label htmlFor={id} className="sr-only">
                {internal ? 'Internal note' : 'Reply'}
            </Label>
            <Textarea
                id={id}
                rows={3}
                required
                maxLength={maxLength}
                placeholder={placeholder}
                disabled={processing}
                value={data.body}
                onChange={(event) =>
                    setData((current) => ({
                        ...current,
                        body: event.target.value,
                    }))
                }
                className="min-h-24"
                {...fieldErrorProps(id, error)}
            />
            {error !== undefined && <FieldError id={id}>{error}</FieldError>}
            <div className="flex flex-wrap items-center justify-between gap-3">
                {allowInternal ? (
                    <label className="flex min-h-8 items-center gap-2 text-sm pointer-coarse:min-h-11">
                        <Switch
                            aria-label="Internal note (the client does not see it)"
                            checked={data.internal}
                            disabled={processing}
                            onCheckedChange={(checked) =>
                                setData((current) => ({
                                    ...current,
                                    internal: checked,
                                }))
                            }
                        />
                        Internal note (the client does not see it)
                    </label>
                ) : (
                    <span />
                )}
                <Button type="submit" disabled={mutation.pending}>
                    <SendIcon aria-hidden="true" />
                    {internal ? 'Add internal note' : 'Send'}
                </Button>
            </div>
        </form>
    );
}
