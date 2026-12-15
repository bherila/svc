import { FieldError, FormField } from '@/components/form-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { OptionSelect } from '@/components/ui/option-select';
import type { SelectOption } from '@/components/ui/option-select';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';
import type {
    RequestDetail,
    RequestFormOptions,
    RequestOption,
} from '@/types/requests';

/** The fields a request is created with, as the form holds them: strings, `''` for none. */
export type RequestFormData = {
    kind: string;
    title: string;
    body: string;
    priority: string;
    project: string;
    needed_by: string;
    budget_band: string;
};

export type RequestFormErrors = Partial<Record<string, string>>;

/** A blank request, priced at the server's default priority where it offers one. */
export function emptyRequestForm(options: RequestFormOptions): RequestFormData {
    const normal = options.priorities.find(
        (option) => option.value === 'normal',
    );

    return {
        kind: '',
        title: '',
        body: '',
        priority: normal?.value ?? options.priorities[0]?.value ?? '',
        project: '',
        needed_by: '',
        budget_band: '',
    };
}

/** The form's values for an existing request. */
export function requestFormFrom(
    request: RequestDetail,
    projectValue: string | null,
): RequestFormData {
    return {
        kind: request.kind,
        title: request.title,
        body: request.body,
        priority: request.priority,
        project: projectValue ?? '',
        needed_by: request.needed_by ?? '',
        budget_band: request.budget_band ?? '',
    };
}

/** What the store and update routes take: an absent optional field is `null`, not `''`. */
export function requestPayload(data: RequestFormData) {
    return {
        kind: data.kind,
        title: data.title,
        body: data.body,
        priority: data.priority,
        project: data.project === '' ? null : data.project,
        needed_by: data.needed_by === '' ? null : data.needed_by,
        budget_band: data.budget_band === '' ? null : data.budget_band,
    };
}

/** Options for a `Select`, with a leading "none" choice where the field is optional. */
export function selectOptions(
    options: RequestOption[],
    none?: string,
): SelectOption[] {
    const listed = options.map((option) => ({
        value: option.value,
        label: option.label,
    }));

    return none === undefined
        ? listed
        : [{ value: '', label: none }, ...listed];
}

function KindCards({
    value,
    kinds,
    disabled,
    error,
    onChange,
}: {
    value: string;
    kinds: RequestOption[];
    disabled: boolean;
    error: string | undefined;
    onChange: (value: string) => void;
}) {
    return (
        <fieldset
            className="grid min-w-0 grid-cols-1 gap-2.5"
            aria-describedby={
                error === undefined ? undefined : 'request-kind-error'
            }
        >
            <legend className="mb-2.5 text-sm font-medium">
                What kind of request is it?
            </legend>
            <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,12rem),1fr))] gap-2.5">
                {kinds.map((kind) => {
                    const chosen = kind.value === value;

                    return (
                        <Button
                            key={kind.value}
                            type="button"
                            variant="outline"
                            aria-pressed={chosen}
                            disabled={disabled}
                            onClick={() => onChange(kind.value)}
                            className={cn(
                                'h-auto min-h-16 flex-col items-start justify-start gap-1 px-3.5 py-3 text-left whitespace-normal',
                                chosen &&
                                    'border-foreground ring-1 ring-foreground',
                            )}
                        >
                            <span className="font-medium wrap-anywhere">
                                {kind.label}
                            </span>
                            {kind.description !== null && (
                                <span className="text-xs font-normal wrap-anywhere text-muted-foreground">
                                    {kind.description}
                                </span>
                            )}
                        </Button>
                    );
                })}
            </div>
            {error !== undefined && (
                <FieldError id="request-kind">{error}</FieldError>
            )}
        </fieldset>
    );
}

function PrioritySegments({
    value,
    priorities,
    disabled,
    error,
    onChange,
}: {
    value: string;
    priorities: RequestOption[];
    disabled: boolean;
    error: string | undefined;
    onChange: (value: string) => void;
}) {
    return (
        <fieldset
            className="grid min-w-0 grid-cols-1 gap-2"
            aria-describedby={
                error === undefined ? undefined : 'request-priority-error'
            }
        >
            <legend className="mb-2 text-sm font-medium">Priority</legend>
            <div className="inline-flex w-fit max-w-full flex-wrap gap-0.5 rounded-lg bg-muted p-0.5">
                {priorities.map((priority) => {
                    const chosen = priority.value === value;

                    return (
                        <Button
                            key={priority.value}
                            type="button"
                            size="sm"
                            variant={chosen ? 'outline' : 'ghost'}
                            aria-pressed={chosen}
                            disabled={disabled}
                            title={priority.description ?? undefined}
                            onClick={() => onChange(priority.value)}
                            className={cn(
                                'min-h-8 pointer-coarse:min-h-11',
                                chosen
                                    ? 'font-semibold shadow-xs'
                                    : 'text-muted-foreground',
                            )}
                        >
                            {priority.label}
                        </Button>
                    );
                })}
            </div>
            {error !== undefined && (
                <FieldError id="request-priority">{error}</FieldError>
            )}
        </fieldset>
    );
}

