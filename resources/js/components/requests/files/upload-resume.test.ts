import { createHash } from 'node:crypto';
import { describe, expect, it } from 'vitest';
import type { InterruptedUpload } from '@/types/request-files';
import type { CheckFile } from './check-in-worker';
import { checkFile } from './file-check';
import type { TabLocks } from './tab-locks';
import type { UploadLimits } from './upload-plan';
import { UploadEngine } from './upload-store';
import type { UploadTarget, UploadView } from './upload-store';

/**
 * Taking up an upload a reload cut off, against a storage that really keeps
 * the bytes: which parts are sent, that none is sent twice, that a file which
 * is not the one started sends nothing, and that what is finished is the file
 * that was picked.
 */

const BASE = '/api/v1/workspaces/w/requests/r';
const PART = 10;

const limits: UploadLimits = {
    max_file_bytes: 1_000_000,
    max_files_per_declaration: 2,
    max_files_per_completion: 100,
    api_calls_per_minute: 6000,
    transfers_per_minute: null,
};

const target: UploadTarget = {
    requestId: 'r',
    label: 'REQ-0001',
    declareUrl: `${BASE}/uploads`,
    completeBatchUrl: `${BASE}/uploads/complete`,
    resumeUrl: `${BASE}/uploads/resume`,
    limits,
};

const hex = (algorithm: 'md5' | 'sha256', bytes: Uint8Array) =>
    createHash(algorithm).update(bytes).digest('hex');

/** Bytes that differ from part to part. */
function content(length: number, seed = 0): Uint8Array<ArrayBuffer> {
    return Uint8Array.from(
        { length },
        (_, index) => (index * 7 + Math.floor(index / PART) + seed) % 251,
    );
}

function fileOf(bytes: Uint8Array<ArrayBuffer>, name = 'video.mov'): File {
    return new File([bytes], name);
}

interface Stored {
    state: 'pending' | 'uploading' | 'available' | 'failed' | 'deleted';
    bytes: number;
    /** Null for a small file; empty when nothing has arrived. */
    parts: Map<number, Uint8Array> | null;
    object: Uint8Array | null;
    /** Storage dropped the multipart upload behind an open row. */
    dropped: boolean;
}

interface Call {
    method: string;
    url: string;
    body: Record<string, unknown> | null;
}

/** SVC and its storage: uploads by id, signed URLs that name them, bytes as they arrive. */
class FakeServer {
    uploads = new Map<string, Stored>();
    calls: Call[] = [];
    puts: { id: string; part: number; bytes: number }[] = [];
    tagDigest: 'md5' | null = 'md5';
    private declared = 0;
    /** Runs before each call is answered; an answer replaces the usual one. */
    before: (url: string) => Response | null = () => null;
    /** Runs as each PUT arrives. */
    arrived: (id: string, part: number) => void = () => undefined;

    open(id: string, bytes: number, parts: Record<number, Uint8Array> | null) {
        this.uploads.set(id, {
            state: parts === null ? 'pending' : 'uploading',
            bytes,
            parts:
                parts === null
                    ? null
                    : new Map(
                          Object.entries(parts).map(([part, body]) => [
                              Number(part),
                              body,
                          ]),
                      ),
            object: null,
            dropped: false,
        });
    }

    get(id: string): Stored {
        return this.uploads.get(id) as Stored;
    }

    urls(): string[] {
        return this.calls.map((call) => call.url);
    }

    parts(): number[] {
        return this.puts.map((put) => put.part);
    }

    fetch = (async (input: string, init: RequestInit) => {
        const body =
            typeof init.body === 'string'
                ? (JSON.parse(init.body) as Record<string, unknown>)
                : null;
        this.calls.push({ method: init.method ?? 'GET', url: input, body });

        return this.before(input) ?? this.answer(input, body ?? {});
    }) as unknown as typeof fetch;

