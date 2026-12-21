import { FilePlusIcon, FolderPlusIcon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { collectDroppedFiles } from './collect-dropped';
import { relativePathOf } from './upload-plan';
import type { PickedFile } from './upload-plan';

/**
 * Choose files or a whole folder, by button or by dropping them here. A
 * folder keeps each file's path inside it (`webkitdirectory` for the picker,
 * `webkitGetAsEntry()` for a drop). Hands back what was chosen; checking it
 * against the limits is the caller's.
 */
export function FileChooser({
    onPick,
    disabled = false,
    hint = 'Drop files or a folder here, or',
    filesLabel = 'Choose files',
    folderLabel = 'Choose a folder',
    testId = 'choose',
    className,
}: {
    onPick: (picked: PickedFile[], truncated: boolean) => void;
    disabled?: boolean;
    hint?: string;
    /** What the buttons say, for a page with more than one chooser. */
    filesLabel?: string;
    folderLabel?: string;
    testId?: string;
    className?: string;
}) {
    const filesInput = useRef<HTMLInputElement>(null);
    const folderInput = useRef<HTMLInputElement>(null);
    const [dragging, setDragging] = useState(false);

    useEffect(() => {
        // Not a React prop: set as the attribute browsers read.
        folderInput.current?.setAttribute('webkitdirectory', '');
    }, []);

    const fromInput = (input: HTMLInputElement) => {
        const picked = Array.from(input.files ?? []).map((file) => ({
            file,
            relativePath: relativePathOf(file),
        }));
        // Choosing the same files again must fire change again.
        input.value = '';

        if (picked.length > 0) {
            onPick(picked, false);
        }
    };

    return (
        <div
            data-dragging={dragging ? 'true' : undefined}
            onDragOver={(event) => {
                if (disabled) {
                    return;
                }

                event.preventDefault();
                setDragging(true);
            }}
            onDragLeave={() => setDragging(false)}
            onDrop={(event) => {
                event.preventDefault();
                setDragging(false);

                if (disabled) {
                    return;
                }

                void collectDroppedFiles(event.dataTransfer).then(
                    ({ files, truncated }) => {
                        if (files.length > 0) {
                            onPick(files, truncated);
                        }
                    },
                );
            }}
            className={cn(
                'flex min-w-0 flex-wrap items-center gap-2 rounded-lg border border-dashed border-border p-3 text-sm text-muted-foreground',
                dragging && 'border-primary bg-primary/5',
                className,
            )}
        >
            <span className="min-w-0 basis-full sm:basis-auto">{hint}</span>
            <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={disabled}
                onClick={() => filesInput.current?.click()}
            >
                <FilePlusIcon aria-hidden="true" />
                {filesLabel}
            </Button>
            <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={disabled}
                onClick={() => folderInput.current?.click()}
            >
                <FolderPlusIcon aria-hidden="true" />
                {folderLabel}
            </Button>
            <input
                ref={filesInput}
                type="file"
                multiple
                hidden
                data-testid={`${testId}-files`}
                onChange={(event) => fromInput(event.currentTarget)}
            />
            <input
                ref={folderInput}
                type="file"
                multiple
                hidden
                data-testid={`${testId}-folder`}
                onChange={(event) => fromInput(event.currentTarget)}
            />
        </div>
    );
}
