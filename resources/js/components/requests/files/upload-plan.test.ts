import { describe, expect, it } from 'vitest';
import {
    BACKOFF_BASE_MS,
    BACKOFF_CAP_MS,
    checkSelection,
    chunk,
    isActive,
    isExpiring,
    MAX_RETRY_AFTER_MS,
    nextPart,
    parseRetryAfter,
    partBytes,
    partsToSign,
    percentOf,
    RateBudget,
    relativePathOf,
    retryDelayMs,
    rootNameOf,
    uploadStateLabel,
} from './upload-plan';
import type { PickedFile, UploadState } from './upload-plan';

function picked(relativePath: string, bytes = 10): PickedFile {
    return {
        file: new File([new Uint8Array(bytes)], relativePath.split('/').pop()!),
        relativePath,
    };
}

const NOW = Date.parse('2026-12-15T12:00:00Z');
const at = (ms: number) => new Date(NOW + ms).toISOString();

describe('chunk', () => {
    it('cuts consecutive pages of at most the size', () => {
        expect(chunk([1, 2, 3, 4, 5], 2)).toEqual([[1, 2], [3, 4], [5]]);
        expect(chunk([1, 2, 3, 4], 2)).toEqual([
            [1, 2],
            [3, 4],
        ]);
        expect(chunk([], 3)).toEqual([]);
    });

    it('treats a size below one as one and floors fractions', () => {
        expect(chunk([1, 2], 0)).toEqual([[1], [2]]);
        expect(chunk([1, 2, 3], 2.9)).toEqual([[1, 2], [3]]);
    });

    it('pages a 1,000-file folder into ten completions of a hundred', () => {
        const pages = chunk(
            Array.from({ length: 1000 }, (_, i) => i),
            100,
        );
        expect(pages).toHaveLength(10);
        expect(pages.every((page) => page.length === 100)).toBe(true);
    });
});

describe('relativePathOf and rootNameOf', () => {
    it('keeps the folder path the picker gives, without a leading slash', () => {
        const file = Object.assign(new File(['x'], 'mark.png'), {
            webkitRelativePath: '/brand/logos/mark.png',
        });
        expect(relativePathOf(file)).toBe('brand/logos/mark.png');
    });

    it('falls back to the name for a file chosen alone', () => {
        expect(relativePathOf(new File(['x'], 'spec.pdf'))).toBe('spec.pdf');
        expect(
            relativePathOf(
                Object.assign(new File(['x'], 'spec.pdf'), {
                    webkitRelativePath: '',
                }),
            ),
        ).toBe('spec.pdf');
    });

    it('names the folder every path shares, or none', () => {
        expect(rootNameOf(['brand/a.png', 'brand/logos/b.png'])).toBe('brand');
        expect(rootNameOf(['brand/a.png', 'other/b.png'])).toBeNull();
        expect(rootNameOf(['brand/a.png', 'b.png'])).toBeNull();
        expect(rootNameOf(['/a.png'])).toBeNull();
        expect(rootNameOf(['a.png'])).toBeNull();
        expect(rootNameOf([])).toBeNull();
    });
});

describe('checkSelection', () => {
    it('refuses files over the limit and keeps one of each path, ignoring case', () => {
        const check = checkSelection(
            [
                picked('a.txt', 5),
                picked('big.bin', 11),
                picked('exact.bin', 10),
                picked('A.TXT', 1),
                picked('chosen.txt', 1),
            ],
            10,
            ['Chosen.txt'],
        );

        expect(check.accepted.map((entry) => entry.relativePath)).toEqual([
            'a.txt',
            'exact.bin',
        ]);
        expect(check.refused).toEqual([
            {
                relativePath: 'big.bin',
                reason: 'Larger than a request file may be.',
            },
            { relativePath: 'A.TXT', reason: 'Already chosen.' },
            { relativePath: 'chosen.txt', reason: 'Already chosen.' },
        ]);
    });

    it('does not count a refused oversize file as chosen', () => {
        const check = checkSelection(
            [picked('x.bin', 20), picked('X.bin', 5)],
            10,
        );
        expect(check.accepted.map((entry) => entry.relativePath)).toEqual([
            'X.bin',
        ]);
    });
});

