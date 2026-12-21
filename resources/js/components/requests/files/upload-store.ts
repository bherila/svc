import { newIdempotencyKey, xsrfHeader } from '@/lib/api';
import type { InterruptedUpload } from '@/types/request-files';
import { checkFileInWorker } from './check-in-worker';
import type { CheckFile } from './check-in-worker';
import { checkBytes } from './file-check-plan';
import type { FileCheckPlan, FileCheckResult } from './file-check-plan';
import { resumeRefusal } from './resume-plan';
import type { ResumePick } from './resume-plan';
import { browserTabLocks } from './tab-locks';
import type { TabLocks } from './tab-locks';
import {
    chunk,
    isActive,
    isExpiring,
    nextPart,
    partBytes,
    partsToSign,
    parseRetryAfter,
    percentOf,
    RateBudget,
    retryDelayMs,
} from './upload-plan';
import type { PickedFile, UploadLimits, UploadState } from './upload-plan';

/**
 * The browser uploader (docs/client-requests.md, "Upload protocol"): one
 * module-level engine, so uploads keep going while the person moves between
 * Inertia pages, and a tray on the request pages shows where they stand.
 *
 * The protocol is the agent API's, on the signed-in session: declare a page of
 * up to 1,000 files, PUT each small file straight to storage, finish them a
 * hundred at a time with one batch completion, and send a large file in parts
 * whose URLs are signed a few dozen at a time and completed with their tags.
 *
 * Two budgets bound it, both sent by the server: API calls (the per-person
 * agent API throttle; declares, signatures, completions, status) and, for
 * SVC's own local store, signed transfers per address. A 429 from either
 * holds that budget back for its Retry-After. A transfer that fails is retried
 * with backoff; a file whose upload storage or SVC no longer holds is declared
 * again when the person retries it. A paused or retried multipart upload asks
 * where it stands first, so only the missing parts are sent.
 *
 * Nothing here persists across a full page load: a File cannot outlive its page.
 * What was declared does, on the server, so a page that was reloaded offers its
 * unfinished uploads again and the person picks each file once more
 * ({@see UploadEngine.resumeInterrupted}). The picked file takes up the same
 * upload through the same path as one resumed after a pause, once it has
 * passed for the same file: its name and exact size, the sha256 it was declared
 * with if any, and every part storage already holds, compared by MD5. So the
 * finished file is always, byte for byte, the file picked last. What that
 * cannot see is a file that differs only in bytes never sent.
 *
 * A stored part counts for a file only when this tab sent it or its bytes have
 * been compared; anything else storage holds is sent again over it. A lock per
 * upload ({@see TabLocks}) keeps two tabs from sending the same one.
 */

/** Where one request's files go, as its files panel announces it. */
export interface UploadTarget {
    requestId: string;
    /** What the tray calls the request, e.g. its reference. */
    label: string;
    declareUrl: string;
    completeBatchUrl: string;
    /** Takes up unfinished uploads again, by id. */
    resumeUrl: string;
    limits: UploadLimits;
}

/** What became of an attempt to resume or discard, for the page that offered it. */
export interface ResumeNotice {
    requestId: string;
    uploadId: string;
    relativePath: string;
    message: string;
}

/** What a page needs to decide which unfinished uploads to offer. */
export interface ResumeState {
    /** Uploads this tab has taken on (`busy`) or dealt with (`settled`): never offered here. */
    claimed: ReadonlyMap<string, 'busy' | 'settled'>;
    /** Uploads another tab is sending. */
    elsewhere: ReadonlySet<string>;
    notices: readonly ResumeNotice[];
}

export interface UploadView {
    id: string;
    requestId: string;
    requestLabel: string;
    name: string;
    relativePath: string;
    bytes: number;
    loaded: number;
    percent: number;
    state: UploadState;
    error: string | null;
    canPause: boolean;
    canResume: boolean;
    canRetry: boolean;
    canCancel: boolean;
}

interface SignedUrl {
    method: string;
    url: string;
    headers: Record<string, string>;
    expires_at: string;
    part?: number;
}

interface DeclaredFileAnswer {
    id: string;
    state: string;
    upload: SignedUrl | null;
    multipart: {
        part_size: number;
        part_count: number;
        parts_url: string;
    } | null;
    complete_url: string;
    abort_url: string;
    status_url: string;
}

interface Multipart {
    partSize: number;
    partCount: number;
    partsUrl: string;
    stored: Map<number, string>;
    signed: Map<number, SignedUrl>;
    signing: boolean;
    completing: boolean;
    /** A part has gone up since storage was last asked what it holds. */
    sentSinceCheck: boolean;
    /** Times a resumed upload has been asked about once more before finishing. */
    confirmations: number;
    /** False until a retried upload has asked storage which parts it already holds. */
    reconciled: boolean;
}

interface Group {
    target: UploadTarget;
    key: string;
    rootName: string | null;
    commentId: string | null;
    jobs: Job[];
    /** The body as first sent: a refresh replays exactly it, with the same key. */
    body: object | null;
    declared: boolean;
    busy: boolean;
    /** Unfinished uploads taken up again by id, rather than files declared now. */
    resumed: boolean;
}

interface Job {
    id: string;
    requestId: string;
    requestLabel: string;
    file: File;
    relativePath: string;
    rootName: string | null;
    commentId: string | null;
    state: UploadState;
    /** The state a pause interrupted, restored on resume. */
    resumeTo: UploadState;
    error: string | null;
    group: Group | null;
    serverId: string | null;
    single: SignedUrl | null;
    sent: boolean;
    completeUrl: string | null;
    abortUrl: string | null;
    statusUrl: string | null;
    multipart: Multipart | null;
    redeclare: boolean;
    attempts: number;
    wakeAt: number;
    xhrs: Map<number, XMLHttpRequest>;
    inFlight: Map<number, number>;
    checking: boolean;
    /** Takes up an upload another page load declared, with a file picked again. */
    resumed: boolean;
    /** The file has passed for the one the upload was declared for; true from the start for a file declared here. */
    accepted: boolean;
    /** The sha256 a resumed upload was declared with, if any. */
    sha256: string | null;
    /** The tag of each part known to hold this file's bytes: sent from here, or compared. */
    known: Map<number, string>;
    checkedBytes: number;
    checkTotal: number;
    checkAbort: AbortController | null;
}

interface ApiOutcome {
    ok: boolean;
    status: number;
    data: unknown;
    message: string;
    errors: Record<string, string[]>;
}

interface ApiTask {
    method: 'GET' | 'POST';
    url: string;
    body: object;
    key: string;
    attempts: number;
    /** Waits until nothing else is asked for. */
    background: boolean;
    resolve: (outcome: ApiOutcome) => void;
}

interface StoredPart {
    part: number;
    etag: string;
    bytes: number;
}

export interface UploadDeps {
    fetch: typeof fetch;
    createXhr: () => XMLHttpRequest;
    now: () => number;
    random: () => number;
    setTimeout: (callback: () => void, ms: number) => unknown;
    newKey: () => string;
    checkFile: CheckFile;
    /** Null where the browser has no Web Locks. */
    locks: TabLocks | null;
}