    private describe(id: string) {
        const upload = this.get(id);

        return {
            id,
            state: upload.state,
            upload:
                upload.state === 'pending'
                    ? {
                          method: 'PUT',
                          headers: {},
                          expires_at: '2030-01-01T00:00:00Z',
                          url: `put:${id}:0`,
                      }
                    : null,
            multipart:
                upload.state === 'uploading'
                    ? {
                          part_size: PART,
                          part_count: Math.ceil(upload.bytes / PART),
                          parts_url: `${BASE}/uploads/${id}/parts`,
                      }
                    : null,
            complete_url: `${BASE}/uploads/${id}/complete`,
            abort_url: `${BASE}/uploads/${id}/abort`,
            status_url: `${BASE}/uploads/${id}`,
        };
    }

    private answer(url: string, body: Record<string, unknown>): Response {
        const json = (data: unknown) =>
            new Response(JSON.stringify({ data }), { status: 200 });
        const path = url.slice(`${BASE}/uploads`.length);

        if (path === '') {
            return json({
                files: (body.files as { bytes: number }[]).map((file) => {
                    this.declared += 1;
                    const id = `new-${this.declared}`;
                    this.open(id, file.bytes, file.bytes > PART ? {} : null);

                    return this.describe(id);
                }),
            });
        }

        if (path === '/resume') {
            const ids = body.files as string[];

            return json({
                files: ids
                    .filter((id) => this.uploads.has(id))
                    .map((id) => this.describe(id)),
                missing: ids.filter((id) => !this.uploads.has(id)),
            });
        }

        if (path === '/complete') {
            return json({
                files: (body.files as string[]).map((id) => {
                    this.get(id).state = 'available';

                    return { id, state: 'available', error: null };
                }),
                missing: [],
            });
        }

        const [, id, action] = path.split('/');
        const upload = this.uploads.get(id);

        if (upload === undefined) {
            return new Response('{"message":"Not found."}', { status: 404 });
        }

        const stored = upload.parts ?? new Map<number, Uint8Array>();

        if (action === undefined) {
            return json({
                id,
                state: upload.state,
                multipart:
                    upload.state === 'uploading' && !upload.dropped
                        ? {
                              part_size: PART,
                              part_count: Math.ceil(upload.bytes / PART),
                              part_tag_digest: this.tagDigest,
                              parts: [...stored].map(([part, bytes]) => ({
                                  part,
                                  etag: this.tag(bytes),
                                  bytes: bytes.length,
                              })),
                          }
                        : null,
            });
        }

        if (action === 'parts') {
            return json({
                parts: (body.parts as number[]).map((part) => ({
                    part,
                    method: 'PUT',
                    url: `put:${id}:${part}`,
                    headers: {},
                    expires_at: '2030-01-01T00:00:00Z',
                })),
            });
        }

        if (action === 'abort') {
            upload.state = 'deleted';

            return json({ id, state: 'deleted' });
        }

        // Complete: each listed tag must be the stored part's.
        const parts = body.parts as { part: number; etag: string }[];

        if (
            parts.some(
                ({ part, etag }) =>
                    this.tag(stored.get(part) ?? new Uint8Array()) !== etag,
            )
        ) {
            return new Response(
                '{"message":"A part does not match its entity tag."}',
                { status: 422 },
            );
        }

        upload.object = Uint8Array.from(
            parts.flatMap(({ part }) => [...(stored.get(part) ?? [])]),
        );
        upload.state = 'available';

        return json({ id, state: 'available' });
    }

    /** Quoted, as LocalDirectTransferStore and S3 write a tag. */
    tag(bytes: Uint8Array): string {
        return this.tagDigest === 'md5'
            ? `"${hex('md5', bytes)}"`
            : `"opaque-${hex('sha256', bytes).slice(0, 12)}"`;
    }

    private async receive(url: string, body: Blob): Promise<string> {
        const [, id, part] = url.split(':');
        const bytes = new Uint8Array(await body.arrayBuffer());
        const upload = this.get(id);
        this.puts.push({ id, part: Number(part), bytes: body.size });

        if (upload.parts === null) {
            upload.object = bytes;
        } else {
            upload.parts.set(Number(part), bytes);
        }

        this.arrived(id, Number(part));

        return this.tag(bytes);
    }

