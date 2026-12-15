import type { PickedFile } from './upload-plan';

/** The parts of the File and Directory Entries API a drop hands over. */
interface DroppedEntry {
    isFile: boolean;
    isDirectory: boolean;
    name: string;
    fullPath?: string;
}

interface DroppedFileEntry extends DroppedEntry {
    file(
        success: (file: File) => void,
        failure?: (error: unknown) => void,
    ): void;
}

interface DroppedDirectoryEntry extends DroppedEntry {
    createReader(): {
        readEntries(
            success: (entries: DroppedEntry[]) => void,
            failure?: (error: unknown) => void,
        ): void;
    };
}

/** The most files one drop is walked for; a larger folder is refused with a count, not read in full. */
export const MAX_DROPPED_FILES = 10_000;

export interface DroppedFiles {
    files: PickedFile[];
    /** True when the walk stopped at {@see MAX_DROPPED_FILES}. */
    truncated: boolean;
}

/**
 * Every file a drop carries, with the path it had inside the folder that was
 * dropped (`brand-assets/logos/mark.png`). Folders are walked with
 * `webkitGetAsEntry()`; a browser without it falls back to the flat file list,
 * which loses folders but keeps the files.
 */
export async function collectDroppedFiles(
    transfer: DataTransfer,
): Promise<DroppedFiles> {
    const items = Array.from(transfer.items ?? []);
    const entries: DroppedEntry[] = [];

    for (const item of items) {
        if (item.kind !== 'file') {
            continue;
        }

        const entry = (
            item as DataTransferItem & {
                webkitGetAsEntry?: () => DroppedEntry | null;
            }
        ).webkitGetAsEntry?.();

        if (entry) {
            entries.push(entry);
        }
    }

    if (entries.length === 0) {
        return {
            files: Array.from(transfer.files ?? []).map((file) => ({
                file,
                relativePath: file.name,
            })),
            truncated: false,
        };
    }

    const files: PickedFile[] = [];
    const state = { truncated: false };

    for (const entry of entries) {
        await walk(entry, '', files, state);
    }

    return { files, truncated: state.truncated };
}

async function walk(
    entry: DroppedEntry,
    parent: string,
    files: PickedFile[],
    state: { truncated: boolean },
): Promise<void> {
    if (files.length >= MAX_DROPPED_FILES) {
        state.truncated = true;

        return;
    }

    const path = parent === '' ? entry.name : `${parent}/${entry.name}`;

    if (entry.isFile) {
        const file = await new Promise<File | null>((resolve) =>
            (entry as DroppedFileEntry).file(resolve, () => resolve(null)),
        );

        if (file !== null) {
            files.push({ file, relativePath: path });
        }

        return;
    }

    if (!entry.isDirectory) {
        return;
    }

    const reader = (entry as DroppedDirectoryEntry).createReader();

    // readEntries answers in batches (about 100 in Chrome) until it answers none.
    for (;;) {
        const batch = await new Promise<DroppedEntry[]>((resolve) =>
            reader.readEntries(resolve, () => resolve([])),
        );

        if (batch.length === 0) {
            return;
        }

        for (const child of batch) {
            await walk(child, path, files, state);

            if (state.truncated) {
                return;
            }
        }
    }
}
