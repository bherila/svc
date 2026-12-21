import { ChevronRightIcon, FileIcon, FolderIcon } from 'lucide-react';
import { useId, useMemo, useState } from 'react';
import { FileChooser } from '@/components/requests/files/file-chooser';
import {
    buildFileTree,
    fileCountLabel,
    formatFileBytes,
} from '@/components/requests/files/file-tree';
import type { FileTreeFolder } from '@/components/requests/files/file-tree';
import { InterruptedUploads } from '@/components/requests/files/interrupted-uploads';
import { RequestFileViewer } from '@/components/requests/files/request-file-viewer';
import {
    checkSelection,
    rootNameOf,
} from '@/components/requests/files/upload-plan';
import { requestUploads } from '@/components/requests/files/upload-store';
import {
    useUploadTarget,
    useUploadTargetOf,
} from '@/components/requests/files/use-uploads';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import type {
    InterruptedUploadsProps,
    RequestFileItem,
    RequestFilesPanelProps,
} from '@/types/request-files';

/**
 * The Files card of a request: every file the viewer may see, grouped into
 * the folders their paths name, with sizes. Opening a file fetches a signed
 * URL just in time (see RequestFileViewer); nothing on the page is a link that
 * could expire while it sits there. Renders nothing while request files are
 * off (`panel` is null).
 *
 * When the server says this viewer may add files (`panel.upload`), the card
 * offers them a chooser; the files go up in the background (upload-store.ts)
 * and the tray shows them. The panel also tells the uploader where this
 * request's files go, so files chosen before the request existed start here.
 * Uploads of the viewer's own that a reload or a closed tab cut off are offered
 * again above the chooser (InterruptedUploads).
 */
export function RequestFilesPanel({
    panel,
    interrupted = null,
    requestId,
    requestLabel,
    navigate,
}: {
    panel: RequestFilesPanelProps | null;
    /** The viewer's own unfinished uploads to this request. */
    interrupted?: InterruptedUploadsProps | null;
    /** The request's public id, as the uploader knows it. */
    requestId: string;
    /** What the upload tray calls the request, e.g. its reference. */
    requestLabel: string;
    /** Where a download goes; defaults to the browser's location. */
    navigate?: (url: string) => void;
}) {
    const headingId = useId();
    const files = panel?.files;
    const tree = useMemo(() => buildFileTree(files ?? []), [files]);
    const [opened, setOpened] = useState<RequestFileItem | null>(null);
    const [refused, setRefused] = useState<
        { relativePath: string; reason: string }[]
    >([]);
    const target = useUploadTargetOf(requestId, requestLabel, panel?.upload);
    useUploadTarget(requestId, target);

    if (panel === null) {
        return null;
    }

    return (
        <Card aria-labelledby={headingId}>
            <CardHeader>
                <div className="flex min-w-0 flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                    <CardTitle id={headingId}>Files</CardTitle>
                    {panel.file_count > 0 && (
                        <span className="text-sm text-muted-foreground tabular-nums">
                            {fileCountLabel(panel.file_count)} ·{' '}
                            {formatFileBytes(panel.total_bytes)}
                        </span>
                    )}
                </div>
            </CardHeader>
            <CardContent className="grid grid-cols-1 gap-2">
                {target !== null && (
                    <InterruptedUploads
                        target={target}
                        interrupted={interrupted}
                    />
                )}
                {target !== null && (
                    <FileChooser
                        hint="Add files: drop them or a folder here, or"
                        onPick={(picked) => {
                            const check = checkSelection(
                                picked,
                                target.limits.max_file_bytes,
                            );
                            setRefused(check.refused);

                            if (check.accepted.length > 0) {
                                requestUploads().add(target, check.accepted, {
                                    rootName: rootNameOf(
                                        check.accepted.map(
                                            (entry) => entry.relativePath,
                                        ),
                                    ),
                                });
                            }
                        }}
                    />
                )}
                {refused.length > 0 && (
                    <p
                        role="status"
                        className="min-w-0 text-sm wrap-anywhere text-destructive"
                    >
                        {fileCountLabel(refused.length)} left out:{' '}
                        {refused
                            .slice(0, 3)
                            .map(
                                (entry) =>
                                    `${entry.relativePath} (${entry.reason})`,
                            )
                            .join(', ')}
                        {refused.length > 3 ? ', …' : ''}
                    </p>
                )}
                {panel.file_count === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No files yet.
                    </p>
                ) : (
                    <FolderContents
                        folder={tree}
                        depth={0}
                        onOpen={setOpened}
                    />
                )}
                {panel.unlisted_count > 0 && (
                    <p className="text-sm text-muted-foreground">
                        {fileCountLabel(panel.unlisted_count)} more are not
                        listed here. An agent connected to SVC can download
                        every file of this request.
                    </p>
                )}
                {panel.file_count > 0 && (
                    <p className="text-xs leading-normal text-muted-foreground">
                        Downloads come straight from storage through links that
                        expire after {panel.url_minutes} minutes.
                    </p>
                )}
            </CardContent>
            <RequestFileViewer
                file={opened}
                downloadUrlsUrl={panel.download_urls_url}
                open={opened !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setOpened(null);
                    }
                }}
                navigate={navigate}
            />
        </Card>
    );
}

