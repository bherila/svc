import type { RequestFileItem } from '@/types/request-files';

/** A folder of a request's files: what a relative path's folders add up to. */
export interface FileTreeFolder {
    name: string;
    /** The folder's own path, `/`-separated; '' for the root. */
    path: string;
    folders: FileTreeFolder[];
    files: RequestFileItem[];
    /** Every file below this folder, at any depth. */
    fileCount: number;
    /** Every byte below this folder, at any depth. */
    bytes: number;
}

const collator = new Intl.Collator(undefined, {
    numeric: true,
    sensitivity: 'base',
});

/**
 * Group a flat list of files into the folders their relative paths name.
 * Folders come before files; both in natural order (`file2` before `file10`).
 * Paths are the server's normalised form, so splitting on `/` is the whole job.
 */
export function buildFileTree(
    files: readonly RequestFileItem[],
): FileTreeFolder {
    const root = emptyFolder('', '');

    for (const file of files) {
        const segments = file.relative_path.split('/');
        segments.pop();
        let folder = root;
        folder.fileCount += 1;
        folder.bytes += file.bytes;

        for (const segment of segments) {
            const path =
                folder.path === '' ? segment : `${folder.path}/${segment}`;
            let child = folder.folders.find(
                (candidate) => candidate.name === segment,
            );

            if (child === undefined) {
                child = emptyFolder(segment, path);
                folder.folders.push(child);
            }

            folder = child;
            folder.fileCount += 1;
            folder.bytes += file.bytes;
        }

        folder.files.push(file);
    }

    sortFolder(root);

    return root;
}

function emptyFolder(name: string, path: string): FileTreeFolder {
    return { name, path, folders: [], files: [], fileCount: 0, bytes: 0 };
}

function sortFolder(folder: FileTreeFolder): void {
    folder.folders.sort((a, b) => collator.compare(a.name, b.name));
    folder.files.sort((a, b) => collator.compare(a.name, b.name));
    folder.folders.forEach(sortFolder);
}

const UNITS = ['KB', 'MB', 'GB', 'TB'] as const;

/** Bytes as a person reads them: `512 B`, `2.1 MB`, `3.4 GB`. */
export function formatFileBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    let value = bytes / 1024;
    let unit = 0;

    while (value >= 1024 && unit < UNITS.length - 1) {
        value /= 1024;
        unit += 1;
    }

    return `${value.toFixed(value < 10 ? 1 : 0)} ${UNITS[unit]}`;
}

/** `1 file`, `214 files`. */
export function fileCountLabel(count: number): string {
    return `${count.toLocaleString('en-US')} ${count === 1 ? 'file' : 'files'}`;
}