/** Transfers in flight at once, across every file. */
export const MAX_TRANSFERS = 4;
/** Part signatures asked for at a time: about half an hour of 64 MiB parts at 10 MB/s. */
export const SIGN_BATCH = 24;
/** A signed URL this close to expiring is renewed before use. */
export const EXPIRY_MARGIN_MS = 60_000;
/** Tries of one transfer before the file stops and waits for Retry. */
export const MAX_TRANSFER_ATTEMPTS = 5;
/** Times a resumed upload looks again, and mends what changed, before it leaves the verdict to SVC. */
const MAX_CONFIRMATIONS = 3;
/** Tries of one API call through connection failures and 5xx answers. */
export const MAX_API_ATTEMPTS = 5;
/** Tries of one API call through 429s before it gives up. */
export const MAX_THROTTLED_ATTEMPTS = 12;
/**
 * The longest a finished single PUT waits for others of its request to fill a
 * batch completion while more are still on their way. At the paced 450
 * transfers a minute a page of 100 fills in about 13 seconds, so a folder is
 * finished in full pages; a slow trickle still finishes a few times a minute.
 */
export const COMPLETION_WAIT_MS = 20_000;
const NOT_THE_FILE =
    'This is not the file this upload was started with: its contents differ from what was already sent. Nothing was sent.';
const NO_LONGER_OPEN =
    'This upload is no longer open: it was canceled, it expired or storage dropped it. Retry to send the file from the start.';
const FINISHED_SINCE =
    'This file has finished uploading since. Nothing was sent.';
const IN_ANOTHER_TAB = 'Another tab is uploading this file.';
const UNREADABLE =
    'The file could not be read. It may have been moved or changed since it was chosen.';

/** The fallback API pace before any target says otherwise. */
const DEFAULT_API_PER_MINUTE = 30;

export class UploadEngine {
    private jobs: Job[] = [];
    private groups: Group[] = [];
    private targets = new Map<string, UploadTarget | null>();
    private apiQueue: ApiTask[] = [];
    private apiBusy = false;
    private apiBudget: RateBudget;
    private transferBudget: RateBudget | null = null;
    private transferRate: number | null = null;
    private apiRate: number | null = null;
    private completionQueue: Job[] = [];
    /** When each file in the completion queue joined it. */
    private completionSince = new Map<Job, number>();
    private listeners = new Set<() => void>();
    private fileListeners = new Map<string, Set<() => void>>();
    private snapshot: UploadView[] = [];
    private sequence = 0;
    private pumpTimer: unknown = null;
    private pumpAt = 0;
    private completionTimer: unknown = null;
    private completionTimerAt = 0;
    private notifyTimer: unknown = null;
    private announceTimers = new Map<string, unknown>();
    private claimed = new Map<string, 'busy' | 'settled'>();
    private held = new Map<string, Promise<(() => void) | null>>();
    private elsewhere = new Set<string>();
    private notices: ResumeNotice[] = [];
    private resumeState: ResumeState = {
        claimed: new Map(),
        elsewhere: new Set(),
        notices: [],
    };
    /** One file is read at a time, however many are being checked. */
    private checkTurn: Promise<void> = Promise.resolve();

    constructor(private readonly deps: UploadDeps) {
        this.apiBudget = new RateBudget(DEFAULT_API_PER_MINUTE, deps.now());
    }

    // ---- reading ------------------------------------------------------

    subscribe = (listener: () => void): (() => void) => {
        this.listeners.add(listener);

        return () => this.listeners.delete(listener);
    };

    getSnapshot = (): UploadView[] => this.snapshot;

    getResumeState = (): ResumeState => this.resumeState;

    /** Calls `listener` (a little after the fact, once per burst) when files of the request become available. */
    onFilesAdded(requestId: string, listener: () => void): () => void {
        const set = this.fileListeners.get(requestId) ?? new Set();
        set.add(listener);
        this.fileListeners.set(requestId, set);

        return () => set.delete(listener);
    }

    /** Whether anything is still going: a page about to unload would lose it. */
    hasActive(): boolean {
        return this.jobs.some((job) => isActive(job.state));
    }

    // ---- adding ------------------------------------------------------

    /** Upload files to a request whose page is showing. */
    add(
        target: UploadTarget,
        picked: readonly PickedFile[],
        options: { rootName?: string | null; commentId?: string | null } = {},
    ): void {
        this.setTarget(target);
        const jobs = picked.map((entry) =>
            this.newJob(
                target.requestId,
                target.label,
                entry,
                options.rootName ?? null,
                options.commentId ?? null,
            ),
        );
        this.queueForDeclaration(target, jobs);
        this.changed();
    }

    /**
     * Hold files for a request that has just been created: they start once its
     * page announces where they go ({@see attach}).
     */
    awaitRequest(
        requestId: string,
        label: string,
        picked: readonly PickedFile[],
        rootName: string | null,
    ): void {
        for (const entry of picked) {
            const job = this.newJob(requestId, label, entry, rootName, null);
            job.state = 'waiting';
        }

        const known = this.targets.get(requestId);

        if (known !== undefined) {
            this.attach(requestId, known);
        }

        this.changed();
    }

    /**
     * A request page says where its files go, or (null) that this viewer may
     * not add any: files waiting for it start, or fail saying why.
     */
    attach(requestId: string, target: UploadTarget | null): void {
        if (target !== null) {
            this.setTarget(target);
        } else {
            this.targets.set(requestId, null);
        }

        const waiting = this.jobs.filter(
            (job) => job.requestId === requestId && job.state === 'waiting',
        );

        if (waiting.length === 0) {
            return;
        }

        if (target === null) {
            for (const job of waiting) {
                this.fail(job, 'Files cannot be added to this request.');
            }
        } else {
            for (const job of waiting) {
                job.state = 'queued';
            }

            this.queueForDeclaration(target, waiting);
        }

        this.changed();
    }

    // ---- unfinished uploads from before a reload --------------------------

    /**
     * Take up unfinished uploads with files picked again. A file of another
     * name or size is refused here, before anything is asked of anyone; the
     * rest are checked against what storage holds before a byte is sent. One
     * that is refused stays on offer, with a notice saying why.
     */
    async resumeInterrupted(
        target: UploadTarget,
        picks: readonly ResumePick[],
    ): Promise<void> {
        this.setTarget(target);
        this.clearNotices(target.requestId);
        const jobs: Job[] = [];

        for (const { upload, file } of picks) {
            if (this.claimed.has(upload.id)) {
                continue;
            }

            const refusal = resumeRefusal(upload, file);

            if (refusal !== null) {
                this.notify(target.requestId, upload, refusal);
                continue;
            }

            const job = this.newJob(
                target.requestId,
                target.label,
                { file, relativePath: upload.relative_path },
                upload.root_name,
                upload.comment_id,
            );
            job.resumed = true;
            job.accepted = false;
            job.sha256 = upload.sha256;
            job.serverId = upload.id;
            job.abortUrl = upload.abort_url;
            this.claim(upload.id);
            jobs.push(job);
        }

        this.publishResume();
        this.changed();

        const ours: Job[] = [];

        for (const job of jobs) {
            const id = job.serverId as string;
            const lock = await this.held.get(id);

            if (lock === null) {
                this.elsewhere.add(id);
                this.endResume(job, IN_ANOTHER_TAB, false);
            } else if (job.state !== 'canceled') {
                ours.push(job);
            }
        }

        for (const page of chunk(
            ours,
            target.limits.max_files_per_declaration,
        )) {
            const group: Group = {
                target,
                key: this.deps.newKey(),
                rootName: null,
                commentId: null,
                jobs: page,
                body: null,
                declared: false,
                busy: false,
                resumed: true,
            };

            for (const job of page) {
                job.group = group;
            }

            this.groups.push(group);
        }

        this.changed();
    }

