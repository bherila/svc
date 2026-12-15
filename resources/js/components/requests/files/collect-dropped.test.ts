import { describe, expect, it } from 'vitest';
import { collectDroppedFiles, MAX_DROPPED_FILES } from './collect-dropped';

type Entry =
    | {
          isFile: true;
          isDirectory: false;
          name: string;
          file: (ok: (file: File) => void, fail: () => void) => void;
      }
    | {
          isFile: false;
          isDirectory: true;
          name: string;
          createReader: () => {
              readEntries: (
                  ok: (entries: Entry[]) => void,
                  fail: () => void,
              ) => void;
          };
      };

function fileEntry(name: string, broken = false): Entry {
    return {
        isFile: true,
        isDirectory: false,
        name,
        file: (ok, fail) => (broken ? fail() : ok(new File(['x'], name))),
    };
}

/** A folder whose reader answers in batches of `batch`, as Chrome does with about 100. */
function folder(name: string, children: Entry[], batch = 2): Entry {
    return {
        isFile: false,
        isDirectory: true,
        name,
        createReader: () => {
            let offset = 0;

            return {
                readEntries: (ok) => {
                    const next = children.slice(offset, offset + batch);
                    offset += batch;
                    ok(next);
                },
            };
        },
    };
}

function transfer(entries: Entry[], files: File[] = []): DataTransfer {
    return {
        items: entries.map((entry) => ({
            kind: 'file',
            webkitGetAsEntry: () => entry,
        })),
        files,
    } as unknown as DataTransfer;
}

describe('collectDroppedFiles', () => {
    it('walks dropped folders, every batch of each, keeping paths', async () => {
        const dropped = await collectDroppedFiles(
            transfer([
                folder('brand', [
                    fileEntry('a.png'),
                    folder('logos', [
                        fileEntry('mark.png'),
                        fileEntry('word.png'),
                        fileEntry('alt.png'),
                    ]),
                    fileEntry('b.png'),
                ]),
                fileEntry('brief.pdf'),
            ]),
        );

        expect(dropped.truncated).toBe(false);
        expect(dropped.files.map((entry) => entry.relativePath)).toEqual([
            'brand/a.png',
            'brand/logos/mark.png',
            'brand/logos/word.png',
            'brand/logos/alt.png',
            'brand/b.png',
            'brief.pdf',
        ]);
    });

    it('skips a file the browser cannot read', async () => {
        const dropped = await collectDroppedFiles(
            transfer([fileEntry('gone.txt', true), fileEntry('kept.txt')]),
        );
        expect(dropped.files.map((entry) => entry.relativePath)).toEqual([
            'kept.txt',
        ]);
    });

    it('falls back to the flat file list without entries', async () => {
        const dropped = await collectDroppedFiles(
            transfer([], [new File(['x'], 'plain.txt')]),
        );
        expect(dropped.files.map((entry) => entry.relativePath)).toEqual([
            'plain.txt',
        ]);
    });

    it('stops at the most a drop is walked for, and says so', async () => {
        const many = Array.from({ length: MAX_DROPPED_FILES + 5 }, (_, index) =>
            fileEntry(`f${index}.txt`),
        );
        const dropped = await collectDroppedFiles(
            transfer([folder('big', many, 1000)]),
        );

        expect(dropped.files).toHaveLength(MAX_DROPPED_FILES);
        expect(dropped.truncated).toBe(true);
    });
});
