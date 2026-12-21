/**
 * The arithmetic of the browser uploader, kept free of the DOM, the network
 * and the clock so each rule is tested on its own (see upload-plan.test.ts).
 * The engine that moves bytes is upload-store.ts.
 */

/** One file as picked or dropped, with the path it had inside its folder. */
export interface PickedFile {
    file: File;
    /** `/`-separated, as the person's folder had it; the file's name when it came alone. */
    relativePath: string;
}

/** What the server says an uploader may do and how fast (RequestFilesPanel::uploadLimits). */
export interface UploadLimits {
    max_file_bytes: number;
    max_files_per_declaration: number;
    max_files_per_completion: number;
    api_calls_per_minute: number;
    /** Signed transfers a minute; null when storage is not SVC's to throttle. */
    transfers_per_minute: number | null;
}

/** Split a list into consecutive pages of at most `size`. */
export function chunk<T>(items: readonly T[], size: number): T[][] {
    const step = Math.max(1, Math.floor(size));
    const pages: T[][] = [];

    for (let start = 0; start < items.length; start += step) {
        pages.push(items.slice(start, start + step));
    }

    return pages;
}

/** The path a picked file keeps: its folder path from the picker, or its own name. */
export function relativePathOf(
    file: File & { webkitRelativePath?: string },
): string {
    const fromFolder = (file.webkitRelativePath ?? '').replace(/^\/+/, '');

    return fromFolder === '' ? file.name : fromFolder;
}

/**
 * The folder a selection came from: the first segment every path shares, when
 * every path has one. A plain multi-select has none.
 */
export function rootNameOf(paths: readonly string[]): string | null {
    let root: string | null = null;

    for (const path of paths) {
        const slash = path.indexOf('/');

        if (slash <= 0) {
            return null;
        }

        const first = path.slice(0, slash);

        if (root !== null && root !== first) {
            return null;
        }

        root = first;
    }

    return root;
}

export interface SelectionCheck {
    accepted: PickedFile[];
    /** Files left out, each with the reason a reader is shown. */
    refused: { relativePath: string; reason: string }[];
}

/**
 * What of a selection can be uploaded: files over the size limit are refused
 * before anything is declared, and a path already chosen (ignoring case, as
 * the server compares them) is kept once. Folders are not files: a dropped
 * empty folder adds nothing.
 */
export function checkSelection(
    picked: readonly PickedFile[],
    maxFileBytes: number,
    alreadyChosen: readonly string[] = [],
): SelectionCheck {
    const seen = new Set(alreadyChosen.map((path) => path.toLowerCase()));
    const accepted: PickedFile[] = [];
    const refused: SelectionCheck['refused'] = [];

    for (const entry of picked) {
        const key = entry.relativePath.toLowerCase();

        if (entry.file.size > maxFileBytes) {
            refused.push({
                relativePath: entry.relativePath,
                reason: 'Larger than a request file may be.',
            });
            continue;
        }

        if (seen.has(key)) {
            refused.push({
                relativePath: entry.relativePath,
                reason: 'Already chosen.',
            });
            continue;
        }

        seen.add(key);
        accepted.push(entry);
    }

    return { accepted, refused };
}

/** The most a Retry-After may hold the uploader back: five minutes. */
export const MAX_RETRY_AFTER_MS = 300_000;

/**
 * A `Retry-After` header as milliseconds from `nowMs`: delta-seconds or an
 * HTTP date, never negative, at most five minutes. Null when absent or unreadable.
 */
export function parseRetryAfter(
    value: string | null | undefined,
    nowMs: number,
): number | null {
    if (value === null || value === undefined || value.trim() === '') {
        return null;
    }

    const trimmed = value.trim();
    let delay: number;

    if (/^\d+$/.test(trimmed)) {
        delay = Number(trimmed) * 1000;
    } else {
        // An HTTP date names its day and month; browsers would read "1.5" or "-5" as a date too.
        const at = /[a-z]/i.test(trimmed) ? Date.parse(trimmed) : Number.NaN;

        if (Number.isNaN(at)) {
            return null;
        }

        delay = at - nowMs;
    }

    return Math.min(MAX_RETRY_AFTER_MS, Math.max(0, delay));
}

/** The first retry waits about a second; each after waits up to twice as long, to a minute. */
export const BACKOFF_BASE_MS = 1000;
export const BACKOFF_CAP_MS = 60_000;

/**
 * How long to wait before retry number `attempt` (from 1): what the server
 * asked for when it said, otherwise exponential backoff with full jitter
 * (`random` in [0, 1)), at least a quarter of the step so a retry never fires
 * at once.
 */
export function retryDelayMs(
    attempt: number,
    retryAfterMs: number | null,
    random: number,
): number {
    if (retryAfterMs !== null) {
        return retryAfterMs;
    }

    const step = Math.min(
        BACKOFF_CAP_MS,
        BACKOFF_BASE_MS * 2 ** Math.max(0, attempt - 1),
    );

    return Math.round(step / 4 + (step * 3 * random) / 4);
}

