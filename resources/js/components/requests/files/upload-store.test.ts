import { describe, expect, it } from 'vitest';
import { checkFile } from './file-check';
import type { PickedFile, UploadLimits } from './upload-plan';
import { COMPLETION_WAIT_MS, UploadEngine } from './upload-store';
import type { UploadTarget } from './upload-store';

/**
 * The uploader against a fake API, fake storage and a fake clock: what it
 * asks SVC for, in what batches, and what it does when told to wait or fails.
 */

const START = Date.parse('2026-12-15T12:00:00Z');
const BASE = '/api/v1/workspaces/w/requests/r';

type Call = { method: string; url: string; body: unknown; key: string | null };
type Reply = {
    status: number;
    body?: unknown;
    headers?: Record<string, string>;
};

class FakeXhr {
    status = 0;
    method = '';
    url = '';
    body: Blob | null = null;
    aborted = false;
    headers: Record<string, string> = {};
    responseHeaders: Record<string, string> = {};
    upload: { onprogress: ((event: { loaded: number }) => void) | null } = {
        onprogress: null,
    };
    onload: (() => void) | null = null;
    onerror: (() => void) | null = null;

    constructor(
        private readonly opened: FakeXhr[],
        private readonly autoRespond: boolean,
        private readonly now: () => number,
    ) {}

    sentAt = 0;

    open(method: string, url: string) {
        this.method = method;
        this.url = url;
    }

    setRequestHeader(name: string, value: string) {
        this.headers[name] = value;
    }

    send(body: Blob) {
        this.body = body;
        this.sentAt = this.now();
        this.opened.push(this);

        if (this.autoRespond) {
            queueMicrotask(() => this.respond(200, { ETag: '"e"' }));
        }
    }

    abort() {
        this.aborted = true;
    }

    getResponseHeader(name: string): string | null {
        return this.responseHeaders[name] ?? null;
    }

    respond(status: number, headers: Record<string, string> = {}) {
        this.status = status;
        this.responseHeaders = headers;
        this.onload?.();
    }
}

function harness(
    handle: (call: Call, harness: { now: number }) => Reply | undefined,
    { autoRespond = false }: { autoRespond?: boolean } = {},
) {
    const calls: Call[] = [];
    const xhrs: FakeXhr[] = [];
    const timers: { at: number; run: () => void }[] = [];
    const clock = { now: START };
    let keys = 0;

    const engine = new UploadEngine({
        fetch: (async (input: RequestInfo | URL, init?: RequestInit) => {
            const headers = (init?.headers ?? {}) as Record<string, string>;
            const call: Call = {
                method: init?.method ?? 'GET',
                url:
                    input instanceof Request
                        ? input.url
                        : input instanceof URL
                          ? input.href
                          : input,
                body:
                    typeof init?.body === 'string'
                        ? JSON.parse(init.body)
                        : null,
                key: headers['Idempotency-Key'] ?? null,
            };
            calls.push(call);
            const reply = handle(call, clock) ?? { status: 500, body: {} };

            return new Response(JSON.stringify(reply.body ?? {}), {
                status: reply.status,
                headers: reply.headers,
            });
        }) as typeof fetch,
        createXhr: () =>
            new FakeXhr(
                xhrs,
                autoRespond,
                () => clock.now,
            ) as unknown as XMLHttpRequest,
        now: () => clock.now,
        random: () => 0.5,
        setTimeout: (run, ms) => {
            timers.push({ at: clock.now + ms, run });

            return timers.length;
        },
        newKey: () => `key-${++keys}`,
        checkFile,
        locks: null,
    });

    async function settle() {
        for (let i = 0; i < 5; i += 1) {
            await new Promise((resolve) => setTimeout(resolve, 0));
        }
    }

    /** Move the clock on, running every timer that comes due on the way. */
    async function advance(ms: number) {
        const until = clock.now + ms;

        for (;;) {
            await settle();
            const due = timers
                .filter((timer) => timer.at <= until)
                .sort((a, b) => a.at - b.at)[0];

            if (due === undefined) {
                break;
            }

            timers.splice(timers.indexOf(due), 1);
            clock.now = Math.max(clock.now, due.at);
            due.run();
        }

        clock.now = until;
        await settle();
    }

    const open = () =>
        xhrs.filter(
            (xhr) => xhr.onload !== null && xhr.status === 0 && !xhr.aborted,
        );

    return { engine, calls, xhrs, open, advance, settle, clock };
}