    /** Give up unfinished uploads: whatever of them reached storage is removed. */
    discard(target: UploadTarget, uploads: readonly InterruptedUpload[]): void {
        this.setTarget(target);
        this.clearNotices(target.requestId);

        for (const upload of uploads) {
            if (this.claimed.has(upload.id)) {
                continue;
            }

            this.claimed.set(upload.id, 'busy');
            void this.api(
                'POST',
                upload.abort_url,
                {},
                this.deps.newKey(),
                true,
            ).then((outcome) => {
                // 404: it finished, or was given up, some other way.
                if (outcome.ok || outcome.status === 404) {
                    this.settle(upload.id);
                } else {
                    this.unclaim(upload.id);
                    this.notify(
                        target.requestId,
                        upload,
                        `This upload could not be discarded. ${outcome.message}`,
                    );
                }

                this.publishResume();
            });
        }

        this.publishResume();
    }

    /** Learn which uploads other tabs are sending. */
    async refreshElsewhere(): Promise<void> {
        if (this.deps.locks === null) {
            return;
        }

        let held: Set<string>;

        try {
            held = await this.deps.locks.held();
        } catch {
            return;
        }

        const elsewhere = new Set(
            [...held].filter((id) => !this.claimed.has(id)),
        );

        if (
            elsewhere.size !== this.elsewhere.size ||
            [...elsewhere].some((id) => !this.elsewhere.has(id))
        ) {
            this.elsewhere = elsewhere;
            this.publishResume();
        }
    }

    clearNotices(requestId: string): void {
        const kept = this.notices.filter(
            (notice) => notice.requestId !== requestId,
        );

        if (kept.length !== this.notices.length) {
            this.notices = kept;
            this.publishResume();
        }
    }

    // ---- controls ------------------------------------------------------

    pause(id: string): void {
        const job = this.find(id);

        if (
            job === undefined ||
            (job.state !== 'uploading' && job.state !== 'queued')
        ) {
            return;
        }

        job.resumeTo = job.state;
        this.stopTransfers(job);
        job.state = 'paused';
        this.changed();
    }

    resume(id: string): void {
        const job = this.find(id);

        if (job === undefined || job.state !== 'paused') {
            return;
        }

        job.state = job.resumeTo;
        job.wakeAt = 0;

        if (job.multipart !== null) {
            // Parts cut off by the pause may or may not have landed: ask before sending more.
            job.multipart.reconciled = false;
        }

        this.changed();
    }

    pauseAll(): void {
        for (const job of this.jobs) {
            this.pause(job.id);
        }
    }

    resumeAll(): void {
        for (const job of this.jobs) {
            this.resume(job.id);
        }
    }

    retry(id: string): void {
        const job = this.find(id);

        if (job !== undefined) {
            this.retryJobs([job]);
        }
    }

    retryFailed(): void {
        this.retryJobs(this.jobs.filter((job) => job.state === 'failed'));
    }

    cancel(id: string): void {
        const job = this.find(id);

        if (
            job === undefined ||
            job.state === 'done' ||
            job.state === 'canceled'
        ) {
            return;
        }

        if (!job.accepted) {
            // Nothing of the picked file has been sent: the upload stays as it was found.
            this.endResume(job, null, false);
            this.changed();

            return;
        }

        this.stopTransfers(job);
        this.completionQueue = this.completionQueue.filter(
            (queued) => queued !== job,
        );
        this.completionSince.delete(job);
        const declared = job.serverId !== null && job.abortUrl !== null;
        job.state = 'canceled';
        job.error = null;

        if (job.group !== null && !job.group.declared && !job.group.busy) {
            job.group.jobs = job.group.jobs.filter((other) => other !== job);
        }

        if (declared && !job.redeclare) {
            // Removes whatever reached storage; repeating it is harmless.
            const id = job.serverId as string;
            void this.api('POST', job.abortUrl as string, {}).then(() => {
                this.settle(id);
                this.publishResume();
            });
        } else if (job.serverId !== null) {
            this.settle(job.serverId);
            this.publishResume();
        }

        this.changed();
    }

    /** Forget files that are done or canceled. */
    clearFinished(): void {
        this.jobs = this.jobs.filter(
            (job) => job.state !== 'done' && job.state !== 'canceled',
        );
        this.changed();
    }

    // ---- internals: bookkeeping ------------------------------------------

    private newJob(
        requestId: string,
        label: string,
        entry: PickedFile,
        rootName: string | null,
        commentId: string | null,
    ): Job {
        this.sequence += 1;
        const job: Job = {
            id: `upload-${this.sequence}`,
            requestId,
            requestLabel: label,
            file: entry.file,
            relativePath: entry.relativePath,
            rootName,
            commentId,
            state: 'queued',
            resumeTo: 'queued',
            error: null,
            group: null,
            serverId: null,
            single: null,
            sent: false,
            completeUrl: null,
            abortUrl: null,
            statusUrl: null,
            multipart: null,
            redeclare: false,
            attempts: 0,
            wakeAt: 0,
            xhrs: new Map(),
            inFlight: new Map(),
            checking: false,
            resumed: false,
            accepted: true,
            sha256: null,
            known: new Map(),
            checkedBytes: 0,
            checkTotal: 0,
            checkAbort: null,
        };
        this.jobs.push(job);

        return job;
    }

    private setTarget(target: UploadTarget): void {
        this.targets.set(target.requestId, target);
        // The strictest pace any page announced is the one kept to.
        const api = Math.max(1, target.limits.api_calls_per_minute);

        if (api < (this.apiRate ?? Infinity)) {
            this.apiRate = api;
            this.apiBudget = new RateBudget(api, this.deps.now());
        }

        const transfers = target.limits.transfers_per_minute;

        if (
            transfers !== null &&
            (this.transferRate === null || transfers < this.transferRate)
        ) {
            this.transferRate = transfers;
            this.transferBudget = new RateBudget(transfers, this.deps.now());
        }
    }

    private hasTarget(requestId: string): boolean {
        const target = this.targets.get(requestId);

        return target !== null && target !== undefined;
    }

    private find(id: string): Job | undefined {
        return this.jobs.find((job) => job.id === id);
    }

    /** Declare these files in pages of the server's size, grouped by what they are attached to. */
    private queueForDeclaration(target: UploadTarget, jobs: Job[]): void {
        const byKind = new Map<string, Job[]>();

        for (const job of jobs) {
            const kind = `${job.rootName ?? ''}\u0000${job.commentId ?? ''}`;
            byKind.set(kind, [...(byKind.get(kind) ?? []), job]);
        }

        for (const kindJobs of byKind.values()) {
            for (const page of chunk(
                kindJobs,
                target.limits.max_files_per_declaration,
            )) {
                const group: Group = {
                    target,
                    key: this.deps.newKey(),
                    rootName: page[0].rootName,
                    commentId: page[0].commentId,
                    jobs: page,
                    body: null,
                    declared: false,
                    busy: false,
                    resumed: false,
                };

                for (const job of page) {
                    this.resetForDeclaration(job, group);
                }

                this.groups.push(group);
            }
        }
    }

