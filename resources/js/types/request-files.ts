/**
 * Request files (docs/client-requests.md, "Files"). The server sends these as
 * the `files` prop of a request's detail page
 * (App\Services\Requests\Files\RequestFilesPanel); `null` when request files
 * are off or the viewer may not see them.
 *
 * No signed URL is ever part of a page: the panel posts the file's id to
 * `download_urls_url` when a person opens or downloads it, and the URL it gets
 * back expires after `url_minutes`.
 */

/** How the viewer may show a file inline; `null` offers Download only. Decided by the server. */
export type RequestFilePreview = 'image' | 'pdf' | 'video' | 'audio' | 'text';

export interface RequestFileItem {
    /** Public id, posted to `download_urls_url`. */
    id: string;
    /** Normalised path inside the upload, `/`-separated, e.g. `brand-assets/logos/mark.png`. Display data only. */
    relative_path: string;
    /** The last segment of `relative_path`. */
    name: string;
    bytes: number;
    media_type: string;
    preview: RequestFilePreview | null;
    /** ISO 8601, when the upload completed. */
    uploaded_at: string | null;
}

export interface RequestFilesPanelProps {
    files: RequestFileItem[];
    /** Every available file the viewer may see; can exceed `files.length` (see `unlisted_count`). */
    file_count: number;
    total_bytes: number;
    /** Files beyond the page's listing limit, reachable through an agent. */
    unlisted_count: number;
    /**
     * The `/api/v1` requests.files.download_urls operation for this request and
     * the viewer's side: POST `{ files: [id], disposition: 'inline' | 'attachment' }`
     * on the session for signed URLs. The answer's URLs are expiring secrets.
     */
    download_urls_url: string;
    url_minutes: number;
}

/** One entry of the download-urls response's `data`. */
export interface RequestFileSignedUrl {
    id: string;
    relative_path: string;
    bytes: number;
    sha256: string | null;
    media_type: string;
    disposition: 'inline' | 'attachment';
    url: string;
    expires_at: string;
}