    xhr = (): XMLHttpRequest => {
        const receive = (url: string, body: Blob) => this.receive(url, body);
        let url = '';
        let etag = '';
        const fake = {
            status: 0,
            upload: { onprogress: null },
            onload: null as (() => void) | null,
            open: (_method: string, to: string) => {
                url = to;
            },
            setRequestHeader: () => undefined,
            getResponseHeader: (name: string) =>
                name === 'ETag' ? etag : null,
            abort: () => undefined,
            send: (body: Blob) => {
                void receive(url, body).then((tag) => {
                    etag = tag;
                    fake.status = 200;
                    fake.onload?.();
                });
            },
        };

        return fake as unknown as XMLHttpRequest;
    };
}

/** Tabs of one browser: a lock is held by the tab that took it. */
function sharedLocks(): TabLocks & { names: Set<string> } {
    const names = new Set<string>();

    return {
        names,
        acquire: (id) => {
            if (names.has(id)) {
                return Promise.resolve(null);
            }

            names.add(id);

            return Promise.resolve(() => void names.delete(id));
        },
        held: () => Promise.resolve(new Set(names)),
    };
}

function tab(
    server: FakeServer,
    {
        locks = null,
        check = checkFile,
        createXhr = server.xhr,
    }: {
        locks?: TabLocks | null;
        check?: CheckFile;
        createXhr?: () => XMLHttpRequest;
    } = {},
) {
    let keys = 0;

    return new UploadEngine({
        fetch: server.fetch,
        createXhr,
        now: () => Date.parse('2026-12-15T12:00:00Z'),
        random: () => 0,
        setTimeout: (run, ms) => setTimeout(run, Math.min(ms, 1)),
        newKey: () => {
            keys += 1;

            return `key-${keys}`;
        },
        checkFile: check,
        locks,
    });
}

function interrupted(
    id: string,
    bytes: number,
    overrides: Partial<InterruptedUpload> = {},
): InterruptedUpload {
    return {
        id,
        batch_id: 'batch',
        root_name: null,
        comment_id: null,
        relative_path: 'video.mov',
        name: 'video.mov',
        bytes,
        sha256: null,
        in_parts: true,
        resumable_until: '2026-12-17T12:00:00Z',
        abort_url: `${BASE}/uploads/${id}/abort`,
        ...overrides,
    };
}

const pause = (ms: number) =>
    new Promise<void>((resolve) => {
        setTimeout(resolve, ms);
    });

async function until(done: () => boolean) {
    for (let i = 0; i < 600 && !done(); i += 1) {
        await pause(1);
    }

    expect(done()).toBe(true);
}

function only(engine: UploadEngine): UploadView {
    const uploads = engine.getSnapshot();
    expect(uploads).toHaveLength(1);

    return uploads[0];
}

const noticesOf = (engine: UploadEngine) =>
    engine.getResumeState().notices.map((notice) => notice.message);
const isOffered = (engine: UploadEngine, id: string) =>
    !engine.getResumeState().claimed.has(id);

const bytes = content(45);
const partOf = (from: Uint8Array, part: number) =>
    from.slice((part - 1) * PART, part * PART);
const storedParts = (...parts: number[]) =>
    Object.fromEntries(parts.map((part) => [part, partOf(bytes, part)]));

/** One upload of `bytes` with these parts stored, resumed with this file. */
async function resume(
    engine: UploadEngine,
    file: File,
    overrides: Partial<InterruptedUpload> = {},
) {
    await engine.resumeInterrupted(target, [
        { upload: interrupted('f', 45, overrides), file },
    ]);
}

