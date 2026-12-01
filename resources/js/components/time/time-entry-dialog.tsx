import { useMemo, useRef, useState } from 'react';
import { DurationField } from '@/components/time/duration-field';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Textarea } from '@/components/ui/textarea';
import { apiRequest, newIdempotencyKey } from '@/lib/api';
import type { ApiSchema } from '@/lib/api';
import { refreshPageProps } from '@/lib/refresh-page-props';
import { todayIn } from '@/lib/time';
import type { CompanyOption, TimeEntry } from '@/types/time-sheet';

/** Sentinel for the clearing option; task ids are uuids, so it collides with none. */
const NO_TASK = '__no_task__';

type Draft = {
    billing_rate: string;
    currency: string;
    project_id: string;
    task_id: string;
    worked_on: string;
    minutes: number;
    description: string;
    is_billable: boolean;
    is_deferred: boolean;
    is_visible_to_client: boolean;
    client_visible_description: string;
};

function draftFor(
    company: CompanyOption,
    entry: TimeEntry | null,
    timezone: string,
    initialProjectId: string | null,
): Draft {
    if (entry !== null) {
        return {
            billing_rate: '',
            currency: '',
            project_id: entry.project.id,
            task_id: entry.task?.id ?? '',
            worked_on: entry.worked_on,
            minutes: entry.minutes,
            description: entry.description ?? '',
            is_billable: entry.is_billable,
            is_deferred: entry.is_deferred,
            is_visible_to_client: entry.is_visible_to_client,
            client_visible_description: entry.client_visible_description ?? '',
        };
    }

    const loggable =
        company.projects.find(
            (project) =>
                project.can_log_time && project.id === initialProjectId,
        ) ?? company.projects.find((project) => project.can_log_time);

    return {
        billing_rate: '',
        currency: loggable?.rate_override?.currency ?? '',
        project_id: loggable?.id ?? '',
        task_id: '',
        // Read now, on the workspace's calendar. A date sent from the server
        // would be right at render and wrong by morning - this page is meant
        // to be left open.
        worked_on: todayIn(timezone),
        minutes: 30,
        description: '',
        is_billable: true,
        is_deferred: false,
        is_visible_to_client: false,
        client_visible_description: '',
    };
}

/**
 * Log or amend one entry.
 *
 * Creation and amendment are the same form because they describe the same
 * thing; only the endpoint differs. Amendment sends the version it read, so a
 * row changed elsewhere is refused rather than silently overwritten.
 */
