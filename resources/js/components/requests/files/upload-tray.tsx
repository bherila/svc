import { ChevronDownIcon, ChevronUpIcon } from 'lucide-react';
import { useId, useState } from 'react';
import {
    fileCountLabel,
    formatFileBytes,
} from '@/components/requests/files/file-tree';
import { UploadList } from '@/components/requests/files/upload-list';
import { isActive, percentOf } from '@/components/requests/files/upload-plan';
import { requestUploads } from '@/components/requests/files/upload-store';
import type { UploadView } from '@/components/requests/files/upload-store';
import {
    useUploadLeaveGuard,
    useUploads,
} from '@/components/requests/files/use-uploads';
import { Button } from '@/components/ui/button';

/** Where the uploads stand, in one line a screen reader hears as it changes. */
export function uploadSummary(uploads: readonly UploadView[]): string {
    const active = uploads.filter((upload) => isActive(upload.state));
    const failed = uploads.filter((upload) => upload.state === 'failed');
    const paused = uploads.filter((upload) => upload.state === 'paused');
    const done = uploads.filter((upload) => upload.state === 'done');
    const parts: string[] = [];

    if (active.length > 0) {
        const bytes = active.reduce((sum, upload) => sum + upload.bytes, 0);
        const loaded = active.reduce((sum, upload) => sum + upload.loaded, 0);
        parts.push(
            `Uploading ${fileCountLabel(active.length)} (${percentOf(loaded, bytes)}% of ${formatFileBytes(bytes)})`,
        );
    }

    if (paused.length > 0) {
        parts.push(`${paused.length.toLocaleString('en-US')} paused`);
    }

    if (failed.length > 0) {
        parts.push(`${failed.length.toLocaleString('en-US')} failed`);
    }

    if (done.length > 0) {
        parts.push(`${done.length.toLocaleString('en-US')} uploaded`);
    }

    return parts.length === 0 ? 'Uploads canceled' : parts.join(' · ');
}

/**
 * A compact card at the bottom of request pages showing every file going up,
 * across requests, for as long as the browser stays in SVC: the uploader
 * lives at module level, so moving between pages does not stop it. Asks
 * before the tab is closed while anything is still going. Renders nothing
 * when there are no uploads.
 */
export function UploadTray() {
    const uploads = useUploads();
    const [expanded, setExpanded] = useState(true);
    const headingId = useId();
    const listId = useId();
    useUploadLeaveGuard();

    if (uploads.length === 0) {
        return null;
    }

    const engine = requestUploads();
    const anyPausable = uploads.some((upload) => upload.canPause);
    const anyPaused = uploads.some((upload) => upload.canResume);
    const anyRetry = uploads.some((upload) => upload.canRetry);
    const anyFinished = uploads.some(
        (upload) => upload.state === 'done' || upload.state === 'canceled',
    );

    return (
        <section
            aria-labelledby={headingId}
            className="fixed inset-x-2 bottom-2 z-40 grid max-h-[min(28rem,70vh)] min-w-0 grid-cols-1 grid-rows-[auto_minmax(0,1fr)] rounded-xl border bg-popover text-popover-foreground shadow-lg sm:inset-x-auto sm:end-4 sm:bottom-4 sm:w-96"
        >
            <div className="grid min-w-0 grid-cols-1 gap-2 p-3">
                <div className="flex min-w-0 items-start gap-2">
                    <div className="grid min-w-0 flex-1 grid-cols-1">
                        <h2 id={headingId} className="text-sm font-medium">
                            Uploads
                        </h2>
                        <p
                            role="status"
                            className="min-w-0 text-xs text-muted-foreground"
                        >
                            {uploadSummary(uploads)}
                        </p>
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        aria-expanded={expanded}
                        aria-controls={listId}
                        aria-label={expanded ? 'Hide uploads' : 'Show uploads'}
                        onClick={() => setExpanded((open) => !open)}
                    >
                        {expanded ? (
                            <ChevronDownIcon aria-hidden="true" />
                        ) : (
                            <ChevronUpIcon aria-hidden="true" />
                        )}
                    </Button>
                </div>
                {(anyPausable || anyPaused || anyRetry || anyFinished) && (
                    <div className="flex min-w-0 flex-wrap gap-1">
                        {anyPausable && (
                            <Button
                                type="button"
                                variant="outline"
                                size="xs"
                                onClick={() => engine.pauseAll()}
                            >
                                Pause all
                            </Button>
                        )}
                        {anyPaused && (
                            <Button
                                type="button"
                                variant="outline"
                                size="xs"
                                onClick={() => engine.resumeAll()}
                            >
                                Resume all
                            </Button>
                        )}
                        {anyRetry && (
                            <Button
                                type="button"
                                variant="outline"
                                size="xs"
                                onClick={() => engine.retryFailed()}
                            >
                                Retry failed
                            </Button>
                        )}
                        {anyFinished && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="xs"
                                onClick={() => engine.clearFinished()}
                            >
                                Clear finished
                            </Button>
                        )}
                    </div>
                )}
            </div>
            {expanded && (
                <div
                    id={listId}
                    role="region"
                    tabIndex={0}
                    aria-label="Files being uploaded"
                    className="min-h-0 min-w-0 overflow-y-auto border-t p-3 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <UploadList uploads={uploads} showRequest />
                </div>
            )}
        </section>
    );
}