    private resetForDeclaration(job: Job, group: Group): void {
        if (job.serverId !== null) {
            // The upload this one replaces: not offered in this tab again.
            this.settle(job.serverId);
            this.publishResume();
        }

        job.resumed = false;
        job.accepted = true;
        job.sha256 = null;
        job.known.clear();
        job.group = group;
        job.state = 'queued';
        job.error = null;
        job.serverId = null;
        job.single = null;
        job.sent = false;
        job.completeUrl = null;
        job.abortUrl = null;
        job.statusUrl = null;
        job.multipart = null;
        job.redeclare = false;
        job.attempts = 0;
        job.wakeAt = 0;
        job.inFlight.clear();
    }

    private retryJobs(jobs: Job[]): void {
        const redeclare = new Map<string, Job[]>();

        for (const job of jobs) {
            if (job.state !== 'failed') {
                continue;
            }

            if (!this.hasTarget(job.requestId)) {
                continue;
            }

            job.error = null;
            job.attempts = 0;
            job.wakeAt = 0;

            if (job.redeclare || job.serverId === null) {
                redeclare.set(job.requestId, [
                    ...(redeclare.get(job.requestId) ?? []),
                    job,
                ]);
            } else if (job.sent && job.multipart === null) {
                job.state = 'completing';
                this.queueCompletion(job);
            } else {
                job.state = 'uploading';

                if (job.multipart !== null) {
                    job.multipart.reconciled = false;
                    job.multipart.completing = false;
                }
            }
        }

        for (const [requestId, retried] of redeclare) {
            this.queueForDeclaration(
                this.targets.get(requestId) as UploadTarget,
                retried,
            );
        }

        this.changed();
    }

    private fail(job: Job, message: string, redeclare = false): void {
        this.stopTransfers(job);
        job.state = 'failed';
        job.error = message;
        job.redeclare = job.redeclare || redeclare;
    }

    private finish(job: Job): void {
        job.state = 'done';
        job.error = null;
        job.inFlight.clear();

        if (job.serverId !== null) {
            this.settle(job.serverId);
            this.publishResume();
        }

        this.announce(job.requestId);
    }

    /** This tab has the upload: other tabs are kept off it, and pages here do not offer it. */
    private claim(uploadId: string): void {
        this.claimed.set(uploadId, 'busy');
        this.elsewhere.delete(uploadId);

        if (this.deps.locks !== null && !this.held.has(uploadId)) {
            this.held.set(uploadId, this.deps.locks.acquire(uploadId));
        }
    }

    /** Finished, given up or replaced: other tabs may see for themselves; this one does not offer it again. */
    private settle(uploadId: string): void {
        this.claimed.set(uploadId, 'settled');
        this.release(uploadId);
    }

    /** Back on offer. */
    private unclaim(uploadId: string): void {
        this.claimed.delete(uploadId);
        this.release(uploadId);
    }

    private release(uploadId: string): void {
        const held = this.held.get(uploadId);
        this.held.delete(uploadId);
        void held?.then((release) => release?.());
    }

    private notify(
        requestId: string,
        upload: { id: string; relative_path: string },
        message: string,
    ): void {
        this.notices = [
            ...this.notices.filter((notice) => notice.uploadId !== upload.id),
            {
                requestId,
                uploadId: upload.id,
                relativePath: upload.relative_path,
                message,
            },
        ];
        this.publishResume();
    }

    private publishResume(): void {
        this.resumeState = {
            claimed: new Map(this.claimed),
            elsewhere: new Set(this.elsewhere),
            notices: this.notices,
        };

        for (const listener of this.listeners) {
            listener();
        }
    }

    /**
     * Drop a resumed file that is not going up after all, with the reason. The
     * upload goes back on offer, unless it is over and there is nothing left to resume.
     */
    private endResume(job: Job, message: string | null, over: boolean): void {
        const id = job.serverId as string;
        this.stopTransfers(job);
        job.state = 'canceled';
        this.jobs = this.jobs.filter((other) => other !== job);

        if (over) {
            this.settle(id);
        } else {
            this.unclaim(id);
        }

        if (message === null) {
            this.publishResume();
        } else {
            this.notify(
                job.requestId,
                { id, relative_path: job.relativePath },
                message,
            );
        }
    }

    private stopTransfers(job: Job): void {
        for (const xhr of job.xhrs.values()) {
            xhr.onload = null;
            xhr.onerror = null;
            xhr.abort();
        }

        job.xhrs.clear();
        job.inFlight.clear();
        job.checkAbort?.abort();
    }

    private announce(requestId: string): void {
        if (this.announceTimers.has(requestId)) {
            return;
        }

        this.announceTimers.set(
            requestId,
            this.deps.setTimeout(() => {
                this.announceTimers.delete(requestId);

                for (const listener of this.fileListeners.get(requestId) ??
                    []) {
                    listener();
                }
            }, 1500),
        );
    }

    /** Something changed: rebuild what readers see, and look for more work. */
    private changed(): void {
        this.publish();
        this.pump();
    }

    private publish(): void {
        this.snapshot = this.jobs.map((job) => this.view(job));

        for (const listener of this.listeners) {
            listener();
        }
    }

    /** Progress alone: published at most every 200 ms. */
    private progressed(): void {
        if (this.notifyTimer !== null) {
            return;
        }

        this.notifyTimer = this.deps.setTimeout(() => {
            this.notifyTimer = null;
            this.publish();
        }, 200);
    }

    private view(job: Job): UploadView {
        const loaded = this.loadedOf(job);

        return {
            id: job.id,
            requestId: job.requestId,
            requestLabel: job.requestLabel,
            name: job.file.name,
            relativePath: job.relativePath,
            bytes: job.file.size,
            loaded,
            percent:
                job.state === 'checking'
                    ? percentOf(job.checkedBytes, job.checkTotal)
                    : percentOf(loaded, job.file.size),
            state: job.state,
            error: job.error,
            canPause: job.state === 'uploading' || job.state === 'queued',
            canResume: job.state === 'paused',
            canRetry: job.state === 'failed' && this.hasTarget(job.requestId),
            canCancel:
                job.state !== 'done' &&
                job.state !== 'canceled' &&
                job.state !== 'completing',
        };
    }

    private loadedOf(job: Job): number {
        if (job.state === 'done' || job.sent) {
            return job.file.size;
        }

        let loaded = 0;

        if (job.multipart !== null) {
            for (const part of job.multipart.stored.keys()) {
                loaded += partBytes(
                    job.file.size,
                    job.multipart.partSize,
                    part,
                );
            }
        }

        for (const bytes of job.inFlight.values()) {
            loaded += bytes;
        }

        return Math.min(loaded, job.file.size);
    }

    // ---- internals: scheduling --------------------------------------------

    private wakeIn(ms: number): void {
        const at = this.deps.now() + Math.max(0, ms);

        if (this.pumpTimer !== null && this.pumpAt <= at) {
            return;
        }

        this.pumpAt = at;
        this.pumpTimer = this.deps.setTimeout(
            () => {
                this.pumpTimer = null;
                this.pump();
            },
            Math.max(0, ms),
        );
    }

    private inFlightCount(): number {
        let count = 0;

        for (const job of this.jobs) {
            count += job.xhrs.size;
        }

        return count;
    }