/** Whether a signed URL is too close to expiring to start a transfer with. */
export function isExpiring(
    expiresAt: string,
    nowMs: number,
    marginMs: number,
): boolean {
    const at = Date.parse(expiresAt);

    return Number.isNaN(at) || at - nowMs <= marginMs;
}

/**
 * The parts of a multipart upload to ask signatures for next, ascending: not
 * yet stored, not on their way, without a signature still good, at most
 * `batch` of them. Empty when every part is accounted for.
 */
export function partsToSign(
    partCount: number,
    stored: ReadonlySet<number>,
    inFlight: ReadonlySet<number>,
    signedUntil: ReadonlyMap<number, string>,
    nowMs: number,
    marginMs: number,
    batch: number,
): number[] {
    const wanted: number[] = [];

    for (let part = 1; part <= partCount && wanted.length < batch; part += 1) {
        if (stored.has(part) || inFlight.has(part)) {
            continue;
        }

        const expiresAt = signedUntil.get(part);

        if (expiresAt === undefined || isExpiring(expiresAt, nowMs, marginMs)) {
            wanted.push(part);
        }
    }

    return wanted;
}

/** The next part to send: the lowest that is signed, fresh, not stored and not on its way. */
export function nextPart(
    partCount: number,
    stored: ReadonlySet<number>,
    inFlight: ReadonlySet<number>,
    signedUntil: ReadonlyMap<number, string>,
    nowMs: number,
    marginMs: number,
): number | null {
    for (let part = 1; part <= partCount; part += 1) {
        if (stored.has(part) || inFlight.has(part)) {
            continue;
        }

        const expiresAt = signedUntil.get(part);

        if (
            expiresAt !== undefined &&
            !isExpiring(expiresAt, nowMs, marginMs)
        ) {
            return part;
        }
    }

    return null;
}

/** The size of part `part` of a file of `bytes` cut into `partSize` pieces. */
export function partBytes(
    bytes: number,
    partSize: number,
    part: number,
): number {
    const start = (part - 1) * partSize;

    return Math.max(0, Math.min(partSize, bytes - start));
}

/**
 * A spend-as-you-go allowance of `perMinute` actions, refilled continuously.
 * `take` spends one when there is one and answers 0, or answers how many
 * milliseconds until there will be (spending nothing). `block` holds every
 * action back until a time, as a 429's Retry-After asks, and refills only
 * from then on.
 */
export class RateBudget {
    private tokens: number;
    private updatedAt: number;
    private blockedUntil = 0;
    private readonly capacity: number;
    private readonly perMs: number;

    constructor(perMinute: number, nowMs: number, burst?: number) {
        const rate = Math.max(1, perMinute);
        this.capacity = Math.max(1, burst ?? Math.ceil(rate / 6));
        this.tokens = this.capacity;
        this.updatedAt = nowMs;
        this.perMs = rate / 60_000;
    }

    take(nowMs: number): number {
        if (nowMs < this.blockedUntil) {
            return this.blockedUntil - nowMs;
        }

        this.tokens = Math.min(
            this.capacity,
            this.tokens + Math.max(0, nowMs - this.updatedAt) * this.perMs,
        );
        this.updatedAt = nowMs;

        if (this.tokens >= 1) {
            this.tokens -= 1;

            return 0;
        }

        return Math.ceil((1 - this.tokens) / this.perMs);
    }

    block(untilMs: number): void {
        this.blockedUntil = Math.max(this.blockedUntil, untilMs);
        // Nothing accrues while blocked: the allowance restarts empty when the block lifts.
        this.tokens = 0;
        this.updatedAt = Math.max(this.updatedAt, this.blockedUntil);
    }
}

/** The states a file passes through in the uploader, as the tray shows them. */
export type UploadState =
    | 'waiting'
    | 'queued'
    | 'checking'
    | 'uploading'
    | 'paused'
    | 'completing'
    | 'done'
    | 'failed'
    | 'canceled';

/** What a reader is shown for a state; `percent` is the bytes sent so far. */
export function uploadStateLabel(state: UploadState, percent: number): string {
    switch (state) {
        case 'waiting':
            return 'Waiting for the request';
        case 'queued':
            return 'Queued';
        case 'checking':
            return `Checking the file ${percent}%`;
        case 'uploading':
            return `Uploading ${percent}%`;
        case 'paused':
            return `Paused at ${percent}%`;
        case 'completing':
            return 'Finishing';
        case 'done':
            return 'Uploaded';
        case 'failed':
            return 'Failed';
        case 'canceled':
            return 'Canceled';
    }
}

/** Whole percent of `loaded` out of `total`; an empty file is complete once it is sent. */
export function percentOf(loaded: number, total: number): number {
    if (total <= 0) {
        return loaded > 0 ? 100 : 0;
    }

    return Math.min(100, Math.floor((loaded * 100) / total));
}

/** Whether a file in this state still has work ahead of it. */
export function isActive(state: UploadState): boolean {
    return (
        state === 'waiting' ||
        state === 'queued' ||
        state === 'checking' ||
        state === 'uploading' ||
        state === 'completing'
    );
}
