import type { InterruptedUpload } from '@/types/request-files';
import { formatFileBytes } from './file-tree';
import type { PickedFile } from './upload-plan';

/**
 * Which picked file continues which unfinished upload, decided before a byte
 * or a request is sent. A name and a size are only the first check: the
 * uploader then compares the file with the parts storage holds (file-check.ts).
 */

export interface ResumePick {
    upload: InterruptedUpload;
    file: File;
}

export interface ResumeMatch {
    matched: ResumePick[];
    /** Files that name an unfinished upload but cannot be it, with why. */
    refused: { relativePath: string; reason: string }[];
    /** Files that name none of them: left alone, only counted. */
    unmatched: number;
}

/** A path as the server stores one: NFC, `/`-separated, no empty segments (RelativePathNormalizer). */
export function storedPath(path: string): string {
    return path
        .normalize('NFC')
        .replaceAll('\\', '/')
        .split('/')
        .filter((segment) => segment !== '')
        .join('/');
}

function bytesLabel(bytes: number): string {
    return `${bytes.toLocaleString('en-US')} bytes (${formatFileBytes(bytes)})`;
}

/** Why this file cannot continue this upload, by name and exact size alone; null when it may. */
export function resumeRefusal(
    upload: InterruptedUpload,
    file: File,
): string | null {
    if (storedPath(file.name) !== upload.name) {
        return `This is ${file.name}, not ${upload.name}. Nothing was sent.`;
    }

    if (file.size !== upload.bytes) {
        return `This file is ${bytesLabel(file.size)}, and the unfinished upload is ${bytesLabel(upload.bytes)}, so it is a different file or has changed. Nothing was sent.`;
    }

    return null;
}

/**
 * Pair a selection with the unfinished uploads. A file picked in its folder
 * matches the same path; a file picked alone matches a file of its name
 * wherever that was, when its size settles which one. The same path declared
 * twice takes the older upload and leaves the other.
 */
export function matchInterrupted(
    uploads: readonly InterruptedUpload[],
    picked: readonly PickedFile[],
): ResumeMatch {
    const byPath = new Map<string, InterruptedUpload[]>();
    const byName = new Map<string, InterruptedUpload[]>();
    const add = (
        map: Map<string, InterruptedUpload[]>,
        key: string,
        upload: InterruptedUpload,
    ) => {
        const list = map.get(key);

        if (list === undefined) {
            map.set(key, [upload]);
        } else {
            list.push(upload);
        }
    };

    for (const upload of uploads) {
        add(byPath, upload.relative_path, upload);
        add(byName, upload.name, upload);
    }

    const taken = new Set<string>();
    const result: ResumeMatch = { matched: [], refused: [], unmatched: 0 };

    for (const { file, relativePath } of picked) {
        const path = storedPath(relativePath);
        const free = (list: InterruptedUpload[] | undefined) =>
            (list ?? []).filter((upload) => !taken.has(upload.id));
        let candidates = free(byPath.get(path));

        if (candidates.length === 0 && !path.includes('/')) {
            candidates = free(byName.get(path));
        }

        if (candidates.length === 0) {
            result.unmatched += 1;
            continue;
        }

        const sameSize = candidates.filter(
            (upload) => upload.bytes === file.size,
        );

        if (sameSize.length === 0) {
            result.refused.push({
                relativePath,
                reason: resumeRefusal(candidates[0], file) as string,
            });
            continue;
        }

        if (new Set(sameSize.map((upload) => upload.relative_path)).size > 1) {
            result.refused.push({
                relativePath,
                reason: 'Several unfinished files have this name and size. Choose their folder, or choose the file from its own row.',
            });
            continue;
        }

        taken.add(sameSize[0].id);
        result.matched.push({ upload: sameSize[0], file });
    }

    return result;
}