    private pump(): void {
        const now = this.deps.now();

        for (const group of this.groups) {
            if (
                !group.declared &&
                !group.busy &&
                group.jobs.some((job) => job.state === 'queued')
            ) {
                void this.declare(group);
            }
        }

        this.groups = this.groups.filter(
            (group) =>
                !group.declared ||
                group.jobs.some(
                    (job) => isActive(job.state) || job.state === 'paused',
                ),
        );

        this.flushCompletions();

        let soonest = Infinity;

        for (const job of this.jobs) {
            if (job.state === 'checking') {
                if (!job.checking) {
                    void this.check(job);
                }

                continue;
            }

            if (job.state !== 'uploading') {
                continue;
            }

            if (job.wakeAt > now) {
                soonest = Math.min(soonest, job.wakeAt - now);
                continue;
            }

            if (job.multipart !== null) {
                this.advanceMultipart(job, now);
            } else if (
                job.single !== null &&
                !job.sent &&
                !job.xhrs.has(0) &&
                isExpiring(job.single.expires_at, now, EXPIRY_MARGIN_MS) &&
                job.group !== null &&
                !job.group.busy
            ) {
                void this.refresh(job.group);
            }
        }

        while (this.inFlightCount() < MAX_TRANSFERS) {
            const unit = this.nextUnit(this.deps.now());

            if (unit === null) {
                break;
            }

            const wait = this.transferBudget?.take(this.deps.now()) ?? 0;

            if (wait > 0) {
                soonest = Math.min(soonest, wait);
                break;
            }

            this.startTransfer(unit.job, unit.part, unit.signed);
        }

        if (soonest !== Infinity) {
            this.wakeIn(soonest);
        }
    }

    private nextUnit(
        now: number,
    ): { job: Job; part: number; signed: SignedUrl } | null {
        for (const job of this.jobs) {
            if (job.state !== 'uploading' || job.wakeAt > now) {
                continue;
            }

            if (job.multipart === null) {
                if (
                    job.single !== null &&
                    !job.sent &&
                    !job.xhrs.has(0) &&
                    !isExpiring(job.single.expires_at, now, EXPIRY_MARGIN_MS)
                ) {
                    return { job, part: 0, signed: job.single };
                }

                continue;
            }

            const multipart = job.multipart;

            if (!multipart.reconciled || multipart.completing) {
                continue;
            }

            const part = nextPart(
                multipart.partCount,
                new Set(multipart.stored.keys()),
                new Set(job.xhrs.keys()),
                new Map(
                    [...multipart.signed].map(([number, signed]) => [
                        number,
                        signed.expires_at,
                    ]),
                ),
                now,
                EXPIRY_MARGIN_MS,
            );

            if (part !== null) {
                return {
                    job,
                    part,
                    signed: multipart.signed.get(part) as SignedUrl,
                };
            }
        }

        return null;
    }

    private advanceMultipart(job: Job, now: number): void {
        const multipart = job.multipart as Multipart;

        if (!multipart.reconciled) {
            if (!job.checking) {
                void this.check(job);
            }

            return;
        }

        if (multipart.stored.size === multipart.partCount) {
            if (multipart.completing || job.xhrs.size > 0) {
                return;
            }

            if (
                job.resumed &&
                multipart.sentSinceCheck &&
                multipart.confirmations < MAX_CONFIRMATIONS
            ) {
                // Another device may be sending it too: see that what is stored is still this file's.
                multipart.confirmations += 1;
                multipart.reconciled = false;

                if (!job.checking) {
                    void this.check(job);
                }

                return;
            }

            void this.completeMultipart(job);

            return;
        }

        if (multipart.signing) {
            return;
        }

        const wanted = partsToSign(
            multipart.partCount,
            new Set(multipart.stored.keys()),
            new Set(job.xhrs.keys()),
            new Map(
                [...multipart.signed].map(([number, signed]) => [
                    number,
                    signed.expires_at,
                ]),
            ),
            now,
            EXPIRY_MARGIN_MS,
            SIGN_BATCH,
        );
        // Ask once the signed parts in hand run low, not for every part.
        const ready = [...multipart.signed.keys()].filter(
            (part) =>
                !multipart.stored.has(part) &&
                !job.xhrs.has(part) &&
                !isExpiring(
                    (multipart.signed.get(part) as SignedUrl).expires_at,
                    now,
                    EXPIRY_MARGIN_MS,
                ),
        ).length;

        if (wanted.length > 0 && ready < MAX_TRANSFERS) {
            void this.sign(job, wanted);
        }
    }

    // ---- internals: API calls ----------------------------------------------

    /** One API call through the paced queue; answers once it is settled, never throws. */
    private api(
        method: 'GET' | 'POST',
        url: string,
        body: object,
        key: string = this.deps.newKey(),
        background = false,
    ): Promise<ApiOutcome> {
        return new Promise((resolve) => {
            this.apiQueue.push({
                method,
                url,
                body,
                key,
                attempts: 0,
                background,
                resolve,
            });
            this.runApi();
        });
    }

    private runApi(): void {
        if (this.apiBusy || this.apiQueue.length === 0) {
            return;
        }

        const wait = this.apiBudget.take(this.deps.now());

        if (wait > 0) {
            this.deps.setTimeout(() => this.runApi(), wait);

            return;
        }

        const next = this.apiQueue.findIndex((queued) => !queued.background);
        const [task] = this.apiQueue.splice(Math.max(0, next), 1);
        this.apiBusy = true;
        task.attempts += 1;

        void this.send(task).then(({ outcome, retryAfter }) => {
            this.apiBusy = false;
            const throttled = outcome.status === 429;
            const transient =
                outcome.status === 0 ||
                outcome.status === 408 ||
                outcome.status >= 500;

            if (
                (throttled && task.attempts < MAX_THROTTLED_ATTEMPTS) ||
                (transient && task.attempts < MAX_API_ATTEMPTS)
            ) {
                const delay = retryDelayMs(
                    task.attempts,
                    retryAfter,
                    this.deps.random(),
                );
                this.apiBudget.block(this.deps.now() + delay);
                this.apiQueue.unshift(task);
                this.deps.setTimeout(() => this.runApi(), delay);

                return;
            }

            task.resolve(outcome);
            this.runApi();
        });
    }

    private async send(
        task: ApiTask,
    ): Promise<{ outcome: ApiOutcome; retryAfter: number | null }> {
        let response: Response;

        try {
            response = await this.deps.fetch(task.url, {
                method: task.method,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    ...(task.method === 'GET'
                        ? {}
                        : {
                              'Content-Type': 'application/json',
                              'Idempotency-Key': task.key,
                          }),
                    ...xsrfHeader(),
                },
                body:
                    task.method === 'GET'
                        ? undefined
                        : JSON.stringify(task.body),
            });
        } catch {
            return {
                outcome: {
                    ok: false,
                    status: 0,
                    data: null,
                    message: 'SVC could not be reached.',
                    errors: {},
                },
                retryAfter: null,
            };
        }

        let payload: unknown = null;

        try {
            payload = await response.json();
        } catch {
            payload = null;
        }

        const record = isRecord(payload) ? payload : {};
        const errors = isRecord(record.errors)
            ? (Object.fromEntries(
                  Object.entries(record.errors).map(([field, messages]) => [
                      field,
                      Array.isArray(messages)
                          ? messages.filter(
                                (message): message is string =>
                                    typeof message === 'string',
                            )
                          : [],
                  ]),
              ) as Record<string, string[]>)
            : {};
        const first = Object.values(errors)[0]?.[0];

