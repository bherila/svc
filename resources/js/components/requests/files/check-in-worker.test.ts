import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { checkFileInWorker } from './check-in-worker';
import type { FileCheckMessage } from './file-check.worker';

class FakeWorker {
    static made: FakeWorker[] = [];

    onmessage: ((event: { data: FileCheckMessage }) => void) | null = null;
    onerror: (() => void) | null = null;
    postMessage = vi.fn();
    terminate = vi.fn();

    constructor() {
        FakeWorker.made.push(this);
    }
}

const file = new File(['synthetic'], 'a.txt');
const plan = {
    partSize: 9,
    parts: [{ part: 1, md5: '0'.repeat(32) }],
    sha256: null,
};
const result = { mismatched: [], sha256Matches: true };

function watchedSignal() {
    const abort = new AbortController();
    const listeners = new Set<unknown>();
    const { signal } = abort;
    const add = signal.addEventListener.bind(signal);
    const remove = signal.removeEventListener.bind(signal);
    vi.spyOn(signal, 'addEventListener').mockImplementation(
        (type: string, listener: EventListenerOrEventListenerObject) => {
            listeners.add(listener);
            add(type, listener);
        },
    );
    vi.spyOn(signal, 'removeEventListener').mockImplementation(
        (type: string, listener: EventListenerOrEventListenerObject) => {
            listeners.delete(listener);
            remove(type, listener);
        },
    );

    return { abort, signal, listeners };
}

beforeEach(() => {
    FakeWorker.made = [];
    vi.stubGlobal('Worker', FakeWorker);
});

afterEach(() => vi.unstubAllGlobals());

describe('checking a file off the main thread', () => {
    it('asks a worker of its own, reports progress and cleans up after itself', async () => {
        const { signal, listeners } = watchedSignal();
        const progress = vi.fn();
        const checked = checkFileInWorker(file, plan, true, progress, signal);
        const [worker] = FakeWorker.made;

        expect(worker.postMessage).toHaveBeenCalledWith({
            file,
            plan,
            stopAtMismatch: true,
        });
        expect(listeners.size).toBe(1);
        worker.onmessage?.({ data: { type: 'progress', bytes: 4 } });
        worker.onmessage?.({ data: { type: 'done', result } });

        expect(await checked).toEqual(result);
        expect(progress).toHaveBeenCalledWith(4);
        expect(worker.terminate).toHaveBeenCalledOnce();
        expect(listeners.size).toBe(0);
    });

    it('rejects when the file cannot be read', async () => {
        const { signal, listeners } = watchedSignal();
        const checked = checkFileInWorker(file, plan, true, vi.fn(), signal);
        FakeWorker.made[0].onmessage?.({ data: { type: 'failed' } });

        await expect(checked).rejects.toThrow('could not be read');
        expect(listeners.size).toBe(0);
    });

    it('ends the worker when it is stopped, and starts none when it already was', async () => {
        const { abort, signal, listeners } = watchedSignal();
        const checked = checkFileInWorker(file, plan, true, vi.fn(), signal);
        abort.abort();

        await expect(checked).rejects.toThrow('stopped');
        expect(FakeWorker.made[0].terminate).toHaveBeenCalledOnce();
        expect(listeners.size).toBe(0);

        await expect(
            checkFileInWorker(file, plan, true, vi.fn(), signal),
        ).rejects.toThrow();
        expect(FakeWorker.made).toHaveLength(1);
    });

    it('reads the file here when the worker cannot be loaded', async () => {
        const { signal, listeners } = watchedSignal();
        const progress = vi.fn();
        const checked = checkFileInWorker(file, plan, true, progress, signal);
        FakeWorker.made[0].onerror?.();

        expect(await checked).toEqual({ mismatched: [1], sha256Matches: true });
        expect(progress).toHaveBeenCalledWith(9);
        expect(FakeWorker.made[0].terminate).toHaveBeenCalledOnce();
        expect(listeners.size).toBe(0);
    });

    it('reads the file here when there can be no worker, and still stops when asked', async () => {
        vi.stubGlobal(
            'Worker',
            class {
                constructor() {
                    throw new DOMException('Refused', 'SecurityError');
                }
            },
        );

        expect(
            await checkFileInWorker(
                file,
                plan,
                true,
                vi.fn(),
                new AbortController().signal,
            ),
        ).toEqual({ mismatched: [1], sha256Matches: true });

        const abort = new AbortController();
        const checked = checkFileInWorker(
            file,
            plan,
            true,
            vi.fn(),
            abort.signal,
        );
        abort.abort();
        await expect(checked).rejects.toThrow();
    });
});