describe('parseRetryAfter', () => {
    it('reads delta-seconds', () => {
        expect(parseRetryAfter('7', NOW)).toBe(7000);
        expect(parseRetryAfter(' 0 ', NOW)).toBe(0);
    });

    it('reads an HTTP date, never negative', () => {
        expect(parseRetryAfter(new Date(NOW + 4000).toUTCString(), NOW)).toBe(
            4000,
        );
        expect(parseRetryAfter(new Date(NOW - 4000).toUTCString(), NOW)).toBe(
            0,
        );
    });

    it('caps at five minutes', () => {
        expect(MAX_RETRY_AFTER_MS).toBe(300_000);
        expect(parseRetryAfter('301', NOW)).toBe(300_000);
        expect(parseRetryAfter('300', NOW)).toBe(300_000);
        expect(parseRetryAfter('299', NOW)).toBe(299_000);
    });

    it('answers null for nothing or nonsense', () => {
        expect(parseRetryAfter(null, NOW)).toBeNull();
        expect(parseRetryAfter(undefined, NOW)).toBeNull();
        expect(parseRetryAfter('  ', NOW)).toBeNull();
        expect(parseRetryAfter('soon', NOW)).toBeNull();
        expect(parseRetryAfter('1.5', NOW)).toBeNull();
        expect(parseRetryAfter('-5', NOW)).toBeNull();
    });
});

describe('retryDelayMs', () => {
    it('waits what the server asked, when it asked', () => {
        expect(retryDelayMs(3, 2500, 0.9)).toBe(2500);
        expect(retryDelayMs(3, 0, 0.9)).toBe(0);
    });

    it('doubles each step from a second, jittered between a quarter and all of it', () => {
        expect(BACKOFF_BASE_MS).toBe(1000);
        expect(retryDelayMs(1, null, 0)).toBe(250);
        expect(retryDelayMs(1, null, 1)).toBe(1000);
        expect(retryDelayMs(1, null, 0.5)).toBe(625);
        expect(retryDelayMs(2, null, 0)).toBe(500);
        expect(retryDelayMs(3, null, 1)).toBe(4000);
        expect(retryDelayMs(0, null, 1)).toBe(1000);
    });

    it('stops growing at a minute', () => {
        expect(BACKOFF_CAP_MS).toBe(60_000);
        expect(retryDelayMs(7, null, 1)).toBe(60_000);
        expect(retryDelayMs(30, null, 0)).toBe(15_000);
    });
});

describe('isExpiring', () => {
    it('is true inside the margin, at it, and for an unreadable time', () => {
        expect(isExpiring(at(60_001), NOW, 60_000)).toBe(false);
        expect(isExpiring(at(60_000), NOW, 60_000)).toBe(true);
        expect(isExpiring(at(-1), NOW, 0)).toBe(true);
        expect(isExpiring('not a time', NOW, 0)).toBe(true);
    });
});

describe('partsToSign and nextPart', () => {
    const fresh = at(600_000);
    const stale = at(30_000);

    it('asks for parts that are not stored, not moving and not freshly signed, in order, a batch at a time', () => {
        const signed = new Map([
            [2, fresh],
            [4, stale],
        ]);
        expect(
            partsToSign(8, new Set([1]), new Set([3]), signed, NOW, 60_000, 3),
        ).toEqual([4, 5, 6]);
        expect(
            partsToSign(5, new Set([1]), new Set([3]), signed, NOW, 60_000, 10),
        ).toEqual([4, 5]);
        expect(
            partsToSign(
                2,
                new Set([1, 2]),
                new Set(),
                new Map(),
                NOW,
                60_000,
                10,
            ),
        ).toEqual([]);
    });

    it('sends the lowest freshly signed part that is neither stored nor moving', () => {
        const signed = new Map([
            [1, fresh],
            [2, fresh],
            [3, stale],
            [4, fresh],
        ]);
        expect(nextPart(4, new Set(), new Set(), signed, NOW, 60_000)).toBe(1);
        expect(
            nextPart(4, new Set([1]), new Set([2]), signed, NOW, 60_000),
        ).toBe(4);
        expect(
            nextPart(3, new Set([1]), new Set([2]), signed, NOW, 60_000),
        ).toBeNull();
    });
});

