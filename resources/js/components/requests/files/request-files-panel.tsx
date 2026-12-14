import { ChevronRightIcon, FileIcon, FolderIcon } from 'lucide-react';
import { useId, useMemo, useState } from 'react';
import {
    buildFileTree,
    fileCountLabel,
    formatFileBytes,
} from '@/components/requests/files/file-tree';
import type { FileTreeFolder } from '@/components/requests/files/file-tree';
import { RequestFileViewer } from '@/components/requests/files/request-file-viewer';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import type {
    RequestFileItem,
    RequestFilesPanelProps,
} from '@/types/request-files';

/**
 * The Files card of a request: every file the viewer may see, grouped into
 * the folders their paths name, with sizes. Opening a file fetches a signed
 * URL just in time (see RequestFileViewer); nothing on the page is a link that
 * could expire while it sits there. Renders nothing while request files are
 * off (`panel` is null).
 */
export function RequestFilesPanel({
    panel,
    navigate,
}: {
    panel: RequestFilesPanelProps | null;
    /** Where a download goes; defaults to the browser's location. */
    navigate?: (url: string) => void;
}) {
    const headingId = useId();
    const files = panel?.files;
    const tree = useMemo(() => buildFileTree(files ?? []), [files]);
    const [opened, setOpened] = useState<RequestFileItem | null>(null);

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
