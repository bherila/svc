import { ChevronRightIcon } from 'lucide-react';
import { useId, useMemo, useRef, useState } from 'react';
import { FileChooser } from '@/components/requests/files/file-chooser';
import {
    fileCountLabel,
    formatFileBytes,
} from '@/components/requests/files/file-tree';
import { matchInterrupted } from '@/components/requests/files/resume-plan';
import type { ResumeMatch } from '@/components/requests/files/resume-plan';
import { requestUploads } from '@/components/requests/files/upload-store';
import type { UploadTarget } from '@/components/requests/files/upload-store';
import { useInterruptedUploads } from '@/components/requests/files/use-uploads';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { formatTimestamp } from '@/lib/datetime';
import type {
    InterruptedUpload,
    InterruptedUploadsProps,
} from '@/types/request-files';

/** One declaration's unfinished files, as they were picked together. */
interface InterruptedBatch {
    id: string;
    label: string;
    bytes: number;
    uploads: InterruptedUpload[];
}

function batchesOf(uploads: readonly InterruptedUpload[]): InterruptedBatch[] {
    const batches = new Map<string, InterruptedBatch>();

    for (const upload of uploads) {
        const batch = batches.get(upload.batch_id) ?? {
            id: upload.batch_id,
            label: '',
            bytes: 0,
            uploads: [],
        };
        batch.uploads.push(upload);
        batch.bytes += upload.bytes;
        batch.label =
            upload.root_name === null
                ? fileCountLabel(batch.uploads.length)
                : `${upload.root_name}/`;
        batches.set(upload.batch_id, batch);
    }

    return [...batches.values()];
}

/**
 * The viewer's own uploads that a reload or a closed tab cut off, each to be
 * resumed by choosing its file again, or discarded. A browser does not let a
 * page keep hold of a file, so the person points at it once more; the
 * uploader checks that it is the same one before sending what is missing
 * (upload-store.ts). Choosing a folder resumes every file in it at once.
 * Renders nothing when there is nothing to resume and nothing to say.
 */
export function InterruptedUploads({
    target,
    interrupted,
}: {
    target: UploadTarget;
    interrupted: InterruptedUploadsProps | null;
}) {
    const headingId = useId();
    const { offered, elsewhere, notices } = useInterruptedUploads(
        target.requestId,
        interrupted,
    );
    const batches = useMemo(() => batchesOf(offered), [offered]);
    const [match, setMatch] = useState<ResumeMatch | null>(null);
    const [discarding, setDiscarding] = useState<InterruptedUpload[]>([]);
    const [asking, setAsking] = useState(false);
    const input = useRef<HTMLInputElement>(null);
    const choosing = useRef<InterruptedUpload | null>(null);
    const engine = requestUploads();

    if (offered.length === 0 && elsewhere.length === 0) {
        return notices.length === 0 ? null : <Notices notices={notices} />;
    }

    const askToDiscard = (uploads: InterruptedUpload[]) => {
        setDiscarding(uploads);
        setAsking(true);
    };
    const choose = (upload: InterruptedUpload) => {
        choosing.current = upload;
        input.current?.click();
    };

    return (
        <section
            aria-labelledby={headingId}
            className="grid min-w-0 grid-cols-1 gap-3 rounded-lg border p-3"
        >
            <div className="grid min-w-0 grid-cols-1 gap-1">
                <h3 id={headingId} className="text-sm font-medium">
                    Unfinished uploads
                </h3>
                {offered.length > 0 && (
                    <p className="text-sm text-muted-foreground">
                        These stopped before they finished, as when the page is
                        reloaded. Choose the same files again to carry on. Leave
                        any that may still be uploading from another window,
                        another device or an agent.
                    </p>
                )}
            </div>
            <Notices
                notices={[
                    ...notices,
                    ...(match?.refused ?? []).map((entry) => ({
                        uploadId: entry.relativePath,
                        relativePath: entry.relativePath,
                        message: entry.reason,
                    })),
                ]}
            />
            {match !== null && match.unmatched > 0 && (
                <p role="status" className="text-sm text-muted-foreground">
                    {fileCountLabel(match.unmatched)} left out: not among the
                    unfinished uploads. Use “Choose files” below to add new
                    files.
                </p>
            )}
            {offered.length > 0 && (
                <FileChooser
                    hint="Drop the same files or folder here, or"
                    filesLabel="Choose files again"
                    folderLabel="Choose a folder again"
                    testId="resume"
                    onPick={(picked) => {
                        const found = matchInterrupted(offered, picked);
                        setMatch(found);
                        void engine.resumeInterrupted(target, found.matched);
                    }}
                />
            )}
            <input
                ref={input}
                type="file"
                hidden
                data-testid="resume-one"
                onChange={(event) => {
                    const file = event.currentTarget.files?.[0];
                    const upload = choosing.current;
                    // Choosing the same file again must fire change again.
                    event.currentTarget.value = '';

                    if (file !== undefined && upload !== null) {
                        setMatch(null);
                        void engine.resumeInterrupted(target, [
                            { upload, file },
                        ]);
                    }
                }}
            />
            <ul className="grid min-w-0 grid-cols-1 gap-2">
                {batches.map((batch) =>
                    batch.uploads.length === 1 ? (
                        <InterruptedRow
                            key={batch.id}
                            upload={batch.uploads[0]}
                            onResume={choose}
                            onDiscard={askToDiscard}
                        />
                    ) : (
                        <BatchRow
                            key={batch.id}
                            batch={batch}
                            onResume={choose}
                            onDiscard={askToDiscard}
                        />
                    ),
                )}
                {elsewhere.map((upload) => (
                    <li
                        key={upload.id}
                        className="grid min-w-0 grid-cols-1 gap-0.5"
                    >
                        <span className="min-w-0 text-sm wrap-anywhere">
                            {upload.relative_path}
                        </span>
                        <span className="text-xs text-muted-foreground">
                            Uploading in another tab
                        </span>
                    </li>
                ))}
            </ul>
            {(interrupted?.unlisted_count ?? 0) > 0 && (
                <p className="text-xs text-muted-foreground">
                    {fileCountLabel(interrupted?.unlisted_count ?? 0)} more will
                    be listed once these are done.
                </p>
            )}
            <AlertDialog open={asking} onOpenChange={setAsking}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {discarding.length === 1
                                ? 'Discard this upload?'
                                : `Discard ${fileCountLabel(discarding.length)}?`}
                        </AlertDialogTitle>
                        <AlertDialogDescription className="wrap-anywhere">
                            {discarding.length === 1
                                ? `What was already sent of ${discarding[0].name} is removed.`
                                : 'What was already sent of them is removed.'}{' '}
                            Your own copy is not touched.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>Keep</AlertDialogCancel>
                        <AlertDialogAction
                            type="button"
                            variant="destructive"
                            onClick={() => {
                                engine.discard(target, discarding);
                                setMatch(null);
                                setAsking(false);
                            }}
                        >
                            Discard
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </section>
    );
}

