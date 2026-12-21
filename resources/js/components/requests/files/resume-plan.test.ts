import { describe, expect, it } from 'vitest';
import type { InterruptedUpload } from '@/types/request-files';
import { matchInterrupted, resumeRefusal, storedPath } from './resume-plan';

function upload(
    id: string,
    relativePath: string,
    bytes = 3,
): InterruptedUpload {
    return {
        id,
        batch_id: 'b',
        root_name: null,
        comment_id: null,
        relative_path: relativePath,
        name: relativePath.split('/').pop()!,
        bytes,
        sha256: null,
        in_parts: true,
        resumable_until: null,
        abort_url: `/abort/${id}`,
    };
}

function pick(relativePath: string, bytes = 3) {
    return {
        file: new File([new Uint8Array(bytes)], relativePath.split('/').pop()!),
        relativePath,
    };
}

describe('matching picked files with unfinished uploads', () => {
    it('writes a path as the server stores it', () => {
        expect(storedPath('site\\\\a//Cafe\u0301.txt')).toBe(
            'site/a/Caf\u00e9.txt',
        );
    });

    it('pairs a folder by path, whatever form its names come in, and counts the rest', () => {
        const cafe = upload('1', 'site/Caf\u00e9.txt');
        const same = upload('2', 'site/a/index.html');
        const other = upload('3', 'site/b/index.html');
        const found = matchInterrupted(
            [cafe, same, other],
            [
                pick('site/b/index.html'),
                pick('site/Cafe\u0301.txt'),
                pick('site/new.txt'),
            ],
        );

        expect(found.matched.map(({ upload: { id } }) => id)).toEqual([
            '3',
            '1',
        ]);
        expect(found.refused).toEqual([]);
        expect(found.unmatched).toBe(1);
    });

    it('finds a file picked alone by its name, when its size settles which', () => {
        const uploads = [
            upload('1', 'site/a/index.html', 3),
            upload('2', 'site/b/index.html', 4),
        ];

        expect(
            matchInterrupted(uploads, [pick('index.html', 4)]).matched[0].upload
                .id,
        ).toBe('2');
        const ambiguous = matchInterrupted(
            [uploads[0], upload('2', 'site/b/index.html', 3)],
            [pick('index.html', 3)],
        );
        expect(ambiguous.matched).toEqual([]);
        expect(ambiguous.refused[0].reason).toContain(
            'Several unfinished files',
        );
        // Named inside another folder, it is some other file.
        expect(
            matchInterrupted(uploads, [pick('else/index.html', 3)]).unmatched,
        ).toBe(1);
    });

    it('takes one upload for each file when a path was declared twice', () => {
        const uploads = [upload('1', 'a.txt'), upload('2', 'a.txt')];

        expect(
            matchInterrupted(uploads, [
                pick('a.txt'),
                pick('a.txt'),
                pick('a.txt'),
            ]),
        ).toMatchObject({
            matched: [{ upload: { id: '1' } }, { upload: { id: '2' } }],
            unmatched: 1,
        });
    });

    it('refuses another size or name, and says exactly why', () => {
        const video = upload('1', 'video.mov', 3000);

        expect(
            matchInterrupted([video], [pick('video.mov', 3001)]).refused,
        ).toEqual([
            {
                relativePath: 'video.mov',
                reason: 'This file is 3,001 bytes (2.9 KB), and the unfinished upload is 3,000 bytes (2.9 KB), so it is a different file or has changed. Nothing was sent.',
            },
        ]);
        expect(resumeRefusal(video, pick('other.mov', 3000).file)).toBe(
            'This is other.mov, not video.mov. Nothing was sent.',
        );
        expect(resumeRefusal(video, pick('video.mov', 3000).file)).toBeNull();
    });
});
