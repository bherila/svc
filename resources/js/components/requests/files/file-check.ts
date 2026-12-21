import { md5 } from '@noble/hashes/legacy.js';
import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex } from '@noble/hashes/utils.js';
import type { FileCheckPlan, FileCheckResult } from './file-check-plan';
import { partBytes } from './upload-plan';

/**
 * Whether a file is the one whose upload stopped: the parts storage already
 * holds are compared with the same ranges of the file, and the whole file
 * with the sha256 it was declared with, when it was. Read a few megabytes at a
 * time, never whole. Pure but for reading the file; run off the main thread
 * by check-in-worker.ts, and imported only there and by the worker, so the
 * hashing code is not part of the page.
 */

/** How much of the file is held in memory at a time. */
export const CHECK_CHUNK_BYTES = 4 * 1024 * 1024;

/**
 * Compare a file with what was stored and declared of it. Stops at the first
 * difference when `stopAtMismatch`; otherwise names every part that differs.
 * Rejects when the file can no longer be read.
 */
export async function checkFile(
    file: Blob,
    plan: FileCheckPlan,
    stopAtMismatch: boolean,
    onProgress: (bytesRead: number) => void = () => {},
): Promise<FileCheckResult> {
    const mismatched: number[] = [];
    const whole = plan.sha256 === null ? null : sha256.create();
    let position = 0;
    let read = 0;

    const consume = async (
        end: number,
        ...hashes: { update: (bytes: Uint8Array) => unknown }[]
    ) => {
        while (position < end) {
            const bytes = new Uint8Array(
                await file
                    .slice(
                        position,
                        Math.min(end, position + CHECK_CHUNK_BYTES),
                    )
                    .arrayBuffer(),
            );

            if (bytes.length === 0) {
                throw new Error('The file ended early.');
            }

            for (const hash of hashes) {
                hash.update(bytes);
            }

            position += bytes.length;
            read += bytes.length;
            onProgress(read);
        }
    };

    // Each part once, in the order the file is read.
    const expected = new Map(plan.parts.map((part) => [part.part, part.md5]));

    for (const [part, stored] of [...expected].sort(([a], [b]) => a - b)) {
        const start = (part - 1) * plan.partSize;

        if (whole !== null) {
            await consume(start, whole);
        }

        position = start;
        const digest = md5.create();
        await consume(
            start + partBytes(file.size, plan.partSize, part),
            digest,
            ...(whole === null ? [] : [whole]),
        );

        if (bytesToHex(digest.digest()) !== stored.toLowerCase()) {
            mismatched.push(part);

            if (stopAtMismatch) {
                return { mismatched, sha256Matches: true };
            }
        }
    }

    if (whole === null) {
        return { mismatched, sha256Matches: true };
    }

    await consume(file.size, whole);

    return {
        mismatched,
        sha256Matches:
            bytesToHex(whole.digest()) === plan.sha256?.toLowerCase(),
    };
}
