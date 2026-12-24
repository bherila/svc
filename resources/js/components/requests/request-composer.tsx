import { PaperclipIcon, SendIcon } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { FieldError, fieldErrorProps } from '@/components/form-field';
import { AttachmentPicker } from '@/components/requests/files/attachment-picker';
import { postWithMeta } from '@/components/requests/files/post-with-meta';
import { rootNameOf } from '@/components/requests/files/upload-plan';
import type { PickedFile } from '@/components/requests/files/upload-plan';
import { requestUploads } from '@/components/requests/files/upload-store';
import type { UploadTarget } from '@/components/requests/files/upload-store';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { useUnknownWriteGuard } from '@/hooks/use-unknown-write-guard';
import { newIdempotencyKey } from '@/lib/api';
import { refreshPageProps } from '@/lib/refresh-page-props';
import { cn } from '@/lib/utils';
import { useRequestMutation } from './use-request-mutation';

/** A reply with files, sent and not yet confirmed: replayed with its key. */
type AttachedReply = { body: object; key: string; files: PickedFile[] };

/** The comment id a reply's answer carries in `meta.comment.id`. */
function commentIdOf(meta: Record<string, unknown>): string | null {
    const comment = meta.comment;

    if (typeof comment !== 'object' || comment === null) {
        return null;
    }

    const id = (comment as { id?: unknown }).id;

    return typeof id === 'string' && id !== '' ? id : null;
}

/**
 * The reply box under a request's conversation.
 *
 * `internal` is offered only when the server says this viewer may write
 * internal notes, and is not sent at all otherwise: a client's side of the
 * request takes a body and nothing else.
 *
 * With `upload` (this viewer may add files to the request) a reply can carry
 * files: the comment is posted first, then its files are declared against it
 * and go up in the background, appearing under it as they finish.
 */
export function RequestComposer({
    url,
    placeholder,
    maxLength,
    allowInternal = false,
    upload = null,
}: {
    url: string;
    placeholder: string;
    maxLength: number;
    allowInternal?: boolean;
    upload?: UploadTarget | null;
}) {
    const id = useId();
    const [data, setData] = useState({ body: '', internal: false });
    const [files, setFiles] = useState<PickedFile[]>([]);
    const [attaching, setAttaching] = useState(false);
    const mutation = useRequestMutation();
    const pendingReply = useRef<AttachedReply | null>(null);
    const [sending, setSending] = useState(false);
    const [replyUncertain, setReplyUncertain] = useState(false);
    const [replyErrors, setReplyErrors] = useState<Record<string, string>>({});
    const [replyFailure, setReplyFailure] = useState<string | null>(null);

    useUnknownWriteGuard(
        () => pendingReply.current !== null,
        () =>
            setReplyFailure(
                'Check the original reply before leaving this page.',
            ),
    );

    const error =
        replyErrors.body ??
        replyFailure ??
        mutation.errors.body ??
        mutation.failure ??
        undefined;
    const internal = allowInternal && data.internal;
    const processing = mutation.locked || sending || replyUncertain;
    const withFiles = upload !== null && files.length > 0;

    async function sendWithFiles(target: UploadTarget, body: object) {
        // A reply whose answer was lost is sent again as it was, with its key.
        pendingReply.current ??= {
            body: structuredClone(body),
            key: newIdempotencyKey(),
            files,
        };
        const reply = pendingReply.current;
        setSending(true);
        setReplyErrors({});
        setReplyFailure(null);

        try {
            const result = await postWithMeta(url, reply.body, reply.key);

            if (!result.ok) {
                const uncertain =
                    result.status === 0 ||
                    result.status === 408 ||
                    result.status >= 500 ||
                    // Too many calls says nothing about an earlier send whose answer was lost.
                    (replyUncertain && result.status === 429);
                setReplyFailure(result.message);
                setReplyErrors(
                    Object.fromEntries(
                        Object.entries(result.errors).map(
                            ([field, messages]) => [field, messages[0] ?? ''],
                        ),
                    ),
                );
                setReplyUncertain(uncertain);

                if (!uncertain) {
                    pendingReply.current = null;
                }

                return;
            }

            pendingReply.current = null;
            setReplyUncertain(false);
            const commentId = commentIdOf(result.meta);

            if (commentId === null) {
                setReplyFailure(
                    'The reply was sent, but its files could not be attached. Add them from the Files card.',
                );
            } else {
                requestUploads().add(target, reply.files, {
                    commentId,
                    rootName: rootNameOf(
                        reply.files.map((entry) => entry.relativePath),
                    ),
                });
            }

            setData((current) => ({ ...current, body: '' }));
            setFiles([]);
            setAttaching(false);
            await refreshPageProps().catch(() => undefined);
        } finally {
            setSending(false);
        }
    }

    return (
        <form
            aria-label="Reply"
            className={cn(
                'grid min-w-0 grid-cols-1 gap-3 rounded-xl p-3 ring-1 ring-border',
                internal && 'bg-amber-500/10 ring-amber-500',
            )}
            onSubmit={(event) => {
                event.preventDefault();
                const body = allowInternal
                    ? { body: data.body, internal: data.internal }
                    : { body: data.body };

                if (
                    upload !== null &&
                    (withFiles || pendingReply.current !== null)
                ) {
                    void sendWithFiles(upload, body);

                    return;
                }

                void mutation.run('POST', url, body, {
                    done: () =>
                        setData((current) => ({ ...current, body: '' })),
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
            {upload !== null && attaching && (
                <AttachmentPicker
                    label="Attached"
                    maxFileBytes={upload.limits.max_file_bytes}
                    value={files}
                    onChange={setFiles}
                    disabled={processing}
                />
            )}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex min-w-0 flex-wrap items-center gap-3">
                    {allowInternal && (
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
                    )}
                    {upload !== null && !attaching && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            disabled={processing}
                            onClick={() => setAttaching(true)}
                        >
                            <PaperclipIcon aria-hidden="true" />
                            Attach files
                        </Button>
                    )}
                </div>
                <Button type="submit" disabled={mutation.pending || sending}>
                    <SendIcon aria-hidden="true" />
                    {internal ? 'Add internal note' : 'Send'}
                </Button>
            </div>
        </form>
    );
}
