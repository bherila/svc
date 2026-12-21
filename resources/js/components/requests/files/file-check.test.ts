import { createHash } from 'node:crypto';
import { describe, expect, it } from 'vitest';
import { CHECK_CHUNK_BYTES, checkFile } from './file-check';
import { checkBytes } from './file-check-plan';

const PART = CHECK_CHUNK_BYTES + 5;
/** Two whole parts and a short one, each larger than one read. */
const bytes = new Uint8Array(PART * 2 + 7).map((_, index) => index % 251);
const file = new Blob([bytes]);
const hash = (algorithm: string, start = 0, end = bytes.length) =>
    createHash(algorithm).update(bytes.subarray(start, end)).digest('hex');
const part = (number: number) => ({
    part: number,
    md5: hash('md5', (number - 1) * PART, number * PART),
});
const wrong = (number: number) => ({ part: number, md5: '0'.repeat(32) });

describe('checking a file against what storage holds', () => {
    it('passes the file whose parts are stored, reading only those parts', async () => {
        const plan = {
            partSize: PART,
            parts: [part(3), part(1)],
            sha256: null,
        };
        const progress: number[] = [];

        expect(
            await checkFile(file, plan, true, (read) => progress.push(read)),
        ).toEqual({ mismatched: [], sha256Matches: true });
        // Never more than a chunk at a time, and as much as was announced.
        expect(progress).toEqual([CHECK_CHUNK_BYTES, PART, PART + 7]);
        expect(checkBytes(file.size, plan)).toBe(PART + 7);
    });

    it('reads a part once however often it is listed, and ignores the case of a hash', async () => {
        const plan = {
            partSize: PART,
            parts: [part(3), { part: 3, md5: part(3).md5.toUpperCase() }],
            sha256: null,
        };
        const progress: number[] = [];

        expect(
            await checkFile(file, plan, true, (read) => progress.push(read)),
        ).toEqual({ mismatched: [], sha256Matches: true });
        expect(progress).toEqual([7]);
        expect(checkBytes(file.size, plan)).toBe(7);
    });

    it('stops at the first part that differs, or names each of them', async () => {
        const plan = {
            partSize: PART,
            parts: [part(1), wrong(2), wrong(3)],
            sha256: null,
        };

        expect((await checkFile(file, plan, true)).mismatched).toEqual([2]);
        expect((await checkFile(file, plan, false)).mismatched).toEqual([2, 3]);
    });

    it('hashes the whole file once when it was declared with a sha256', async () => {
        const plan = {
            partSize: PART,
            parts: [part(2)],
            sha256: hash('sha256').toUpperCase(),
        };
        let read = 0;

        expect(
            await checkFile(file, plan, true, (bytesRead) => {
                read = bytesRead;
            }),
        ).toEqual({ mismatched: [], sha256Matches: true });
        expect(read).toBe(file.size);
        expect(checkBytes(file.size, plan)).toBe(file.size);
        expect(
            await checkFile(file, { ...plan, sha256: 'a'.repeat(64) }, true),
        ).toEqual({ mismatched: [], sha256Matches: false });
    });

    it('rejects a file that ends before its size', async () => {
        const short = {
            size: 10,
            slice: () => new Blob([]),
        } as unknown as Blob;

        await expect(
            checkFile(
                short,
                { partSize: 10, parts: [wrong(1)], sha256: null },
                true,
            ),
        ).rejects.toThrow('ended early');
    });
});