        return {
            outcome: {
                ok: response.ok && payload !== null,
                status: response.ok && payload === null ? 0 : response.status,
                data: 'data' in record ? record.data : null,
                message:
                    first ??
                    (typeof record.message === 'string' && record.message !== ''
                        ? record.message
                        : failureMessage(response.status)),
                errors,
            },
            retryAfter: parseRetryAfter(
                response.headers.get('Retry-After'),
                this.deps.now(),
            ),
        };
    }

    private async declare(group: Group): Promise<void> {
        group.jobs = group.jobs.filter((job) => job.state !== 'canceled');

        if (group.jobs.length === 0) {
            group.declared = true;

            return;
        }

        group.busy = true;
        group.body ??= group.resumed
            ? { files: group.jobs.map((job) => job.serverId) }
            : {
                  root_name: group.rootName,
                  ...(group.commentId === null
                      ? {}
                      : { comment: group.commentId }),
                  files: group.jobs.map((job) => ({
                      relative_path: job.relativePath,
                      bytes: job.file.size,
                      media_type: job.file.type === '' ? null : job.file.type,
                  })),
              };
        const outcome = await this.api(
            'POST',
            declarationUrl(group),
            group.body,
            group.key,
        );
        group.busy = false;

        if (!outcome.ok && group.resumed) {
            group.declared = true;

            for (const job of group.jobs) {
                if (job.state !== 'canceled') {
                    this.endResume(job, outcome.message, false);
                }
            }

            this.changed();

            return;
        }

        if (!outcome.ok) {
            this.refuseDeclaration(group, outcome);
            this.changed();

            return;
        }

        group.declared = true;
        this.applyDeclaration(group, outcome.data, true);
        this.changed();
    }

    /** Ask again for the same files (a declaration, by replaying its key): fresh URLs for the ones still pending. */
    private async refresh(group: Group): Promise<void> {
        if (group.body === null) {
            return;
        }

        group.busy = true;
        const outcome = await this.api(
            'POST',
            declarationUrl(group),
            group.body,
            group.key,
        );
        group.busy = false;

        if (outcome.ok) {
            this.applyDeclaration(group, outcome.data, false);
        } else {
            for (const job of group.jobs) {
                if (
                    job.state === 'uploading' &&
                    job.multipart === null &&
                    !job.sent
                ) {
                    this.fail(job, outcome.message, true);
                }
            }
        }

        this.changed();
    }

    private refuseDeclaration(group: Group, outcome: ApiOutcome): void {
        // A refusal naming files (a bad path, a file too large) fails those files and
        // declares the rest again under a new key; any other refusal fails the page.
        const named = new Set<number>();

        for (const [field, messages] of Object.entries(outcome.errors)) {
            const match = /^files\.(\d+)\./.exec(field);

            if (match !== null && outcome.status === 422) {
                const index = Number(match[1]);
                const job = group.jobs[index];

                if (job !== undefined) {
                    named.add(index);
                    this.fail(job, messages[0] ?? outcome.message, true);
                }
            }
        }

        if (named.size > 0) {
            const rest = group.jobs.filter(
                (job, index) => !named.has(index) && job.state === 'queued',
            );
            group.jobs = [];
            group.declared = true;

            if (rest.length > 0) {
                this.queueForDeclaration(group.target, rest);
            }

            return;
        }

        group.declared = true;

        for (const job of group.jobs) {
            if (job.state === 'queued') {
                this.fail(
                    job,
                    outcome.status === 404
                        ? 'Files can no longer be added to this request.'
                        : outcome.message,
                    true,
                );
            }
        }
    }

    private applyDeclaration(
        group: Group,
        data: unknown,
        first: boolean,
    ): void {
        const files =
            isRecord(data) && Array.isArray(data.files)
                ? (data.files as DeclaredFileAnswer[])
                : [];

        // A resumed page answers only for the files that are still this person's to finish.
        const byId = new Map(files.map((file) => [file.id, file]));

        group.jobs.forEach((job, index) => {
            if (job.group !== group) {
                // Declared again since, under another id.
                return;
            }

            const answer = group.resumed
                ? byId.get(job.serverId ?? '')
                : files[index];

            if (group.resumed && first) {
                this.applyResumption(job, answer);

                return;
            }

            const closed =
                answer === undefined ||
                (answer.state !== 'available' &&
                    answer.upload === null &&
                    answer.multipart === null);

            if (
                !first &&
                closed &&
                job.state === 'uploading' &&
                job.multipart === null &&
                !job.sent
            ) {
                this.fail(job, 'This upload is no longer open.', true);

                return;
            }

            if (answer === undefined) {
                if (first) {
                    this.fail(job, 'SVC did not answer for this file.', true);
                }

                return;
            }

            if (first) {
                job.serverId = answer.id;
                job.completeUrl = answer.complete_url;
                job.abortUrl = answer.abort_url;
                job.statusUrl = answer.status_url;
                this.claim(answer.id);
            }

            if (job.state === 'canceled') {
                if (first) {
                    void this.api('POST', answer.abort_url, {}).then(() => {
                        this.settle(answer.id);
                        this.publishResume();
                    });
                }

                return;
            }

            if (answer.state === 'available') {
                job.sent = true;
                this.finish(job);

                return;
            }

            if (answer.multipart !== null && first) {
                job.multipart = {
                    partSize: answer.multipart.part_size,
                    partCount: answer.multipart.part_count,
                    partsUrl: answer.multipart.parts_url,
                    stored: new Map(),
                    signed: new Map(),
                    signing: false,
                    completing: false,
                    sentSinceCheck: false,
                    confirmations: 0,
                    reconciled: true,
                };
            }

            if (answer.upload !== null) {
                job.single = answer.upload;
            }

            if (job.multipart === null && job.single === null) {
                this.fail(job, 'This upload is no longer open.', true);

                return;
            }

            if (first && job.state === 'queued') {
                job.state = 'uploading';
            } else if (first && job.state === 'paused') {
                job.resumeTo = 'uploading';
            }
        });

        if (first) {
            this.publishResume();
        }
    }

    /** What SVC says of an unfinished upload being taken up: how to go on with it, or that it is over. */
    private applyResumption(
        job: Job,
        answer: DeclaredFileAnswer | undefined,
    ): void {
        if (job.state === 'canceled') {
            return;
        }

        if (answer?.state === 'available') {
            this.endResume(job, FINISHED_SINCE, true);
            this.announce(job.requestId);

            return;
        }

        if (
            answer === undefined ||
            (answer.upload === null && answer.multipart === null)
        ) {
            this.refuseClosed(job);

            return;
        }

        job.completeUrl = answer.complete_url;
        job.abortUrl = answer.abort_url;
        job.statusUrl = answer.status_url;
        job.single = answer.upload;

        if (answer.multipart !== null) {
            job.multipart = {
                partSize: answer.multipart.part_size,
                partCount: answer.multipart.part_count,
                partsUrl: answer.multipart.parts_url,
                stored: new Map(),
                signed: new Map(),
                signing: false,
                completing: false,
                sentSinceCheck: false,
                confirmations: 0,
                reconciled: false,
            };
        }

        // A small file with no hash to compare is sent whole, over whatever arrived before.
        job.accepted = job.multipart === null && job.sha256 === null;
        const next: UploadState = job.accepted ? 'uploading' : 'checking';

        if (job.state === 'paused') {
            job.resumeTo = next;
        } else {
            job.state = next;
        }
    }

    private async sign(job: Job, parts: number[]): Promise<void> {
        const multipart = job.multipart as Multipart;
        multipart.signing = true;
        const outcome = await this.api('POST', multipart.partsUrl, { parts });
        multipart.signing = false;

        if (job.state === 'canceled') {
            return;
        }

        if (!outcome.ok) {
            this.fail(job, outcome.message, outcome.status === 404);
            this.changed();

            return;
        }

        const signed =
            isRecord(outcome.data) && Array.isArray(outcome.data.parts)
                ? (outcome.data.parts as SignedUrl[])
                : [];

        for (const transfer of signed) {
            if (typeof transfer.part === 'number') {
                multipart.signed.set(transfer.part, transfer);
            }
        }

        this.changed();
    }

    /** The upload is over, but the file is in hand: Retry declares it afresh, with what it belonged to. */
    private refuseClosed(job: Job): void {
        job.accepted = true;
        this.fail(job, NO_LONGER_OPEN, true);
    }

    /**
     * Ask SVC where an upload stands, so only what storage lacks is sent again,
     * and compare the file with any stored part this tab did not send. The
     * first check of a resumed file also decides whether it is the same file:
     * one difference and nothing of it is sent.
     */
    private async check(job: Job): Promise<void> {
        job.checking = true;
        await this.checkAgainstStorage(job);
        job.checking = false;
        this.changed();
    }

    private async checkAgainstStorage(job: Job): Promise<void> {
        const multipart = job.multipart;
        let held: StoredPart[] = [];
        let comparable = false;

        if (multipart !== null) {
            const outcome = await this.api('GET', job.statusUrl as string, {});

            if (!isBeingChecked(job)) {
                return;
            }

            const data = isRecord(outcome.data) ? outcome.data : null;

            if (!outcome.ok || data === null) {
                if (job.accepted) {
                    this.fail(job, outcome.message, outcome.status === 404);
                } else if (outcome.status === 404) {
                    this.refuseClosed(job);
                } else {
                    this.endResume(job, outcome.message, false);
                }

                return;
            }

            if (data.state === 'available') {
                if (job.accepted) {
                    this.finish(job);
                } else {
                    this.endResume(job, FINISHED_SINCE, true);
                    this.announce(job.requestId);
                }

                return;
            }

            if (data.state !== 'uploading' || !isRecord(data.multipart)) {
                if (data.state === 'uploading') {
                    // Storage no longer holds it, so nothing can finish it: clear the record away.
                    void this.api(
                        'POST',
                        job.abortUrl as string,
                        {},
                        this.deps.newKey(),
                        true,
                    );
                }

                this.refuseClosed(job);

                return;
            }

            comparable = data.multipart.part_tag_digest === 'md5';
            // A part counts only whole: a short one is sent again.
            held = (
                Array.isArray(data.multipart.parts)
                    ? (data.multipart.parts as StoredPart[])
                    : []
            ).filter(
                (part) =>
                    part.bytes ===
                    partBytes(job.file.size, multipart.partSize, part.part),
            );
        }

        const unknown = held.filter(
            (part) => job.known.get(part.part) !== bareTag(part.etag),
        );
        const compared = comparable
            ? unknown.filter((part) =>
                  /^[0-9a-f]{32}$/i.test(bareTag(part.etag)),
              )
            : [];
        const plan: FileCheckPlan = {
            partSize: multipart?.partSize ?? job.file.size,
            parts: compared.map((part) => ({
                part: part.part,
                md5: bareTag(part.etag),
            })),
            sha256: job.accepted ? null : job.sha256,
        };
        let result: FileCheckResult = { mismatched: [], sha256Matches: true };

        if (plan.parts.length > 0 || plan.sha256 !== null) {
            const read = await this.compare(job, plan);

            if (read === 'stopped' || !isBeingChecked(job)) {
                return;
            }

            if (read === 'unreadable') {
                if (job.accepted) {
                    this.fail(job, UNREADABLE);
                } else {
                    this.endResume(job, UNREADABLE, false);
                }

                return;
            }

            result = read;
        }

        if (
            !job.accepted &&
            (result.mismatched.length > 0 || !result.sha256Matches)
        ) {
            this.endResume(job, NOT_THE_FILE, false);

            return;
        }

        job.accepted = true;

        if (job.state === 'checking') {
            job.state = 'uploading';
        }

        if (multipart === null) {
            return;
        }

        // Tags that prove nothing are taken on trust only for a file that was
        // declared here, or whose declared sha256 has just been matched.
        const trusting = !job.resumed || job.sha256 !== null;
        const proven = new Set(
            compared
                .map((part) => part.part)
                .filter((part) => !result.mismatched.includes(part)),
        );
        const opaque = new Set(
            unknown
                .filter((part) => !compared.includes(part))
                .map((part) => part.part),
        );
        multipart.stored.clear();

        for (const { part, etag } of held) {
            if (
                job.known.get(part) === bareTag(etag) ||
                proven.has(part) ||
                (opaque.has(part) && trusting)
            ) {
                multipart.stored.set(part, etag);
                job.known.set(part, bareTag(etag));
            }
        }

        multipart.sentSinceCheck = false;
        multipart.reconciled = true;
    }

    /** Read the file against `plan`, one file at a time across every upload. */
    private async compare(
        job: Job,
        plan: FileCheckPlan,
    ): Promise<FileCheckResult | 'stopped' | 'unreadable'> {
        const abort = new AbortController();
        job.checkAbort = abort;
        job.checkedBytes = 0;
        job.checkTotal = checkBytes(job.file.size, plan);
        const before = this.checkTurn;
        let done = () => {};
        this.checkTurn = new Promise((resolve) => {
            done = resolve;
        });
        await before;

        try {
            if (abort.signal.aborted) {
                return 'stopped';
            }

            return await this.deps.checkFile(
                job.file,
                plan,
                !job.accepted,
                (bytes) => {
                    job.checkedBytes = bytes;
                    this.progressed();
                },
                abort.signal,
            );
        } catch {
            return abort.signal.aborted ? 'stopped' : 'unreadable';
        } finally {
            job.checkAbort = null;
            done();
        }
    }

    private async completeMultipart(job: Job): Promise<void> {
        const multipart = job.multipart as Multipart;
        multipart.completing = true;
        job.state = 'completing';
        this.publish();
        const parts = [...multipart.stored.entries()]
            .sort(([a], [b]) => a - b)
            .map(([part, etag]) => ({ part, etag }));
        const outcome = await this.api('POST', job.completeUrl as string, {
            parts,
        });
        multipart.completing = false;

        if (outcome.ok) {
            job.sent = true;
            this.finish(job);
        } else {
            // Whether the upload is still open is asked on retry.
            multipart.reconciled = false;
            this.fail(job, outcome.message, outcome.status === 404);
        }

        this.changed();
    }

    private queueCompletion(job: Job): void {
        this.completionQueue.push(job);
        this.completionSince.set(job, this.deps.now());
    }

    /**
     * Finish what has been sent, a full page at a time. A partial page goes
     * once nothing more of its request is on its way, or once its oldest file
     * has waited {@see COMPLETION_WAIT_MS}.
     */
    private flushCompletions(): void {
        const now = this.deps.now();
        const byRequest = new Map<string, Job[]>();

        for (const job of this.completionQueue) {
            byRequest.set(job.requestId, [
                ...(byRequest.get(job.requestId) ?? []),
                job,
            ]);
        }

        let nextDue = Infinity;

        for (const [requestId, queued] of byRequest) {
            const target = this.targets.get(requestId);

            if (target === null || target === undefined) {
                continue;
            }

            const size = target.limits.max_files_per_completion;
            // More small files of this request are still on their way: let them join.
            const more = this.jobs.some(
                (job) =>
                    job.requestId === requestId &&
                    job.multipart === null &&
                    !job.sent &&
                    (job.state === 'uploading' || job.state === 'queued'),
            );

            for (const page of chunk(queued, size)) {
                const oldest = Math.min(
                    ...page.map((job) => this.completionSince.get(job) ?? now),
                );
                const due = oldest + COMPLETION_WAIT_MS;

                if (page.length < size && more && due > now) {
                    nextDue = Math.min(nextDue, due);
                    continue;
                }

                this.completionQueue = this.completionQueue.filter(
                    (job) => !page.includes(job),
                );

                for (const job of page) {
                    this.completionSince.delete(job);
                }

                void this.completeBatch(target, page);
            }
        }

        if (
            nextDue !== Infinity &&
            (this.completionTimer === null || nextDue < this.completionTimerAt)
        ) {
            this.completionTimerAt = nextDue;
            this.completionTimer = this.deps.setTimeout(() => {
                this.completionTimer = null;
                this.flushCompletions();
            }, nextDue - now);
        }
    }

    private async completeBatch(
        target: UploadTarget,
        jobs: Job[],
    ): Promise<void> {
        const outcome = await this.api('POST', target.completeBatchUrl, {
            files: jobs.map((job) => job.serverId),
        });

        if (!outcome.ok) {
            for (const job of jobs) {
                if (job.state === 'completing') {
                    this.fail(job, outcome.message);
                }
            }

            this.changed();

            return;
        }

        const data = isRecord(outcome.data) ? outcome.data : {};
        const settled = new Map<
            string,
            { state: string; error: string | null }
        >();

        for (const entry of Array.isArray(data.files) ? data.files : []) {
            if (isRecord(entry) && typeof entry.id === 'string') {
                settled.set(entry.id, {
                    state: String(entry.state),
                    error: typeof entry.error === 'string' ? entry.error : null,
                });
            }
        }

        for (const job of jobs) {
            if (job.state !== 'completing') {
                continue;
            }

            const result = settled.get(job.serverId as string);

            if (
                result !== undefined &&
                result.error === null &&
                result.state === 'available'
            ) {
                this.finish(job);
            } else {
                this.fail(
                    job,
                    result?.error ??
                        'This upload is no longer open. Retry to send the file again.',
                    true,
                );
            }
        }

        this.changed();
    }

    // ---- internals: transfers ----------------------------------------------

    private startTransfer(job: Job, part: number, signed: SignedUrl): void {
        const xhr = this.deps.createXhr();
        const multipart = job.multipart;
        const body =
            multipart === null
                ? job.file
                : job.file.slice(
                      (part - 1) * multipart.partSize,
                      (part - 1) * multipart.partSize +
                          partBytes(job.file.size, multipart.partSize, part),
                  );
        job.xhrs.set(part, xhr);
        job.inFlight.set(part, 0);
        xhr.open('PUT', signed.url);

        for (const [name, value] of Object.entries(signed.headers ?? {})) {
            xhr.setRequestHeader(name, value);
        }

        xhr.upload.onprogress = (event) => {
            job.inFlight.set(part, event.loaded);
            this.progressed();
        };
        xhr.onload = () =>
            this.transferEnded(
                job,
                part,
                xhr.status,
                xhr.getResponseHeader('ETag'),
                xhr.getResponseHeader('Retry-After'),
            );
        xhr.onerror = () => this.transferEnded(job, part, 0, null, null);
        xhr.send(body);
        this.publish();
    }

    private transferEnded(
        job: Job,
        part: number,
        status: number,
        etag: string | null,
        retryAfterHeader: string | null,
    ): void {
        job.xhrs.delete(part);
        job.inFlight.delete(part);

        if (job.state !== 'uploading') {
            this.changed();

            return;
        }

        const now = this.deps.now();

        if (status >= 200 && status < 300) {
            job.attempts = 0;

            if (job.multipart === null) {
                job.sent = true;
                job.state = 'completing';
                this.queueCompletion(job);
            } else if (etag === null || etag === '') {
                this.fail(
                    job,
                    'Storage did not confirm a part of this file (no ETag). The bucket must expose the ETag header to this site.',
                );
            } else {
                job.multipart.stored.set(part, etag);
                job.multipart.sentSinceCheck = true;
                job.known.set(part, bareTag(etag));
            }
        } else if (status === 429) {
            const delay = retryDelayMs(
                job.attempts + 1,
                parseRetryAfter(retryAfterHeader, now),
                this.deps.random(),
            );
            this.transferBudget?.block(now + delay);
            job.wakeAt = now + delay;
        } else if (status === 403 || status === 401) {
            // A signature that expired on the way, or was refused: sign again.
            job.attempts += 1;

            if (job.attempts >= MAX_TRANSFER_ATTEMPTS) {
                this.fail(
                    job,
                    'Storage refused the upload link.',
                    job.multipart === null,
                );
            } else if (job.multipart === null) {
                if (job.single !== null) {
                    job.single = {
                        ...job.single,
                        expires_at: new Date(0).toISOString(),
                    };
                }
            } else {
                job.multipart.signed.delete(part);
            }
        } else if (status === 404 || status === 410 || status === 413) {
            if (job.multipart === null || status === 413) {
                this.fail(
                    job,
                    status === 413
                        ? 'The file changed size since it was chosen. Retry to send it as it is now.'
                        : 'This upload is no longer open. Retry to send the file again.',
                    true,
                );
            } else {
                job.multipart.reconciled = false;
            }
        } else {
            job.attempts += 1;

            if (job.attempts >= MAX_TRANSFER_ATTEMPTS) {
                this.fail(
                    job,
                    'The connection to storage kept failing. Retry when the connection is back.',
                );
            } else {
                job.wakeAt =
                    now + retryDelayMs(job.attempts, null, this.deps.random());
            }
        }

        this.changed();
    }
}