describe('partBytes', () => {
    it('is the part size, except the last part, and nothing past the end', () => {
        expect(partBytes(250, 100, 1)).toBe(100);
        expect(partBytes(250, 100, 2)).toBe(100);
        expect(partBytes(250, 100, 3)).toBe(50);
        expect(partBytes(250, 100, 4)).toBe(0);
        expect(partBytes(200, 100, 2)).toBe(100);
    });
});

describe('RateBudget', () => {
    it('allows a burst of a sixth of the minute, then paces', () => {
        const budget = new RateBudget(30, 0);

        for (let i = 0; i < 5; i += 1) {
            expect(budget.take(0)).toBe(0);
        }

        // 30 a minute is one every two seconds.
        expect(budget.take(0)).toBe(2000);
        expect(budget.take(1000)).toBe(1000);
        expect(budget.take(2000)).toBe(0);
        expect(budget.take(2000)).toBe(2000);
    });

    it('takes an explicit burst and never less than one', () => {
        const budget = new RateBudget(60, 0, 2);
        expect(budget.take(0)).toBe(0);
        expect(budget.take(0)).toBe(0);
        expect(budget.take(0)).toBe(1000);

        const slow = new RateBudget(0, 0, 0);
        expect(slow.take(0)).toBe(0);
        expect(slow.take(0)).toBe(60_000);
    });

    it('refills no further than its burst', () => {
        const budget = new RateBudget(60, 0);
        expect(budget.take(0)).toBe(0);
        // An hour idle still allows only the burst (ten at sixty a minute).
        let spent = 0;

        while (budget.take(3_600_000) === 0) {
            spent += 1;
        }

        expect(spent).toBe(10);
    });

    it('holds everything back until a block lifts, then starts empty', () => {
        const budget = new RateBudget(60, 0);
        budget.block(5000);
        budget.block(3000);
        expect(budget.take(1000)).toBe(4000);
        expect(budget.take(5000)).toBe(1000);
        expect(budget.take(6000)).toBe(0);
        expect(budget.take(6000)).toBe(1000);
    });

    it('ignores a clock that runs backwards', () => {
        const budget = new RateBudget(60, 10_000, 1);
        expect(budget.take(10_000)).toBe(0);
        expect(budget.take(5000)).toBe(1000);
    });
});

describe('states', () => {
    const states: UploadState[] = [
        'waiting',
        'queued',
        'uploading',
        'paused',
        'completing',
        'done',
        'failed',
        'canceled',
    ];

    it('labels each state for a reader', () => {
        expect(states.map((state) => uploadStateLabel(state, 42))).toEqual([
            'Waiting for the request',
            'Queued',
            'Uploading 42%',
            'Paused at 42%',
            'Finishing',
            'Uploaded',
            'Failed',
            'Canceled',
        ]);
    });

    it('counts only states with work ahead as active', () => {
        expect(states.filter(isActive)).toEqual([
            'waiting',
            'queued',
            'uploading',
            'completing',
        ]);
    });

    it('rounds progress down and never past 100', () => {
        expect(percentOf(999, 1000)).toBe(99);
        expect(percentOf(1000, 1000)).toBe(100);
        expect(percentOf(2000, 1000)).toBe(100);
        expect(percentOf(0, 0)).toBe(0);
        expect(percentOf(1, 0)).toBe(100);
    });
});
