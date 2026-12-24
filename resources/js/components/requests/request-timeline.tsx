import { CircleDotIcon, LockIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { Badge } from '@/components/ui/badge';
import { formatTimestamp } from '@/lib/datetime';
import { cn } from '@/lib/utils';
import type { RequestTimelineItem } from '@/types/requests';

function initials(name: string): string {
    const letters = name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((word) => word.charAt(0).toUpperCase())
        .join('');

    return letters === '' ? '?' : letters;
}

function Avatar({
    name,
    side,
}: {
    name: string;
    side: 'client' | 'workspace';
}) {
    return (
        <span
            aria-hidden="true"
            className={cn(
                'flex size-8 shrink-0 items-center justify-center rounded-full text-xs font-medium',
                side === 'workspace'
                    ? 'bg-primary text-primary-foreground'
                    : 'bg-muted text-foreground',
            )}
        >
            {initials(name)}
        </span>
    );
}

/** A message: the request's own description, or a comment on it. */
function Message({
    authorName,
    side,
    sideLabel,
    body,
    createdAt,
    internal,
    attachments = null,
}: {
    authorName: string;
    side: 'client' | 'workspace';
    sideLabel: string;
    body: string;
    createdAt: string;
    internal: boolean;
    attachments?: ReactNode;
}) {
    return (
        <article
            data-internal={internal ? 'true' : undefined}
            className={cn(
                'flex min-w-0 gap-3 border-t border-border py-4',
                internal &&
                    'border-l-2 border-l-amber-500 bg-amber-500/10 ps-3 pe-3',
            )}
        >
            <Avatar name={authorName} side={side} />
            <div className="grid min-w-0 flex-1 grid-cols-1 gap-2">
                <p className="flex min-w-0 flex-wrap items-center gap-x-1.5 gap-y-1 text-sm">
                    <span className="font-medium wrap-anywhere">
                        {authorName}
                    </span>
                    <span className="wrap-anywhere text-muted-foreground">
                        · {sideLabel} · {formatTimestamp(createdAt)}
                    </span>
                    {internal && (
                        <Badge variant="outline" className="gap-1">
                            <LockIcon aria-hidden="true" />
                            Internal note
                        </Badge>
                    )}
                </p>
                <p className="min-w-0 text-[15px] leading-relaxed wrap-anywhere whitespace-pre-wrap">
                    {body}
                </p>
                {attachments}
                {internal && (
                    <p className="text-xs text-muted-foreground">
                        Only your team sees this; the client does not.
                    </p>
                )}
            </div>
        </article>
    );
}

/**
 * The conversation on a request: what was asked, every comment the viewer may
 * read, and one line for each thing that happened to it.
 *
 * Internal notes reach this only in the operator's payload; they are marked so
 * nobody mistakes one for something the client has seen.
 */
export function RequestTimeline({
    opening,
    items,
    sideLabels,
    renderAttachments,
}: {
    /**
     * The request's own description, shown as its first message. Who logged it
     * may be either side, and the payload does not say which, so it is labelled
     * by what it is rather than by a side.
     */
    opening: {
        author_name: string;
        body: string;
        created_at: string;
    };
    items: RequestTimelineItem[];
    /** What to call each side to this viewer, e.g. the client's company and the workspace. */
    sideLabels: { client: string; workspace: string };
    /** What to show under a comment for its attached files, if anything. */
    renderAttachments?: (item: RequestTimelineItem) => ReactNode;
}) {
    return (
        <div className="grid min-w-0 grid-cols-1">
            <Message
                authorName={opening.author_name}
                side="client"
                sideLabel="opened this request"
                body={opening.body}
                createdAt={opening.created_at}
                internal={false}
            />
            {items.map((item) =>
                item.type === 'comment' ? (
                    <Message
                        key={item.id}
                        authorName={item.author_name}
                        side={item.author_side}
                        sideLabel={
                            item.author_workspace_name ??
                            sideLabels[item.author_side]
                        }
                        body={item.body ?? ''}
                        createdAt={item.created_at}
                        internal={item.internal}
                        attachments={renderAttachments?.(item)}
                    />
                ) : (
                    <p
                        key={item.id}
                        data-internal={item.internal ? 'true' : undefined}
                        className="flex min-w-0 items-start gap-2.5 border-t border-border py-3 text-sm text-muted-foreground"
                    >
                        <CircleDotIcon
                            aria-hidden="true"
                            className="mt-0.5 size-4 shrink-0"
                        />
                        <span className="min-w-0 wrap-anywhere">
                            {item.summary ?? item.body}
                            {' · '}
                            {formatTimestamp(item.created_at)}
                            {item.internal && ' · Internal'}
                        </span>
                    </p>
                ),
            )}
        </div>
    );
}