describe('resuming an upload in parts', () => {
    it('sends only the parts storage lacks, each once, and finishes the same file', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1, 2, 4));
        const engine = tab(server);
        await resume(engine, fileOf(bytes));
        await until(() => only(engine).state === 'done');

        expect(server.puts).toEqual([
            { id: 'f', part: 3, bytes: 10 },
            { id: 'f', part: 5, bytes: 5 },
        ]);
        expect(server.get('f').object).toEqual(bytes);
        // It took up the upload it was given rather than declaring another.
        expect(server.urls()).not.toContain(target.declareUrl);
        expect(engine.getResumeState().claimed.get('f')).toBe('settled');
    });

    it('sends again a part that is stored short', async () => {
        const server = new FakeServer();
        server.open('f', 45, {
            ...storedParts(1, 3, 4, 5),
            2: partOf(bytes, 2).slice(0, 4),
        });
        const engine = tab(server);
        await resume(engine, fileOf(bytes));
        await until(() => only(engine).state === 'done');

        expect(server.parts()).toEqual([2]);
        expect(server.get('f').object).toEqual(bytes);
    });

    it('finishes without sending when every part had arrived', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1, 2, 3, 4, 5));
        const engine = tab(server);
        await resume(engine, fileOf(bytes));
        await until(() => only(engine).state === 'done');

        expect(server.puts).toEqual([]);
        expect(server.get('f').object).toEqual(bytes);
    });

    it.each([
        ['another name', fileOf(bytes, 'other.mov'), 'not video.mov'],
        ['another size', fileOf(content(44)), '44 bytes'],
    ])(
        'refuses a file of %s without asking anyone anything',
        async (_, file, reason) => {
            const server = new FakeServer();
            server.open('f', 45, storedParts(1));
            const engine = tab(server);
            await resume(engine, file);

            expect(server.calls).toEqual([]);
            expect(server.puts).toEqual([]);
            expect(engine.getSnapshot()).toEqual([]);
            expect(noticesOf(engine)[0]).toContain(reason);
            expect(isOffered(engine, 'f')).toBe(true);
        },
    );

    it('refuses a different file of the same name and size before a byte is sent, and offers it again', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1, 4));
        const engine = tab(server);
        // The same but for the last stored part: comparing only the first would miss it.
        const other = bytes.slice();
        other[35] += 1;
        await resume(engine, fileOf(other));
        await until(() => noticesOf(engine).length > 0);

        expect(noticesOf(engine)[0]).toContain('not the file this upload');
        expect(server.puts).toEqual([]);
        expect(server.urls()).toEqual([target.resumeUrl, `${BASE}/uploads/f`]);
        expect(server.get('f').state).toBe('uploading');
        expect(engine.getSnapshot()).toEqual([]);
        expect(isOffered(engine, 'f')).toBe(true);

        // The right file then carries on from the parts that were kept.
        await resume(engine, fileOf(bytes));
        await until(() => only(engine).state === 'done');
        expect(noticesOf(engine)).toEqual([]);
        expect(server.parts()).toEqual([2, 3, 5]);
        expect(server.get('f').object).toEqual(bytes);
    });

    it('compares the whole file with the sha256 it was declared with', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        const engine = tab(server);
        const declared = { sha256: hex('sha256', bytes) };
        // Differs only in a part that was never sent, which the parts cannot show.
        const other = bytes.slice();
        other[44] += 1;
        await resume(engine, fileOf(other), declared);
        await until(() => noticesOf(engine).length > 0);
        expect(server.puts).toEqual([]);

        await resume(engine, fileOf(bytes), declared);
        await until(() => only(engine).state === 'done');
        expect(server.parts()).toEqual([2, 3, 4, 5]);
        expect(server.get('f').object).toEqual(bytes);
    });

    it('takes a file that differs only in bytes never sent, and finishes exactly that file', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        const engine = tab(server);
        const other = bytes.slice();
        other[44] += 1;
        await resume(engine, fileOf(other));
        await until(() => only(engine).state === 'done');
        expect(server.get('f').object).toEqual(other);
    });

    it('keeps no stored part when its tag proves nothing and no sha256 was declared', async () => {
        const server = new FakeServer();
        server.tagDigest = null;
        // Another file's bytes, of the same size, under a tag that cannot say so.
        server.open('f', 45, { 1: content(10, 9), 2: content(10, 9) });
        const engine = tab(server);
        await resume(engine, fileOf(bytes));
        await until(() => only(engine).state === 'done');

        expect(server.parts()).toEqual([1, 2, 3, 4, 5]);
        expect(server.get('f').object).toEqual(bytes);
    });

    it('keeps opaque parts once the declared sha256 has matched', async () => {
        const server = new FakeServer();
        server.tagDigest = null;
        server.open('f', 45, storedParts(1));
        const engine = tab(server);
        await resume(engine, fileOf(bytes), { sha256: hex('sha256', bytes) });
        await until(() => only(engine).state === 'done');
        expect(server.parts()).toEqual([2, 3, 4, 5]);
    });

    it('says when the file cannot be read, and leaves the upload', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        const engine = tab(server);
        const file = fileOf(bytes);
        file.slice = () => {
            throw new DOMException('gone', 'NotReadableError');
        };
        await resume(engine, file);
        await until(() => noticesOf(engine).length > 0);
        expect(noticesOf(engine)[0]).toContain('could not be read');
        expect(server.puts).toEqual([]);
        expect(isOffered(engine, 'f')).toBe(true);
    });

    it('mends a part another device replaced before finishing', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        let replaced = false;
        server.arrived = (_id, part) => {
            if (part === 5 && !replaced) {
                replaced = true;
                server.get('f').parts?.set(1, content(10, 99));
            }
        };
        const engine = tab(server);
        await resume(engine, fileOf(bytes));
        await until(() => only(engine).state === 'done');
        expect(server.get('f').object).toEqual(bytes);
        expect(server.parts()).toEqual([2, 3, 4, 5, 1]);
        expect(
            server.urls().filter((url) => url.endsWith('/f/complete')),
        ).toHaveLength(1);
    });

    it('never finishes a mix when a part is replaced at the last moment', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        let replaced = false;
        server.before = (url) => {
            if (url.endsWith('/f/complete') && !replaced) {
                replaced = true;
                server.get('f').parts?.set(3, content(10, 99));
            }

            return null;
        };
        const engine = tab(server);
        await resume(engine, fileOf(bytes));
        await until(() => only(engine).state === 'failed');
        expect(server.get('f').object).toBeNull();

        engine.retry(only(engine).id);
        await until(() => only(engine).state === 'done');
        expect(server.get('f').object).toEqual(bytes);
        expect(server.parts()).toEqual([2, 3, 4, 5, 3]);
    });

    it('compares a part it did not see arrive after a pause', async () => {
        const server = new FakeServer();
        server.open('f', 45, {});
        const engine = tab(server);
        // Pause as the first part lands, before its tag is heard.
        server.arrived = () => {
            server.arrived = () => undefined;
            engine.pause(only(engine).id);
        };
        await resume(engine, fileOf(bytes));
        await until(() => only(engine).state === 'paused');
        await pause(10);
        const before = server.puts.length;
        // Another device's bytes, under a number this tab had sent.
        server.get('f').parts?.set(2, content(10, 50));
        engine.resume(only(engine).id);
        await until(() => only(engine).state === 'done');

        expect(server.get('f').object).toEqual(bytes);
        const after = server.parts().slice(before);
        expect(after).not.toContain(1);
        expect(after).toContain(2);
    });
});