/** The most refusals spelled out; the rest are counted. */
const NOTICES_SHOWN = 5;

function Notices({
    notices,
}: {
    notices: readonly {
        uploadId: string;
        relativePath: string;
        message: string;
    }[];
}) {
    if (notices.length === 0) {
        return null;
    }

    return (
        <div role="status" className="grid min-w-0 grid-cols-1 gap-1 text-sm">
            {notices.slice(0, NOTICES_SHOWN).map((notice) => (
                <p
                    key={notice.uploadId}
                    className="min-w-0 wrap-anywhere text-destructive"
                >
                    {notice.relativePath}: {notice.message}
                </p>
            ))}
            {notices.length > NOTICES_SHOWN && (
                <p className="text-destructive">
                    And {fileCountLabel(notices.length - NOTICES_SHOWN)} more.
                </p>
            )}
        </div>
    );
}

function BatchRow({
    batch,
    onResume,
    onDiscard,
}: {
    batch: InterruptedBatch;
    onResume: (upload: InterruptedUpload) => void;
    onDiscard: (uploads: InterruptedUpload[]) => void;
}) {
    const [expanded, setExpanded] = useState(false);

    return (
        <li className="grid min-w-0 grid-cols-1 gap-2">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                <button
                    type="button"
                    aria-expanded={expanded}
                    onClick={() => setExpanded((open) => !open)}
                    className="flex min-w-0 flex-1 basis-40 items-start gap-1.5 rounded-md text-start hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                >
                    <ChevronRightIcon
                        aria-hidden="true"
                        className={`mt-0.5 size-4 shrink-0 text-muted-foreground transition-transform ${expanded ? 'rotate-90' : ''}`}
                    />
                    <span className="grid min-w-0 flex-1 grid-cols-1 gap-0.5">
                        <span className="min-w-0 text-sm font-medium wrap-anywhere">
                            {batch.label}
                        </span>
                        <span className="text-xs text-muted-foreground tabular-nums">
                            {fileCountLabel(batch.uploads.length)} ·{' '}
                            {formatFileBytes(batch.bytes)}
                        </span>
                    </span>
                </button>
                <Button
                    type="button"
                    variant="ghost"
                    size="xs"
                    aria-label={`Discard all of ${batch.label}`}
                    onClick={() => onDiscard(batch.uploads)}
                >
                    Discard all
                </Button>
            </div>
            {expanded && (
                <ul className="ms-2 grid max-h-80 min-w-0 grid-cols-1 gap-2 overflow-y-auto border-s ps-3">
                    {batch.uploads.map((upload) => (
                        <InterruptedRow
                            key={upload.id}
                            upload={upload}
                            onResume={onResume}
                            onDiscard={onDiscard}
                        />
                    ))}
                </ul>
            )}
        </li>
    );
}

function InterruptedRow({
    upload,
    onResume,
    onDiscard,
}: {
    upload: InterruptedUpload;
    onResume: (upload: InterruptedUpload) => void;
    onDiscard: (uploads: InterruptedUpload[]) => void;
}) {
    return (
        <li
            className="flex min-w-0 flex-wrap items-center justify-between gap-2"
            data-interrupted-upload={upload.id}
        >
            <div className="grid min-w-0 flex-1 basis-40 grid-cols-1 gap-0.5">
                <span className="min-w-0 text-sm wrap-anywhere">
                    {upload.relative_path}
                </span>
                <span className="text-xs text-muted-foreground">
                    <span className="tabular-nums">
                        {formatFileBytes(upload.bytes)}
                    </span>
                    {upload.in_parts
                        ? ' · carries on from what was sent'
                        : ' · sent again from the start'}
                    {upload.resumable_until !== null &&
                        ` · until ${formatTimestamp(upload.resumable_until)}`}
                </span>
            </div>
            <div className="flex shrink-0 items-center gap-1">
                <Button
                    type="button"
                    variant="outline"
                    size="xs"
                    aria-label={`Resume ${upload.relative_path}`}
                    onClick={() => onResume(upload)}
                >
                    Resume
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="xs"
                    aria-label={`Discard ${upload.relative_path}`}
                    onClick={() => onDiscard([upload])}
                >
                    Discard
                </Button>
            </div>
        </li>
    );
}
