import { PauseIcon, PlayIcon, RotateCwIcon, XIcon } from 'lucide-react';
import { formatFileBytes } from '@/components/requests/files/file-tree';
import { uploadStateLabel } from '@/components/requests/files/upload-plan';
import { requestUploads } from '@/components/requests/files/upload-store';
import type { UploadView } from '@/components/requests/files/upload-store';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

/**
 * One row per file going up: its path, size, where it stands and, while that
 * can change, a progress bar and the controls that apply (pause, resume,
 * retry, cancel).
 */
export function UploadList({
    uploads,
    showRequest = false,
}: {
    uploads: UploadView[];
    /** Name the request each file goes to (the tray spans every request). */
    showRequest?: boolean;
}) {
    return (
        <ul className="grid min-w-0 grid-cols-1 gap-2">
            {uploads.map((upload) => (
                <UploadRow
                    key={upload.id}
                    upload={upload}
                    showRequest={showRequest}
                />
            ))}
        </ul>
    );
}

function UploadRow({
    upload,
    showRequest,
}: {
    upload: UploadView;
    showRequest: boolean;
}) {
    const engine = requestUploads();
    const label = uploadStateLabel(upload.state, upload.percent);
    const showBar =
        upload.state === 'checking' ||
        upload.state === 'uploading' ||
        upload.state === 'paused' ||
        upload.state === 'completing';

    return (
        <li
            className="grid min-w-0 grid-cols-1 gap-1"
            data-upload-state={upload.state}
        >
            <div className="flex min-w-0 items-start gap-2">
                <div className="grid min-w-0 flex-1 grid-cols-1 gap-0.5">
                    <span className="min-w-0 text-sm wrap-anywhere">
                        {upload.relativePath}
                    </span>
                    <span className="min-w-0 text-xs text-muted-foreground">
                        {showRequest && (
                            <span className="wrap-anywhere">
                                {upload.requestLabel} ·{' '}
                            </span>
                        )}
                        <span className="tabular-nums">
                            {formatFileBytes(upload.bytes)}
                        </span>{' '}
                        ·{' '}
                        <span
                            className={cn(
                                upload.state === 'failed' && 'text-destructive',
                            )}
                        >
                            {label}
                        </span>
                    </span>
                    {upload.error !== null && (
                        <span className="min-w-0 text-xs wrap-anywhere text-destructive">
                            {upload.error}
                        </span>
                    )}
                </div>
                <div className="flex shrink-0 items-center gap-0.5">
                    {upload.canPause && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            aria-label={`Pause ${upload.relativePath}`}
                            onClick={() => engine.pause(upload.id)}
                        >
                            <PauseIcon aria-hidden="true" />
                        </Button>
                    )}
                    {upload.canResume && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            aria-label={`Resume ${upload.relativePath}`}
                            onClick={() => engine.resume(upload.id)}
                        >
                            <PlayIcon aria-hidden="true" />
                        </Button>
                    )}
                    {upload.canRetry && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            aria-label={`Retry ${upload.relativePath}`}
                            onClick={() => engine.retry(upload.id)}
                        >
                            <RotateCwIcon aria-hidden="true" />
                        </Button>
                    )}
                    {upload.canCancel && (
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon-sm"
                            aria-label={`Cancel ${upload.relativePath}`}
                            onClick={() => engine.cancel(upload.id)}
                        >
                            <XIcon aria-hidden="true" />
                        </Button>
                    )}
                </div>
            </div>
            {showBar && (
                <div
                    role="progressbar"
                    aria-label={
                        upload.state === 'checking'
                            ? `${upload.relativePath} check`
                            : `${upload.relativePath} upload`
                    }
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={upload.percent}
                    className="h-1.5 min-w-0 overflow-hidden rounded-full bg-muted"
                >
                    <div
                        className={cn(
                            'h-full rounded-full bg-primary transition-[width]',
                            upload.state === 'paused' && 'bg-muted-foreground',
                        )}
                        style={{ width: `${upload.percent}%` }}
                    />
                </div>
            )}
        </li>
    );
}