describe('uploads that are over, or elsewhere', () => {
    it.each([
        ['aborted', 'deleted'],
        ['failed', 'failed'],
        ['expired', null],
    ] as const)(
        'sends nothing for one that was %s, and Retry declares the file afresh',
        async (_, state) => {
            const server = new FakeServer();

            if (state !== null) {
                server.open('f', 45, storedParts(1));
                server.get('f').state = state;
            }

            const engine = tab(server);
            await resume(engine, fileOf(bytes), { comment_id: 'reply' });
            await until(() => only(engine).state === 'failed');

            expect(only(engine).error).toContain('no longer open');
            expect(server.puts).toEqual([]);
            expect(server.urls()).toEqual([target.resumeUrl]);
            expect(isOffered(engine, 'f')).toBe(false);

            engine.retry(only(engine).id);
            await until(() => only(engine).state === 'done');
            expect(server.calls[1]).toMatchObject({
                url: target.declareUrl,
                body: { comment: 'reply' },
            });
            expect(server.get('new-1').object).toEqual(bytes);
        },
    );

    it('clears away one storage no longer holds, rather than failing at the end', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        server.get('f').dropped = true;
        const engine = tab(server);
        await resume(engine, fileOf(bytes));
        await until(() => server.get('f').state === 'deleted');

        expect(only(engine)).toMatchObject({ state: 'failed', canRetry: true });
        expect(server.puts).toEqual([]);
    });

    it.each([
        ['before it was taken up', target.resumeUrl],
        ['before it was checked', `${BASE}/uploads/f`],
    ])('sends nothing for one that finished %s', async (_, at) => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        server.before = (url) => {
            if (url === at) {
                server.get('f').state = 'available';
            }

            return null;
        };
        const engine = tab(server);
        let refreshed = 0;
        engine.onFilesAdded('r', () => {
            refreshed += 1;
        });
        await resume(engine, fileOf(bytes));
        await until(() => refreshed === 1);

        expect(noticesOf(engine)[0]).toContain('has finished uploading since');
        expect(server.puts).toEqual([]);
        expect(engine.getSnapshot()).toEqual([]);
        expect(engine.getResumeState().claimed.get('f')).toBe('settled');
    });

    it('stays on offer when SVC refuses to take it up', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        server.before = () =>
            new Response('{"message":"Not permitted."}', { status: 403 });
        const engine = tab(server);
        await resume(engine, fileOf(bytes));
        await until(() => noticesOf(engine).length > 0);
        expect(noticesOf(engine)).toEqual(['Not permitted.']);
        expect(isOffered(engine, 'f')).toBe(true);
    });

    it('is sent by one tab when two resume it', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        const locks = sharedLocks();
        const first = tab(server, { locks });
        const second = tab(server, { locks });
        await Promise.all([
            resume(first, fileOf(bytes)),
            resume(second, fileOf(bytes)),
        ]);
        await until(() => only(first).state === 'done');

        expect(second.getSnapshot()).toEqual([]);
        expect(noticesOf(second)).toEqual([
            'Another tab is uploading this file.',
        ]);
        expect(second.getResumeState().elsewhere.has('f')).toBe(true);
        expect(server.parts()).toEqual([2, 3, 4, 5]);
        // Let go once it is done, and the other tab learns so.
        await until(() => locks.names.size === 0);
        await second.refreshElsewhere();
        expect(second.getResumeState().elsewhere.has('f')).toBe(false);
    });

    it('finishes one whole file when two tabs without locks send it at once', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        const tabs = [tab(server), tab(server)];
        await Promise.all(tabs.map((engine) => resume(engine, fileOf(bytes))));
        await until(() =>
            tabs.every((engine) =>
                engine
                    .getSnapshot()
                    .every((upload) =>
                        ['done', 'failed'].includes(upload.state),
                    ),
            ),
        );
        expect(server.get('f').object).toEqual(bytes);
    });

    it('is not offered in the tab still sending it, and is known to the others', async () => {
        const server = new FakeServer();
        const locks = sharedLocks();
        const sending = tab(server, {
            locks,
            // The transfer is never answered.
            createXhr: () =>
                ({
                    upload: {},
                    open: () => undefined,
                    setRequestHeader: () => undefined,
                    send: () => undefined,
                    abort: () => undefined,
                }) as unknown as XMLHttpRequest,
        });
        sending.add(target, [
            { file: fileOf(content(5)), relativePath: 'video.mov' },
        ]);
        await until(() => only(sending).state === 'uploading');
        expect(isOffered(sending, 'new-1')).toBe(false);

        const other = tab(server, { locks });
        await other.refreshElsewhere();
        expect([...other.getResumeState().elsewhere]).toEqual(['new-1']);

        // Neither tab asks anything of the server for picking it again.
        const asked = server.calls.length;
        const pick = [
            { upload: interrupted('new-1', 5), file: fileOf(content(5)) },
        ];
        await other.resumeInterrupted(target, pick);
        await sending.resumeInterrupted(target, pick);
        expect(server.calls).toHaveLength(asked);
        expect(sending.getSnapshot()).toHaveLength(1);
    });

    it('keeps what it knew of other tabs when the browser will not say', async () => {
        const locks = sharedLocks();
        locks.names.add('f');
        const engine = tab(new FakeServer(), { locks });
        await engine.refreshElsewhere();
        locks.held = () => Promise.reject(new Error('refused'));
        await engine.refreshElsewhere();
        expect(engine.getResumeState().elsewhere.has('f')).toBe(true);
    });
});

