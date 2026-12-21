import { checkFile } from './file-check';
import type { FileCheckPlan, FileCheckResult } from './file-check-plan';

export interface FileCheckRequest {
    file: File;
    plan: FileCheckPlan;
    stopAtMismatch: boolean;
}

export type FileCheckMessage =
    | { type: 'progress'; bytes: number }
    | { type: 'done'; result: FileCheckResult }
    | { type: 'failed' };

const answer = (message: FileCheckMessage) => self.postMessage(message);

self.onmessage = (event: MessageEvent<FileCheckRequest>) => {
    const { file, plan, stopAtMismatch } = event.data;
    checkFile(file, plan, stopAtMismatch, (bytes) =>
        answer({ type: 'progress', bytes }),
    ).then(
        (result) => answer({ type: 'done', result }),
        () => answer({ type: 'failed' }),
    );
};
