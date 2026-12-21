import type { FileCheckPlan, FileCheckResult } from './file-check-plan';
import type { FileCheckMessage, FileCheckRequest } from './file-check.worker';

export type CheckFile = (
    file: File,
    plan: FileCheckPlan,
    stopAtMismatch: boolean,
    onProgress: (bytesRead: number) => void,
    signal: AbortSignal,
) => Promise<FileCheckResult>;

/**
 * Check a file on a worker of its own, so hashing gigabytes never holds up the
 * page. Aborting ends the worker. Where the worker cannot be made or loaded
 * (Vite's development server is another origin than the page) the file is read
 * here instead, a chunk at a time with the page free between chunks.
 */
export const checkFileInWorker: CheckFile = async (
    file,
    plan,
    stopAtMismatch,
    onProgress,
    signal,
) => {
    signal.throwIfAborted();
    const answer = await inWorker(
        { file, plan, stopAtMismatch },
        onProgress,
        signal,
    );

    if (answer !== 'no worker') {
        return answer;
    }

    const { checkFile } = await import('./file-check');

    return checkFile(file, plan, stopAtMismatch, (bytes) => {
        signal.throwIfAborted();
        onProgress(bytes);
    });
};

function inWorker(
    request: FileCheckRequest,
    onProgress: (bytesRead: number) => void,
    signal: AbortSignal,
): Promise<FileCheckResult | 'no worker'> {
    let worker: Worker;

    try {
        worker = new Worker(
            new URL('./file-check.worker.ts', import.meta.url),
            {
                type: 'module',
            },
        );
    } catch {
        return Promise.resolve('no worker');
    }

    return new Promise((resolve, reject) => {
        const end = () => {
            worker.terminate();
            signal.removeEventListener('abort', stop);
        };
        const stop = () => {
            end();
            reject(new Error('The check was stopped.'));
        };
        signal.addEventListener('abort', stop);
        // The worker answers every failure of its own, so an error is one that never got going.
        worker.onerror = () => {
            end();
            resolve('no worker');
        };
        worker.onmessage = (event: MessageEvent<FileCheckMessage>) => {
            const message = event.data;

            if (message.type === 'progress') {
                onProgress(message.bytes);

                return;
            }

            end();

            if (message.type === 'done') {
                resolve(message.result);
            } else {
                reject(new Error('The file could not be read.'));
            }
        };
        worker.postMessage(request);
    });
}