function limits(overrides: Partial<UploadLimits> = {}): UploadLimits {
    return {
        max_file_bytes: 1_000_000,
        max_files_per_declaration: 1000,
        max_files_per_completion: 100,
        api_calls_per_minute: 30,
        transfers_per_minute: 450,
        ...overrides,
    };
}

function target(overrides: Partial<UploadLimits> = {}): UploadTarget {
    return {
        requestId: 'r',
        label: 'REQ-0001',
        declareUrl: `${BASE}/uploads`,
        completeBatchUrl: `${BASE}/uploads/complete`,
        resumeUrl: `${BASE}/uploads/resume`,
        limits: limits(overrides),
    };
}

function files(
    count: number,
    bytes = 10,
    folder = 'synthetic-folder',
): PickedFile[] {
    return Array.from({ length: count }, (_, index) => ({
        file: new File([new Uint8Array(bytes)], `file-${index}.txt`),
        relativePath: `${folder}/file-${index}.txt`,
    }));
}

/** A declaration answer: every file small, uploading, with a PUT URL good for an hour. */
function declared(
    body: unknown,
    now: number,
    multipart: (
        index: number,
    ) => { part_size: number; part_count: number } | null = () => null,
) {
    const list = (body as { files: { relative_path: string }[] }).files;

    return {
        status: 201,
        body: {
            data: {
                files: list.map((_, index) => {
                    const id = `f${index}`;
                    const parts = multipart(index);

                    return {
                        id,
                        state: 'uploading',
                        upload:
                            parts === null
                                ? {
                                      method: 'PUT',
                                      url: `https://store.test/put/${id}`,
                                      headers: { 'Content-Type': 'text/plain' },
                                      expires_at: new Date(
                                          now + 3_600_000,
                                      ).toISOString(),
                                  }
                                : null,
                        multipart:
                            parts === null
                                ? null
                                : {
                                      ...parts,
                                      parts_url: `${BASE}/uploads/${id}/parts`,
                                  },
                        complete_url: `${BASE}/uploads/${id}/complete`,
                        abort_url: `${BASE}/uploads/${id}/abort`,
                        status_url: `${BASE}/uploads/${id}`,
                    };
                }),
            },
        },
    };
}

function completedBatch(body: unknown) {
    return {
        status: 200,
        body: {
            data: {
                files: (body as { files: string[] }).files.map((id) => ({
                    id,
                    state: 'available',
                    error: null,
                })),
                missing: [],
            },
        },
    };
}

