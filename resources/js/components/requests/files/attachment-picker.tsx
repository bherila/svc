import { XIcon } from 'lucide-react';
import { useId, useState } from 'react';
import { FileChooser } from '@/components/requests/files/file-chooser';
import {
    fileCountLabel,
    formatFileBytes,
} from '@/components/requests/files/file-tree';
import { checkSelection } from '@/components/requests/files/upload-plan';
import type { PickedFile } from '@/components/requests/files/upload-plan';
import { Button } from '@/components/ui/button';
import { MAX_DROPPED_FILES } from './collect-dropped';

/** How many refused files are named; the rest are counted. */
const REFUSALS_NAMED = 5;

/**
 * Files chosen to go with something not yet sent (a new request, a reply):
 * a drop zone and pickers, the chosen files with a way to take each back, and
 * why any were left out. Nothing is uploaded here; the form hands `value` to
 * the uploader once what it sends exists.
 */
export function AttachmentPicker({
    maxFileBytes,
    value,
    onChange,
    disabled = false,
    label = 'Files',
}: {
    maxFileBytes: number;
    value: PickedFile[];
    onChange: (next: PickedFile[]) => void;
    disabled?: boolean;
    label?: string;
}) {
    const listId = useId();
    const [refused, setRefused] = useState<
        { relativePath: string; reason: string }[]
    >([]);
    const [truncated, setTruncated] = useState(false);
    const bytes = value.reduce((sum, entry) => sum + entry.file.size, 0);

    return (
        <div className="grid min-w-0 grid-cols-1 gap-2">
            <FileChooser
                disabled={disabled}
                onPick={(picked, cut) => {
                    const check = checkSelection(
                        picked,
                        maxFileBytes,
                        value.map((entry) => entry.relativePath),
                    );
                    setRefused(check.refused);
                    setTruncated(cut);

                    if (check.accepted.length > 0) {
                        onChange([...value, ...check.accepted]);
                    }
                }}
            />
            <div role="status" className="grid min-w-0 grid-cols-1 gap-1">
                {truncated && (
                    <p className="text-sm text-destructive">
                        Only the first{' '}
                        {MAX_DROPPED_FILES.toLocaleString('en-US')} files of
                        that drop were read. Add the rest separately.
                    </p>
                )}
                {refused.length > 0 && (
                    <div className="grid min-w-0 grid-cols-1 gap-0.5 text-sm text-destructive">
                        <p>{fileCountLabel(refused.length)} left out:</p>
                        <ul className="grid min-w-0 grid-cols-1 gap-0.5">
                            {refused.slice(0, REFUSALS_NAMED).map((entry) => (
                                <li
                                    key={entry.relativePath}
                                    className="min-w-0 wrap-anywhere"
                                >
                                    {entry.relativePath}: {entry.reason}
                                </li>
                            ))}
                        </ul>
                        {refused.length > REFUSALS_NAMED && (
                            <p>
                                and{' '}
                                {fileCountLabel(
                                    refused.length - REFUSALS_NAMED,
                                )}{' '}
                                more.
                            </p>
                        )}
                    </div>
                )}
            </div>
            {value.length > 0 && (
                <div className="grid min-w-0 grid-cols-1 gap-1">
                    <div className="flex min-w-0 flex-wrap items-baseline justify-between gap-x-3 gap-y-1 text-sm">
                        <span id={listId} className="font-medium">
                            {label}: {fileCountLabel(value.length)} ·{' '}
                            {formatFileBytes(bytes)}
                        </span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            disabled={disabled}
                            onClick={() => {
                                onChange([]);
                                setRefused([]);
                            }}
                        >
                            Remove all
                        </Button>
                    </div>
                    <ul
                        aria-labelledby={listId}
                        tabIndex={0}
                        className="grid max-h-48 min-w-0 grid-cols-1 gap-0.5 overflow-y-auto rounded-md border p-1 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        {value.map((entry) => (
                            <li
                                key={entry.relativePath}
                                className="flex min-w-0 items-center gap-2 px-1.5 py-0.5 text-sm"
                            >
                                <span className="min-w-0 flex-1 wrap-anywhere">
                                    {entry.relativePath}
                                </span>
                                <span className="shrink-0 text-muted-foreground tabular-nums">
                                    {formatFileBytes(entry.file.size)}
                                </span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    disabled={disabled}
                                    aria-label={`Remove ${entry.relativePath}`}
                                    onClick={() =>
                                        onChange(
                                            value.filter(
                                                (other) => other !== entry,
                                            ),
                                        )
                                    }
                                >
                                    <XIcon aria-hidden="true" />
                                </Button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </div>
    );
}
