import { useForm } from '@inertiajs/react';
import { SendIcon } from 'lucide-react';
import { useId } from 'react';
import { FieldError, fieldErrorProps } from '@/components/form-field';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';

/**
 * The reply box under a request's conversation.
 *
 * `internal` is offered only when the server says this viewer may write
 * internal notes, and is not sent at all otherwise: the portal's endpoint
 * takes a body and nothing else.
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
    const form = useForm({ body: '', internal: false as boolean });
    const error = form.errors.body;
    const internal = allowInternal && form.data.internal;

    return (
        <form
            aria-label="Reply"
            className={cn(
                'grid min-w-0 grid-cols-1 gap-3 rounded-xl p-3 ring-1 ring-border',
                internal && 'bg-amber-500/10 ring-amber-500',
            )}
            onSubmit={(event) => {
                event.preventDefault();
                form.transform((data) =>
                    allowInternal
                        ? { body: data.body, internal: data.internal }
                        : { body: data.body },
                );
                form.post(url, {
                    preserveScroll: true,
                    onSuccess: () => form.reset('body'),
                });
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
                disabled={form.processing}
                value={form.data.body}
                onChange={(event) => form.setData('body', event.target.value)}
                className="min-h-24"
                {...fieldErrorProps(id, error)}
            />
            {error !== undefined && <FieldError id={id}>{error}</FieldError>}
            <div className="flex flex-wrap items-center justify-between gap-3">
                {allowInternal ? (
                    <label className="flex min-h-8 items-center gap-2 text-sm pointer-coarse:min-h-11">
                        <Switch
                            aria-label="Internal note (the client does not see it)"
                            checked={form.data.internal}
                            disabled={form.processing}
                            onCheckedChange={(checked) =>
                                form.setData('internal', checked)
                            }
                        />
                        Internal note (the client does not see it)
                    </label>
                ) : (
                    <span />
                )}
                <Button type="submit" disabled={form.processing}>
                    <SendIcon aria-hidden="true" />
                    {internal ? 'Add internal note' : 'Send'}
                </Button>
            </div>
        </form>
    );
}