describe('small files, folders and giving up', () => {
    it('sends small files whole again on fresh URLs, a page at a time', async () => {
        const server = new FakeServer();
        const names = ['a', 'b', 'c'];
        names.forEach((name) => server.open(name, 5, null));
        const engine = tab(server);
        await engine.resumeInterrupted(
            target,
            names.map((name, index) => ({
                upload: interrupted(name, 5, {
                    relative_path: `site/${name}.txt`,
                    name: `${name}.txt`,
                    root_name: 'site',
                    in_parts: false,
                }),
                file: fileOf(content(5, index), `${name}.txt`),
            })),
        );
        await until(() =>
            engine.getSnapshot().every((upload) => upload.state === 'done'),
        );

        expect(
            server.calls
                .filter((call) => call.url === target.resumeUrl)
                .map((call) => call.body),
        ).toEqual([{ files: ['a', 'b'] }, { files: ['c'] }]);
        expect(server.puts).toHaveLength(3);
        names.forEach((name, index) =>
            expect(server.get(name).object).toEqual(content(5, index)),
        );
        // Nothing is stored to compare, so no status is asked for.
        expect(server.calls.some((call) => call.method === 'GET')).toBe(false);
    });

    it('compares a small file with its declared sha256', async () => {
        const server = new FakeServer();
        server.open('f', 5, null);
        const engine = tab(server);
        await engine.resumeInterrupted(target, [
            {
                upload: interrupted('f', 5, {
                    sha256: hex('sha256', content(5)),
                }),
                file: fileOf(content(5, 1)),
            },
        ]);
        await until(() => noticesOf(engine).length > 0);
        expect(server.puts).toEqual([]);
    });

    it('leaves the upload open when the check is canceled', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        let reading = false;
        const engine = tab(server, {
            check: (_file, _plan, _stop, _progress, signal) =>
                new Promise((_, reject) => {
                    reading = true;
                    signal.addEventListener('abort', () =>
                        reject(new Error('stopped')),
                    );
                }),
        });
        await resume(engine, fileOf(bytes));
        await until(() => reading);
        expect(only(engine).state).toBe('checking');
        engine.cancel(only(engine).id);
        await pause(5);

        expect(engine.getSnapshot()).toEqual([]);
        expect(noticesOf(engine)).toEqual([]);
        expect(server.get('f').state).toBe('uploading');
        expect(isOffered(engine, 'f')).toBe(true);
        expect(server.puts).toEqual([]);
    });

    it('discards by aborting, and says when it could not', async () => {
        const server = new FakeServer();
        server.open('f', 45, storedParts(1));
        const engine = tab(server);
        engine.discard(target, [interrupted('f', 45)]);
        expect(engine.getResumeState().claimed.get('f')).toBe('busy');
        await until(
            () => engine.getResumeState().claimed.get('f') === 'settled',
        );
        expect(server.get('f').state).toBe('deleted');

        server.before = () =>
            new Response('{"message":"Not permitted."}', { status: 403 });
        engine.discard(target, [interrupted('g', 45)]);
        await until(() => noticesOf(engine).length > 0);
        expect(noticesOf(engine)[0]).toContain('could not be discarded');
        expect(isOffered(engine, 'g')).toBe(true);
    });
});
