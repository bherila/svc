import { PaperclipIcon } from 'lucide-react';
import { useState } from 'react';
import { formatFileBytes } from '@/components/requests/files/file-tree';
import { RequestFileViewer } from '@/components/requests/files/request-file-viewer';
import type { RequestFileItem } from '@/types/request-files';

/**
 * The files attached to one comment, under its text. Each opens in the same
 * viewer as the Files card, which asks for a signed URL only when opened.
 */
export function CommentAttachments({
    files,
    downloadUrlsUrl,
    navigate,
}: {
    files: RequestFileItem[];
    downloadUrlsUrl: string;
    navigate?: (url: string) => void;
}) {
    const [opened, setOpened] = useState<RequestFileItem | null>(null);

    if (files.length === 0) {
        return null;
    }

    return (
        <>
            <ul
                aria-label="Attached files"
                className="grid min-w-0 grid-cols-1 gap-0.5"
            >
                {files.map((file) => (
                    <li key={file.id} className="min-w-0">
                        <button
                            type="button"
                            onClick={() => setOpened(file)}
                            className="flex w-full min-w-0 items-baseline gap-2 rounded-md px-1.5 py-1 text-start text-sm hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            <PaperclipIcon
                                aria-hidden="true"
                                className="size-4 shrink-0 self-center text-muted-foreground"
                            />
                            <span className="min-w-0 flex-1 wrap-anywhere">
                                {file.relative_path}
                            </span>
                            <span className="shrink-0 text-muted-foreground tabular-nums">
                                {formatFileBytes(file.bytes)}
                            </span>
                        </button>
                    </li>
                ))}
            </ul>
            <RequestFileViewer
                file={opened}
                downloadUrlsUrl={downloadUrlsUrl}
                open={opened !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setOpened(null);
                    }
                }}
                navigate={navigate}
            />
        </>
    );
}
