import { DownloadIcon, ExternalLinkIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { formatFileBytes } from '@/components/requests/files/file-tree';
import { StreamingVideo } from '@/components/requests/files/streaming-video';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { apiRequest } from '@/lib/api';
import type {
    RequestFileItem,
    RequestFileSignedUrl,
} from '@/types/request-files';

/** The largest text file the viewer fetches to show; anything bigger is downloaded. */
export const TEXT_PREVIEW_MAX_BYTES = 512 * 1024;

/** The text a preview shows at most, however much a server sends. */
const TEXT_PREVIEW_MAX_CHARACTERS = TEXT_PREVIEW_MAX_BYTES;

type Disposition = RequestFileSignedUrl['disposition'];

type Preview =
    | { state: 'ready'; url: string; text: string | null }
    | { state: 'failed'; message: string };

/** Ask the server for one signed URL. URLs are minted per click and never kept. */
async function signedUrl(
    endpoint: string,
    file: RequestFileItem,
    disposition: Disposition,
): Promise<{ ok: true; url: string } | { ok: false; message: string }> {
    const result = await apiRequest<RequestFileSignedUrl[]>('POST', endpoint, {
        files: [file.id],
        disposition,
    });

    if (!result.ok) {
        return { ok: false, message: result.message };
    }

    const entry = result.data.find((candidate) => candidate.id === file.id);

    return entry === undefined
        ? { ok: false, message: 'This file is no longer available.' }
        : { ok: true, url: entry.url };
}

function textIsPreviewable(file: RequestFileItem): boolean {
    return file.preview === 'text' && file.bytes <= TEXT_PREVIEW_MAX_BYTES;
}

/** Whether opening this file shows it, rather than only offering a download. */
function showsInline(file: RequestFileItem): boolean {
    return (
        file.preview !== null &&
        (file.preview !== 'text' || textIsPreviewable(file))
    );
}

/**
 * A file of a request, opened. Images, video, audio and small text files are
 * shown here from a signed URL fetched when the dialog opens; a video with a
 * streaming version plays that instead ({@link StreamingVideo}); a PDF opens in a
 * tab of its own (the app's content policy embeds no documents); anything
 * else offers Download. The server decides which is which (`preview`) and
 * serves every inline view under a forced, safe content type.
 */
export function RequestFileViewer({
    file,
    downloadUrlsUrl,
    open,
    onOpenChange,
    navigate = (url) => window.location.assign(url),
}: {
    file: RequestFileItem | null;
    downloadUrlsUrl: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Where a download goes; the browser keeps the page, as the response is an attachment. */
    navigate?: (url: string) => void;
}) {
    const [downloading, setDownloading] = useState(false);
    const [downloadError, setDownloadError] = useState<string | null>(null);

    async function download() {
        if (file === null) {
            return;
        }

        setDownloading(true);
        setDownloadError(null);
        const signed = await signedUrl(downloadUrlsUrl, file, 'attachment');
        setDownloading(false);

        if (signed.ok) {
            navigate(signed.url);
        } else {
            setDownloadError(signed.message);
        }
    }

    const folder =
        file === null
            ? ''
            : file.relative_path.slice(0, -file.name.length).replace(/\/$/, '');

    return (
        <Dialog
            open={open && file !== null}
            onOpenChange={(next) => {
                setDownloadError(null);
                onOpenChange(next);
            }}
        >
            <DialogContent className="grid-cols-1 sm:max-w-3xl">
                {file !== null && (
                    <>
                        <DialogHeader className="min-w-0 pe-8">
                            <DialogTitle className="leading-snug wrap-anywhere">
                                {file.name}
                            </DialogTitle>
                            <DialogDescription className="wrap-anywhere">
                                {folder === '' ? '' : `${folder}/ · `}
                                {formatFileBytes(file.bytes)}
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid min-w-0 grid-cols-1">
                            <FilePreview
                                key={file.id}
                                file={file}
                                downloadUrlsUrl={downloadUrlsUrl}
                            />
                        </div>

                        {downloadError !== null && (
                            <p
                                role="alert"
                                className="text-sm wrap-anywhere text-destructive"
                            >
                                {downloadError}
                            </p>
                        )}

                        <DialogFooter showCloseButton>
                            <Button
                                type="button"
                                onClick={() => void download()}
                                disabled={downloading}
                            >
                                <DownloadIcon aria-hidden="true" />
                                {downloading ? 'Preparing…' : 'Download'}
                            </Button>
                        </DialogFooter>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

function FilePreview({
    file,
    downloadUrlsUrl,
}: {
    file: RequestFileItem;
    downloadUrlsUrl: string;
}) {
    const original = (onUnplayable?: () => void) => (
        <OriginalPreview
            file={file}
            downloadUrlsUrl={downloadUrlsUrl}
            onUnplayable={onUnplayable}
        />
    );

    return file.video_url === null ? (
        original()
    ) : (
        <StreamingVideo
            videoUrl={file.video_url}
            original={showsInline(file) ? original : null}
        />
    );
}

/** The file as it was uploaded, from a signed URL asked for when this mounts. */
function OriginalPreview({
    file,
    downloadUrlsUrl,
    onUnplayable,
}: {
    file: RequestFileItem;
    downloadUrlsUrl: string;
    /** The browser could not play it, for a video that has a stream to turn to. */
    onUnplayable?: () => void;
}) {
    const [preview, setPreview] = useState<Preview | null>(null);

    useEffect(() => {
        if (!showsInline(file)) {
            return;
        }

        let cancelled = false;

        void (async () => {
            const signed = await signedUrl(downloadUrlsUrl, file, 'inline');

            if (!signed.ok) {
                if (!cancelled) {
                    setPreview({
                        state: 'failed',
                        message: signed.message,
                    });
                }

                return;
            }

            let text: string | null = null;

            if (file.preview === 'text') {
                try {
                    const response = await fetch(signed.url, {
                        credentials: 'omit',
                    });

                    if (!response.ok) {
                        throw new Error('unreadable');
                    }

                    text = (await response.text()).slice(
                        0,
                        TEXT_PREVIEW_MAX_CHARACTERS,
                    );
                } catch {
                    if (!cancelled) {
                        setPreview({
                            state: 'failed',
                            message:
                                'This file could not be read. Download it instead.',
                        });
                    }

                    return;
                }
            }

            if (!cancelled) {
                setPreview({ state: 'ready', url: signed.url, text });
            }
        })();

        return () => {
            cancelled = true;
        };
    }, [file, downloadUrlsUrl]);

    return (
        <PreviewBody
            file={file}
            preview={preview}
            onUnplayable={onUnplayable}
        />
    );
}

function PreviewBody({
    file,
    preview,
    onUnplayable,
}: {
    file: RequestFileItem;
    preview: Preview | null;
    onUnplayable?: () => void;
}) {
    if (!showsInline(file)) {
        return (
            <p className="text-sm text-muted-foreground">
                {file.preview === 'text'
                    ? 'This text file is too large to show here. Download it to read it.'
                    : 'This file cannot be shown here. Download it to open it.'}
            </p>
        );
    }

    if (preview === null) {
        return (
            <p role="status" className="text-sm text-muted-foreground">
                Opening…
            </p>
        );
    }

    if (preview.state === 'failed') {
        return (
            <p role="alert" className="text-sm wrap-anywhere text-destructive">
                {preview.message}
            </p>
        );
    }

    switch (file.preview) {
        case 'image':
            return (
                <img
                    src={preview.url}
                    alt={file.name}
                    className="mx-auto max-h-[70vh] max-w-full rounded-md object-contain"
                />
            );
        case 'video':
            return (
                <video
                    src={preview.url}
                    controls
                    preload="metadata"
                    onError={onUnplayable}
                    className="max-h-[70vh] w-full rounded-md bg-black"
                >
                    <track kind="captions" />
                </video>
            );
        case 'audio':
            return (
                <audio
                    src={preview.url}
                    controls
                    preload="metadata"
                    className="w-full"
                >
                    <track kind="captions" />
                </audio>
            );
        case 'pdf':
            return (
                <p className="text-sm">
                    <a
                        href={preview.url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="inline-flex items-center gap-1.5 font-medium underline underline-offset-3"
                    >
                        <ExternalLinkIcon
                            aria-hidden="true"
                            className="size-4"
                        />
                        Open the PDF in a new tab
                    </a>
                </p>
            );
        case 'text':
            return (
                <pre className="max-h-[60vh] overflow-auto rounded-md bg-muted p-3 font-mono text-xs wrap-anywhere whitespace-pre-wrap">
                    {preview.text}
                </pre>
            );
        default:
            return null;
    }
}