function declarationUrl(group: Group): string {
    return group.resumed ? group.target.resumeUrl : group.target.declareUrl;
}

/** An entity tag without its quotes: storage lists it with them, some answers without. */
function bareTag(etag: string): string {
    return etag.trim().replace(/^"|"$/g, '');
}

function isBeingChecked(job: Job): boolean {
    return job.state === 'uploading' || job.state === 'checking';
}

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null;
}

function failureMessage(status: number): string {
    switch (status) {
        case 401:
        case 419:
            return 'Your session has expired. Reload the page and sign in again.';
        case 403:
            return 'You do not have permission to add files here.';
        case 404:
            return 'This upload is no longer available.';
        case 429:
            return 'SVC is busy with this many uploads. Retry in a minute.';
        default:
            return 'The upload could not be completed.';
    }
}

function browserDeps(): UploadDeps {
    return {
        fetch: (...args) => fetch(...args),
        createXhr: () => new XMLHttpRequest(),
        now: () => Date.now(),
        random: () => Math.random(),
        setTimeout: (callback, ms) => window.setTimeout(callback, ms),
        newKey: newIdempotencyKey,
        checkFile: checkFileInWorker,
        locks: browserTabLocks(),
    };
}

let engine: UploadEngine | null = null;

/** The page-independent uploader every request page shares. */
export function requestUploads(): UploadEngine {
    engine ??= new UploadEngine(browserDeps());

    return engine;
}

/** Tests only: start from an empty uploader, or one with these dependencies. */
export function resetRequestUploads(deps?: UploadDeps): UploadEngine {
    engine = deps === undefined ? null : new UploadEngine(deps);

    return engine ?? requestUploads();
}
