import { describe, expect, it } from 'vitest';
import {
    buildFileTree,
    fileCountLabel,
    formatFileBytes,
} from '@/components/requests/files/file-tree';
import type { RequestFileItem } from '@/types/request-files';

function file(relativePath: string, bytes: number): RequestFileItem {
    return {
        id: `id-${relativePath}`,
        relative_path: relativePath,
        name: relativePath.split('/').pop() ?? relativePath,
        bytes,
        media_type: 'application/octet-stream',
        preview: null,
        uploaded_at: null,
        video_url: null,
    };
}

describe('buildFileTree', () => {
    it('groups files into the folders their paths name, with totals at every level', () => {
        const tree = buildFileTree([
            file('partner-requirements.pdf', 2_000),
            file('brand-assets/logos/mark.png', 300),
            file('brand-assets/logos/word.png', 200),
            file('brand-assets/guide.pdf', 1_000),
            file('walkthrough.mov', 5_000),
        ]);

        expect(tree.path).toBe('');
        expect(tree.fileCount).toBe(5);
        expect(tree.bytes).toBe(8_500);
        expect(tree.files.map((entry) => entry.name)).toEqual([
            'partner-requirements.pdf',
            'walkthrough.mov',
        ]);

        const [assets] = tree.folders;
        expect(assets.name).toBe('brand-assets');
        expect(assets.path).toBe('brand-assets');
        expect(assets.fileCount).toBe(3);
        expect(assets.bytes).toBe(1_500);
        expect(assets.files.map((entry) => entry.name)).toEqual(['guide.pdf']);

        const [logos] = assets.folders;
        expect(logos.path).toBe('brand-assets/logos');
        expect(logos.fileCount).toBe(2);
        expect(logos.bytes).toBe(500);
        expect(logos.files.map((entry) => entry.name)).toEqual([
            'mark.png',
            'word.png',
        ]);
    });

    it('sorts folders and files in natural order, ignoring case', () => {
        const tree = buildFileTree([
            file('shot10.png', 1),
            file('Shot2.png', 1),
            file('shot1.png', 1),
            file('b/x', 1),
            file('A/x', 1),
            file('c10/x', 1),
            file('c9/x', 1),
        ]);

        expect(tree.files.map((entry) => entry.name)).toEqual([
            'shot1.png',
            'Shot2.png',
            'shot10.png',
        ]);
        expect(tree.folders.map((folder) => folder.name)).toEqual([
            'A',
            'b',
            'c9',
            'c10',
        ]);
    });

    it('is empty for no files', () => {
        expect(buildFileTree([])).toEqual({
            name: '',
            path: '',
            folders: [],
            files: [],
            fileCount: 0,
            bytes: 0,
        });
    });
});

describe('formatFileBytes', () => {
    it.each([
        [0, '0 B'],
        [1023, '1023 B'],
        [1024, '1.0 KB'],
        [2_200_000, '2.1 MB'],
        [1_932_735_283, '1.8 GB'],
        [3_650_722_201, '3.4 GB'],
        [12 * 1024 ** 3, '12 GB'],
        [2 * 1024 ** 4, '2.0 TB'],
        [3000 * 1024 ** 4, '3000 TB'],
    ])('%d bytes reads as %s', (bytes, expected) => {
        expect(formatFileBytes(bytes)).toBe(expected);
    });
});

describe('fileCountLabel', () => {
    it('says file or files, with thousands separated', () => {
        expect(fileCountLabel(1)).toBe('1 file');
        expect(fileCountLabel(0)).toBe('0 files');
        expect(fileCountLabel(2140)).toBe('2,140 files');
    });
});