describe('upload engine', () => {
    it('sends a 1,000-file folder with one declaration and ten batch completions', async () => {
        const h = harness(
            (call, clock) => {
                if (call.url === `${BASE}/uploads`) {
                    return declared(call.body, clock.now);
                }

                if (call.url === `${BASE}/uploads/complete`) {
                    return completedBatch(call.body);
                }

                return undefined;
            },
            { autoRespond: true },
        );

        h.engine.add(target(), files(1000), { rootName: 'synthetic-folder' });
        let maxOpen = 0;
        h.engine.subscribe(() => {
            maxOpen = Math.max(maxOpen, h.open().length);
        });
        await h.advance(150_000);

        // 1,000 transfers at 450 a minute after a burst of 75: about two minutes.
        expect(h.engine.hasActive()).toBe(false);
        expect(
            Math.max(...h.xhrs.map((xhr) => xhr.sentAt)) - START,
        ).toBeGreaterThan(120_000);

        const declares = h.calls.filter(
            (call) => call.url === `${BASE}/uploads`,
        );
        const completions = h.calls.filter(
            (call) => call.url === `${BASE}/uploads/complete`,
        );

        expect(declares).toHaveLength(1);
        expect(
            (declares[0].body as { root_name: string; files: unknown[] }).files,
        ).toHaveLength(1000);
        expect((declares[0].body as { root_name: string }).root_name).toBe(
            'synthetic-folder',
        );
        expect(completions).toHaveLength(10);
        expect(
            completions.every(
                (call) =>
                    (call.body as { files: string[] }).files.length === 100,
            ),
        ).toBe(true);
        expect(h.calls).toHaveLength(11);
        expect(h.xhrs).toHaveLength(1000);
        expect(maxOpen).toBeLessThanOrEqual(4);
        expect(
            h.engine.getSnapshot().every((view) => view.state === 'done'),
        ).toBe(true);
        // Storage got the signed headers, and every call carried a key of its own.
        expect(h.xhrs[0].method).toBe('PUT');
        expect(h.xhrs[0].headers).toEqual({ 'Content-Type': 'text/plain' });
        expect(new Set(h.calls.map((call) => call.key)).size).toBe(11);
    }, 60_000);

    it('waits out a 429 for its Retry-After and replays with the same key', async () => {
        let first = true;
        const h = harness((call, clock) => {
            if (call.url === `${BASE}/uploads`) {
                if (first) {
                    first = false;

                    return {
                        status: 429,
                        body: { message: 'Slow down.' },
                        headers: { 'Retry-After': '7' },
                    };
                }

                return declared(call.body, clock.now);
            }

            return undefined;
        });

        h.engine.add(target(), files(2));
        await h.advance(6000);
        expect(h.calls).toHaveLength(1);
        expect(h.engine.getSnapshot().map((view) => view.state)).toEqual([
            'queued',
            'queued',
        ]);

        // The block lifts at seven seconds; the allowance then starts empty (one call every two seconds).
        await h.advance(2500);
        expect(h.calls).toHaveLength(1);
        await h.advance(1000);
        expect(h.calls).toHaveLength(2);
        expect(h.calls[1].key).toBe(h.calls[0].key);
        expect(h.engine.getSnapshot().map((view) => view.state)).toEqual([
            'uploading',
            'uploading',
        ]);
    });

    it('fails the files a declaration refuses by index and declares the rest again under a new key', async () => {
        const h = harness((call, clock) => {
            if (call.url !== `${BASE}/uploads`) {
                return undefined;
            }

            const body = call.body as { files: { relative_path: string }[] };

            if (body.files.length === 3) {
                return {
                    status: 422,
                    body: {
                        message: 'The given data was invalid.',
                        errors: {
                            'files.1.relative_path': [
                                'That path is not allowed.',
                            ],
                        },
                    },
                };
            }

            return declared(call.body, clock.now);
        });

        h.engine.add(target(), files(3));
        await h.advance(10_000);

        const [a, b, c] = h.engine.getSnapshot();
        expect(b.state).toBe('failed');
        expect(b.error).toBe('That path is not allowed.');
        expect(b.canRetry).toBe(true);
        expect([a.state, c.state]).toEqual(['uploading', 'uploading']);
        expect(h.calls).toHaveLength(2);
        expect(h.calls[1].key).not.toBe(h.calls[0].key);
        expect(
            (
                h.calls[1].body as { files: { relative_path: string }[] }
            ).files.map((file) => file.relative_path),
        ).toEqual([
            'synthetic-folder/file-0.txt',
            'synthetic-folder/file-2.txt',
        ]);
    });

    it('sends a large file in signed parts and resumes with only the parts storage lacks', async () => {
        const h = harness((call, clock) => {
            if (call.url === `${BASE}/uploads`) {
                return declared(call.body, clock.now, () => ({
                    part_size: 4,
                    part_count: 3,
                }));
            }

            if (call.url === `${BASE}/uploads/f0/parts`) {
                return {
                    status: 200,
                    body: {
                        data: {
                            parts: (call.body as { parts: number[] }).parts.map(
                                (part) => ({
                                    part,
                                    method: 'PUT',
                                    url: `https://store.test/f0/${part}`,
                                    headers: {},
                                    expires_at: new Date(
                                        clock.now + 3_600_000,
                                    ).toISOString(),
                                }),
                            ),
                        },
                    },
                };
            }

            if (call.url === `${BASE}/uploads/f0` && call.method === 'GET') {
                // Part 1 whole, part 2 cut short by the pause.
                return {
                    status: 200,
                    body: {
                        data: {
                            id: 'f0',
                            state: 'uploading',
                            multipart: {
                                part_size: 4,
                                part_count: 3,
                                parts: [
                                    { part: 1, etag: '"p1"', bytes: 4 },
                                    { part: 2, etag: '"short"', bytes: 1 },
                                ],
                            },
                        },
                    },
                };
            }

            if (call.url === `${BASE}/uploads/f0/complete`) {
                return {
                    status: 200,
                    body: { data: { id: 'f0', state: 'available' } },
                };
            }

            return undefined;
        });

        h.engine.add(target(), files(1, 10));
        await h.advance(5000);

        const signCall = h.calls.find((call) => call.url.endsWith('/parts'));
        expect(signCall?.body).toEqual({ parts: [1, 2, 3] });
        expect(h.open().map((xhr) => xhr.url)).toEqual([
            'https://store.test/f0/1',
            'https://store.test/f0/2',
            'https://store.test/f0/3',
        ]);
        expect(h.open()[2].body?.size).toBe(2);

        h.open()[0].respond(200, { ETag: '"p1"' });
        const id = h.engine.getSnapshot()[0].id;
        h.engine.pause(id);
        await h.settle();
        expect(h.engine.getSnapshot()[0].state).toBe('paused');
        expect(h.xhrs.filter((xhr) => xhr.aborted)).toHaveLength(2);

        h.engine.resume(id);
        await h.advance(5000);
        expect(h.calls.filter((call) => call.method === 'GET')).toHaveLength(1);
        expect(h.open().map((xhr) => xhr.url)).toEqual([
            'https://store.test/f0/2',
            'https://store.test/f0/3',
        ]);

        h.open()[0].respond(200, { ETag: '"p2"' });
        h.open()[0].respond(200, { ETag: '"p3"' });
        await h.advance(5000);

        const complete = h.calls.find((call) =>
            call.url.endsWith('/f0/complete'),
        );
        expect(complete?.body).toEqual({
            parts: [
                { part: 1, etag: '"p1"' },
                { part: 2, etag: '"p2"' },
                { part: 3, etag: '"p3"' },
            ],
        });
        expect(h.engine.getSnapshot()[0].state).toBe('done');
    });

    it('fails a part storage answered without an ETag', async () => {
        const h = harness((call, clock) => {
            if (call.url === `${BASE}/uploads`) {
                return declared(call.body, clock.now, () => ({
                    part_size: 4,
                    part_count: 1,
                }));
            }

            if (call.url.endsWith('/parts')) {
                return {
                    status: 200,
                    body: {
                        data: {
                            parts: [
                                {
                                    part: 1,
                                    method: 'PUT',
                                    url: 'https://store.test/p',
                                    headers: {},
                                    expires_at: new Date(
                                        clock.now + 3_600_000,
                                    ).toISOString(),
                                },
                            ],
                        },
                    },
                };
            }

            return undefined;
        });

        h.engine.add(target(), files(1, 3));
        await h.advance(5000);
        h.open()[0].respond(200);
        await h.settle();

        const [view] = h.engine.getSnapshot();
        expect(view.state).toBe('failed');
        expect(view.error).toMatch(/no ETag/);
    });

    it('retries a transfer that failed on the way, with backoff, then gives up after five tries', async () => {
        const h = harness((call, clock) =>
            call.url === `${BASE}/uploads`
                ? declared(call.body, clock.now)
                : undefined,
        );

        h.engine.add(target(), files(1));
        await h.advance(1000);

        for (let attempt = 1; attempt <= 5; attempt += 1) {
            expect(h.open()).toHaveLength(1);
            h.open()[0].respond(503);
            await h.advance(60_000);
        }

        const [view] = h.engine.getSnapshot();
        expect(view.state).toBe('failed');
        expect(view.error).toMatch(/kept failing/);
        expect(h.xhrs).toHaveLength(5);

        // A retry sends the same declared file again; no new declaration.
        h.engine.retry(view.id);
        await h.advance(1000);
        expect(h.open()).toHaveLength(1);
        expect(h.calls).toHaveLength(1);
    });

    it('refreshes an expiring PUT URL by replaying the declaration with its key', async () => {
        let declares = 0;
        const h = harness((call, clock) => {
            if (call.url !== `${BASE}/uploads`) {
                return undefined;
            }

            declares += 1;
            const answer = declared(call.body, clock.now);

            if (declares === 1) {
                // Signed for only thirty seconds: inside the uploader's margin.
                answer.body.data.files[0].upload!.expires_at = new Date(
                    clock.now + 30_000,
                ).toISOString();
            }

            return answer;
        });

        h.engine.add(target(), files(1));
        await h.advance(5000);

        expect(h.calls).toHaveLength(2);
        expect(h.calls[1].key).toBe(h.calls[0].key);
        expect(h.calls[1].body).toEqual(h.calls[0].body);
        expect(h.open()).toHaveLength(1);
    });

    it('aborts a declared upload that is canceled', async () => {
        const h = harness((call, clock) => {
            if (call.url === `${BASE}/uploads`) {
                return declared(call.body, clock.now);
            }

            if (call.url.endsWith('/abort')) {
                return { status: 200, body: { data: {} } };
            }

            return undefined;
        });

        h.engine.add(target(), files(1));
        await h.advance(1000);
        const [view] = h.engine.getSnapshot();
        h.engine.cancel(view.id);
        await h.advance(5000);

        expect(h.xhrs[0].aborted).toBe(true);
        expect(h.calls.map((call) => call.url)).toEqual([
            `${BASE}/uploads`,
            `${BASE}/uploads/f0/abort`,
        ]);
        expect(h.engine.getSnapshot()[0].state).toBe('canceled');

        h.engine.clearFinished();
        expect(h.engine.getSnapshot()).toEqual([]);
    });

    it('holds files for a new request until its page says where they go, or that they cannot', async () => {
        const h = harness((call, clock) =>
            call.url === `${BASE}/uploads`
                ? declared(call.body, clock.now)
                : undefined,
        );

        h.engine.awaitRequest('r', 'REQ-0001', files(2), 'synthetic-folder');
        await h.advance(1000);
        expect(h.engine.getSnapshot().map((view) => view.state)).toEqual([
            'waiting',
            'waiting',
        ]);
        expect(h.engine.hasActive()).toBe(true);
        expect(h.calls).toHaveLength(0);

        h.engine.attach('r', target());
        await h.advance(1000);
        expect(h.calls).toHaveLength(1);
        expect((h.calls[0].body as { root_name: string }).root_name).toBe(
            'synthetic-folder',
        );

        h.engine.awaitRequest('other', 'REQ-0002', files(1), null);
        h.engine.attach('other', null);
        const refused = h.engine
            .getSnapshot()
            .find((view) => view.requestId === 'other');
        expect(refused?.state).toBe('failed');
        expect(refused?.error).toBe('Files cannot be added to this request.');
        expect(refused?.canRetry).toBe(false);
    });

    it('finishes a partial page once its oldest file has waited, while others are still going', async () => {
        const h = harness((call, clock) => {
            if (call.url === `${BASE}/uploads`) {
                return declared(call.body, clock.now);
            }

            if (call.url === `${BASE}/uploads/complete`) {
                return completedBatch(call.body);
            }

            return undefined;
        });

        h.engine.add(target(), files(3));
        await h.advance(1000);
        const [first, second] = h.open();
        first.respond(200);
        second.respond(200);
        await h.advance(COMPLETION_WAIT_MS - 1000);
        expect(
            h.calls.filter((call) => call.url.endsWith('/complete')),
        ).toHaveLength(0);

        await h.advance(1500);
        const completions = h.calls.filter((call) =>
            call.url.endsWith('/complete'),
        );
        expect(completions).toHaveLength(1);
        expect(completions[0].body).toEqual({ files: ['f0', 'f1'] });

        // The last one goes at once: nothing else of the request is on its way.
        h.open()[0].respond(200);
        await h.advance(2000);
        expect(
            h.calls.filter((call) => call.url.endsWith('/complete')),
        ).toHaveLength(2);
        expect(h.engine.getSnapshot().map((view) => view.state)).toEqual([
            'done',
            'done',
            'done',
        ]);
    });

    it('fails a file the batch completion reports an error for, with the reason', async () => {
        const h = harness((call, clock) => {
            if (call.url === `${BASE}/uploads`) {
                return declared(call.body, clock.now);
            }

            if (call.url === `${BASE}/uploads/complete`) {
                return {
                    status: 200,
                    body: {
                        data: {
                            files: [
                                {
                                    id: 'f0',
                                    state: 'failed',
                                    error: 'Storage holds 9 bytes; 10 were declared.',
                                },
                            ],
                            missing: [],
                        },
                    },
                };
            }

            return undefined;
        });

        h.engine.add(target(), files(1));
        await h.advance(1000);
        h.open()[0].respond(200);
        await h.advance(5000);

        const [view] = h.engine.getSnapshot();
        expect(view.state).toBe('failed');
        expect(view.error).toBe('Storage holds 9 bytes; 10 were declared.');

        // Retrying declares it afresh: the failed row cannot be reused.
        h.engine.retry(view.id);
        await h.advance(5000);
        expect(
            h.calls.filter((call) => call.url === `${BASE}/uploads`),
        ).toHaveLength(2);
    });

    it('declares files attached to a reply with its comment', async () => {
        const h = harness((call, clock) =>
            call.url === `${BASE}/uploads`
                ? declared(call.body, clock.now)
                : undefined,
        );

        h.engine.add(target(), files(1), { commentId: 'comment-1' });
        await h.advance(1000);

        expect(h.calls[0].body).toMatchObject({ comment: 'comment-1' });
    });
});