function FolderContents({
    folder,
    depth,
    onOpen,
}: {
    folder: FileTreeFolder;
    depth: number;
    onOpen: (file: RequestFileItem) => void;
}) {
    return (
        <ul
            className={
                depth === 0
                    ? 'grid grid-cols-1 gap-0.5'
                    : 'ms-2 grid grid-cols-1 gap-0.5 border-s ps-3'
            }
        >
            {folder.folders.map((child) => (
                <FolderRow
                    key={child.path}
                    folder={child}
                    depth={depth}
                    onOpen={onOpen}
                />
            ))}
            {folder.files.map((file) => (
                <li key={file.id} className="min-w-0">
                    <button
                        type="button"
                        onClick={() => onOpen(file)}
                        className="flex w-full min-w-0 items-baseline gap-2 rounded-md px-1.5 py-1 text-start hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <FileIcon
                            aria-hidden="true"
                            className="size-4 shrink-0 self-center text-muted-foreground"
                        />
                        <span className="min-w-0 flex-1 wrap-anywhere">
                            {file.name}
                        </span>
                        <span className="shrink-0 text-sm text-muted-foreground tabular-nums">
                            {formatFileBytes(file.bytes)}
                        </span>
                    </button>
                </li>
            ))}
        </ul>
    );
}

function FolderRow({
    folder,
    depth,
    onOpen,
}: {
    folder: FileTreeFolder;
    depth: number;
    onOpen: (file: RequestFileItem) => void;
}) {
    const [expanded, setExpanded] = useState(false);

    return (
        <li className="grid min-w-0 grid-cols-1">
            <button
                type="button"
                aria-expanded={expanded}
                onClick={() => setExpanded((open) => !open)}
                className="flex w-full min-w-0 items-baseline gap-2 rounded-md px-1.5 py-1 text-start font-medium hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            >
                <ChevronRightIcon
                    aria-hidden="true"
                    className={`size-4 shrink-0 self-center text-muted-foreground transition-transform ${expanded ? 'rotate-90' : ''}`}
                />
                <FolderIcon
                    aria-hidden="true"
                    className="size-4 shrink-0 self-center text-muted-foreground"
                />
                <span className="min-w-0 flex-1 wrap-anywhere">
                    {folder.name}/
                </span>
                <span className="shrink-0 text-sm font-normal text-muted-foreground tabular-nums">
                    {folder.fileCount.toLocaleString('en-US')} ·{' '}
                    {formatFileBytes(folder.bytes)}
                </span>
            </button>
            {expanded && (
                <div className="grid min-w-0 grid-cols-1">
                    <FolderContents
                        folder={folder}
                        depth={depth + 1}
                        onOpen={onOpen}
                    />
                </div>
            )}
        </li>
    );
}