export function TimeEntryDialog({
    timezone,
    initialProjectId = null,
    company,
    entry,
    open,
    onOpenChange,
}: {
    timezone: string;
    initialProjectId?: string | null;
    company: CompanyOption;
    entry: TimeEntry | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const [draft, setDraft] = useState<Draft>(() =>
        draftFor(company, entry, timezone, initialProjectId),
    );
    const [saving, setSaving] = useState(false);
    const attempt = useRef<{ body: string; key: string } | null>(null);
    const [error, setError] = useState<string | null>(null);

    const project = useMemo(
        () =>
            company.projects.find(
                (candidate) => candidate.id === draft.project_id,
            ),
        [company.projects, draft.project_id],
    );

    const set = <K extends keyof Draft>(key: K, value: Draft[K]) => {
        setDraft((current) => ({ ...current, [key]: value }));
    };

    const clientDescription =
        draft.client_visible_description.trim() || draft.description.trim();

    const submit = async () => {
        if (saving) {
            return;
        }

        setError(null);
        setSaving(true);

        const shared = {
            worked_on: draft.worked_on,
            minutes: draft.minutes,
            description: draft.description,
            is_billable: draft.is_billable,
            is_deferred: draft.is_deferred,
            is_visible_to_client: draft.is_visible_to_client,
            client_visible_description:
                draft.client_visible_description.trim() || null,
        };

        const taskId = draft.task_id === '' ? null : draft.task_id;

        const url = entry === null ? project?.log_time_url : entry.update_url;

        if (!url) {
            setSaving(false);
            setError('This action is no longer available. Reload the page.');

            return;
        }

        let rateOverride: { billing_rate_amount?: number; currency?: string } =
            {};

        if (
            entry === null &&
            project?.rate_override &&
            draft.billing_rate.trim() !== ''
        ) {
            const rate = draft.billing_rate.trim();
            const [whole, fraction = ''] = rate.split('.');
            const amount =
                Number(whole) * 100 + Number(fraction.padEnd(2, '0'));

            if (
                !/^\d+(?:\.\d{1,2})?$/.test(rate) ||
                !Number.isSafeInteger(amount) ||
                !/^[A-Z]{3}$/.test(draft.currency)
            ) {
                setError(
                    'Enter a non-negative hourly rate with up to two decimal places and a three-letter currency.',
                );
                setSaving(false);

                return;
            }

            rateOverride = {
                billing_rate_amount: amount,
                currency: draft.currency,
            };
        }

        const body =
            entry === null
                ? ({
                      entries: [
                          {
                              ...shared,
                              ...rateOverride,
                              project_id: draft.project_id,
                              task_id: taskId,
                          },
                      ],
                  } satisfies ApiSchema<'TimeLogRequest'>)
                : ({
                      ...shared,
                      task_id: taskId,
                      expected_version: entry.version,
                  } satisfies ApiSchema<'TimeUpdateRequest'>);
        const fingerprint = JSON.stringify(body);

        if (attempt.current?.body !== fingerprint) {
            attempt.current = { body: fingerprint, key: newIdempotencyKey() };
        }

        const result = await apiRequest(
            entry === null ? 'POST' : 'PATCH',
            url,
            body,
            attempt.current.key,
        );

        if (!result.ok) {
            setError(result.message);
            setSaving(false);

            return;
        }

        void refreshPageProps({
            onFinish: () => {
                setSaving(false);
                onOpenChange(false);
            },
        });
    };

    const loggable = company.projects.filter(
        (candidate) => candidate.can_log_time,
    );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] grid-cols-1 overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {entry === null ? 'Log time' : 'Edit time entry'}
                    </DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {entry === null
                            ? `Against ${company.name}.`
                            : 'Only entries that have not been sent to a client can be changed.'}
                    </DialogDescription>
                </DialogHeader>

                <div className="grid grid-cols-1 gap-4">
                    {entry === null && (
                        <div className="grid grid-cols-1 gap-1.5">
                            <Label htmlFor="project">Project</Label>
                            <Select
                                // The trigger renders the raw value unless the
                                // root is told the labels, so choosing a
                                // project used to leave a UUID in the field.
                                items={loggable.map((candidate) => ({
                                    value: candidate.id,
                                    label: candidate.name,
                                }))}
                                value={draft.project_id}
                                onValueChange={(value: string | null) => {
                                    set('project_id', value ?? '');
                                    set('task_id', '');
                                    set('billing_rate', '');
                                    set(
                                        'currency',
                                        company.projects.find(
                                            (candidate) =>
                                                candidate.id === value,
                                        )?.rate_override?.currency ?? '',
                                    );
                                }}
                            >
                                <SelectTrigger id="project" className="w-full">
                                    <SelectValue placeholder="Choose a project" />
                                </SelectTrigger>
                                <SelectContent>
                                    {loggable.map((candidate) => (
                                        <SelectItem
                                            key={candidate.id}
                                            value={candidate.id}
                                        >
                                            {candidate.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    )}

                    {/* Offered while editing too: the project cannot change
                        on an existing entry, so its tasks stay valid, and an
                        entry filed against the wrong one was otherwise stuck
                        with it for good. */}
                    {project !== undefined && project.tasks.length > 0 && (
                        <div className="grid grid-cols-1 gap-1.5">
                            <Label htmlFor="task">Task</Label>
                            <Select
                                items={[
                                    { value: NO_TASK, label: 'No task' },
                                    ...project.tasks.map((task) => ({
                                        value: task.id,
                                        label: task.title,
                                    })),
                                ]}
                                value={
                                    draft.task_id === ''
                                        ? NO_TASK
                                        : draft.task_id
                                }
                                onValueChange={(value: string | null) =>
                                    set(
                                        'task_id',
                                        value === null || value === NO_TASK
                                            ? ''
                                            : value,
                                    )
                                }
                            >
                                <SelectTrigger id="task" className="w-full">
                                    <SelectValue placeholder="No task" />
                                </SelectTrigger>
                                <SelectContent>
                                    {/* A task is optional, so the list has
                                            to be able to say so. Without this
                                            the choice is one-way: nothing in
                                            the menu returns the entry to
                                            unattributed once a task is
                                            picked. */}
                                    <SelectItem value={NO_TASK}>
                                        No task
                                    </SelectItem>
                                    {project.tasks.map((task) => (
                                        <SelectItem
                                            key={task.id}
                                            value={task.id}
                                        >
                                            {task.title}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    )}

                    {entry === null && project?.rate_override && (
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="grid grid-cols-1 gap-1.5">
                                <Label htmlFor="billing-rate">
                                    Hourly rate
                                </Label>
                                <Input
                                    id="billing-rate"
                                    inputMode="decimal"
                                    placeholder="Use the agreement rate"
                                    value={draft.billing_rate}
                                    onChange={(event) =>
                                        set('billing_rate', event.target.value)
                                    }
                                />
                            </div>
                            <div className="grid grid-cols-1 gap-1.5">
                                <Label htmlFor="rate-currency">Currency</Label>
                                <Input
                                    id="rate-currency"
                                    maxLength={3}
                                    value={draft.currency}
                                    onChange={(event) =>
                                        set(
                                            'currency',
                                            event.target.value.toUpperCase(),
                                        )
                                    }
                                />
                            </div>
                        </div>
                    )}

                    <div className="grid grid-cols-1 gap-4">
                        <div className="grid grid-cols-1 gap-1.5">
                            <Label htmlFor="worked_on">Date</Label>
                            <Input
                                id="worked_on"
                                type="date"
                                value={draft.worked_on}
                                onChange={(event) =>
                                    set('worked_on', event.target.value)
                                }
                            />
                        </div>
                        <DurationField
                            minutes={draft.minutes}
                            onChange={(minutes) => set('minutes', minutes)}
                        />
                    </div>

                    <div className="grid grid-cols-1 gap-1.5">
                        <Label htmlFor="description">Work performed</Label>
                        <Textarea
                            id="description"
                            rows={3}
                            value={draft.description}
                            onChange={(event) =>
                                set('description', event.target.value)
                            }
                            placeholder="What was done"
                        />
                        <p className="text-xs text-muted-foreground">
                            Also used as the client-facing description unless
                            you enter an override below. Visibility decides
                            whether the client can read it.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-x-6 gap-y-3">
                        <Label className="flex items-center gap-2 font-normal">
                            <Switch
                                checked={draft.is_billable}
                                onCheckedChange={(checked: boolean) =>
                                    set('is_billable', checked)
                                }
                            />
                            Billable
                        </Label>
                        <Label className="flex items-center gap-2 font-normal">
                            <Switch
                                checked={draft.is_deferred}
                                onCheckedChange={(checked: boolean) =>
                                    set('is_deferred', checked)
                                }
                            />
                            Deferred
                        </Label>
                        <Label className="flex items-center gap-2 font-normal">
                            <Switch
                                checked={draft.is_visible_to_client}
                                onCheckedChange={(checked: boolean) =>
                                    set('is_visible_to_client', checked)
                                }
                            />
                            Visible to client
                        </Label>
                    </div>

                    {draft.is_visible_to_client && (
                        <div className="grid grid-cols-1 gap-1.5">
                            <Label htmlFor="client_description">
                                Client-facing description (optional)
                            </Label>
                            <Textarea
                                id="client_description"
                                rows={2}
                                value={draft.client_visible_description}
                                onChange={(event) =>
                                    set(
                                        'client_visible_description',
                                        event.target.value,
                                    )
                                }
                                placeholder="Leave blank to use the work description"
                            />
                            <p className="text-xs text-muted-foreground">
                                An override replaces the work description for
                                the client. Clear it to inherit future work
                                description edits too.
                            </p>
                            <blockquote className="border-l-2 pl-3 text-sm">
                                <p className="mb-1 font-medium">
                                    Client preview
                                </p>
                                <p className="wrap-anywhere whitespace-pre-wrap text-muted-foreground">
                                    {clientDescription ||
                                        'Add a work description to preview it here.'}
                                </p>
                            </blockquote>
                        </div>
                    )}

                    {error !== null && (
                        <p className="text-sm text-destructive" role="alert">
                            {error}
                        </p>
                    )}
                </div>

                <DialogFooter>
                    <DialogClose
                        render={
                            <Button variant="outline" type="button">
                                Cancel
                            </Button>
                        }
                    />
                    <Button
                        type="button"
                        onClick={submit}
                        disabled={
                            saving ||
                            draft.description.trim() === '' ||
                            (entry === null && draft.project_id === '')
                        }
                    >
                        {entry === null ? 'Log time' : 'Save changes'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