/**
 * The fields of a request, for the portal's New request page and the
 * operator's "Log a request" and "Edit details" dialogs.
 *
 * `cards` lays the kind out as picture cards and priority as a segmented
 * control, the way a client meets them; `compact` makes both of them selects,
 * for a dialog. Every select is given its `items`, so a trigger prints "Change"
 * rather than `change`.
 */
export function RequestFormFields({
    data,
    errors,
    options,
    setField,
    disabled = false,
    layout = 'cards',
}: {
    data: RequestFormData;
    errors: RequestFormErrors;
    options: RequestFormOptions;
    setField: (field: keyof RequestFormData, value: string) => void;
    disabled?: boolean;
    layout?: 'cards' | 'compact';
}) {
    const { limits } = options;

    return (
        <div className="grid min-w-0 grid-cols-1 gap-6">
            {layout === 'cards' ? (
                <KindCards
                    value={data.kind}
                    kinds={options.kinds}
                    disabled={disabled}
                    error={errors.kind}
                    onChange={(value) => setField('kind', value)}
                />
            ) : (
                <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,12rem),1fr))] gap-4">
                    <FormField label="Kind" error={errors.kind}>
                        {(id, aria) => (
                            <OptionSelect
                                id={id}
                                {...aria}
                                disabled={disabled}
                                placeholder="Choose a kind"
                                value={data.kind}
                                options={selectOptions(options.kinds)}
                                onValueChange={(value) =>
                                    setField('kind', value)
                                }
                            />
                        )}
                    </FormField>
                    <FormField label="Priority" error={errors.priority}>
                        {(id, aria) => (
                            <OptionSelect
                                id={id}
                                {...aria}
                                disabled={disabled}
                                value={data.priority}
                                options={selectOptions(options.priorities)}
                                onValueChange={(value) =>
                                    setField('priority', value)
                                }
                            />
                        )}
                    </FormField>
                </div>
            )}

            <FormField label="Title" error={errors.title}>
                {(id, aria) => (
                    <Input
                        id={id}
                        {...aria}
                        required
                        disabled={disabled}
                        maxLength={limits.title_max}
                        value={data.title}
                        onChange={(event) =>
                            setField('title', event.target.value)
                        }
                    />
                )}
            </FormField>

            <FormField
                label="Describe it"
                hint="Don’t paste passwords or keys; access is arranged separately."
                error={errors.body}
            >
                {(id, aria) => (
                    <Textarea
                        id={id}
                        {...aria}
                        required
                        rows={6}
                        disabled={disabled}
                        maxLength={limits.body_max}
                        value={data.body}
                        onChange={(event) =>
                            setField('body', event.target.value)
                        }
                        className="min-h-36"
                    />
                )}
            </FormField>

            <div className="grid grid-cols-[repeat(auto-fit,minmax(min(100%,12rem),1fr))] gap-4">
                <FormField label="Project" error={errors.project}>
                    {(id, aria) => (
                        <OptionSelect
                            id={id}
                            {...aria}
                            disabled={disabled}
                            value={data.project}
                            options={selectOptions(
                                options.projects,
                                'No project yet',
                            )}
                            onValueChange={(value) =>
                                setField('project', value)
                            }
                        />
                    )}
                </FormField>
                <FormField
                    label="Needed by (optional)"
                    error={errors.needed_by}
                >
                    {(id, aria) => (
                        <Input
                            id={id}
                            {...aria}
                            type="date"
                            disabled={disabled}
                            min={limits.needed_by_min}
                            max={limits.needed_by_max}
                            value={data.needed_by}
                            onChange={(event) =>
                                setField('needed_by', event.target.value)
                            }
                        />
                    )}
                </FormField>
                <FormField label="Budget (optional)" error={errors.budget_band}>
                    {(id, aria) => (
                        <OptionSelect
                            id={id}
                            {...aria}
                            disabled={disabled}
                            value={data.budget_band}
                            options={selectOptions(
                                options.budget_bands,
                                'No budget given',
                            )}
                            onValueChange={(value) =>
                                setField('budget_band', value)
                            }
                        />
                    )}
                </FormField>
            </div>

            {layout === 'cards' && (
                <PrioritySegments
                    value={data.priority}
                    priorities={options.priorities}
                    disabled={disabled}
                    error={errors.priority}
                    onChange={(value) => setField('priority', value)}
                />
            )}
        </div>
    );
}
