import { useRef, useState } from 'react';
import { FormField, useFocusFirstInvalid } from '@/components/form-field';
import { ProposalItemsEditor } from '@/components/proposals/proposal-items-editor';
import { ProposalRateField } from '@/components/proposals/proposal-rate-field';
import {
    requestFormFrom,
    requestPayload,
    selectOptions,
} from '@/components/requests/request-form-fields';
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
import { OptionSelect } from '@/components/ui/option-select';
import { useUnknownWriteGuard } from '@/hooks/use-unknown-write-guard';
import { apiRequest, newIdempotencyKey } from '@/lib/api';
import type { ApiResult } from '@/lib/api';
import { formatMoney } from '@/lib/money';
import {
    newProposalItem,
    proposalItemErrors,
    proposalItemsFrom,
} from '@/lib/proposal-items';
import type { ProposalItemErrors, ProposalItemRow } from '@/lib/proposal-items';
import { RATE_NOT_AN_AMOUNT, rateFrom, rateText } from '@/lib/proposal-rate';
import { refreshPageProps } from '@/lib/refresh-page-props';
import { cn } from '@/lib/utils';
import type {
    RequestAction,
    RequestDetail,
    RequestOption,
    RequestWhereWorkGoes,
    RequestWorkDestination,
} from '@/types/requests';

type Saved = { version: string };
type Errors = Partial<Record<string, string>>;

/**
 * One approval, held until its outcome is known: the project save and the
 * approval each keep their idempotency key, so a retry after a lost answer
 * replays what already happened instead of doing it again.
 */
type Attempt = {
    project: string;
    saveKey: string;
    approveKey: string;
    uncertain: boolean;
    /** The version the project save produced, once it is confirmed. */
    saved?: string;
    approved: boolean;
};

type Destination = 'existing' | 'proposal';

/** The draft form's own fields, besides its items, that show their refusal under them. */
const DRAWN_FIELDS = ['hourly_rate_amount', 'valid_until'];

/** One project's agreement, in words: its terms, or its hourly rate. */
export function destinationTerms(destination: RequestWorkDestination): string {
    if (destination.hourly_rate !== null) {
        return `Hourly at ${formatMoney(destination.hourly_rate.amount, destination.hourly_rate.currency)}`;
    }

    return destination.terms ?? '';
}

/** Why a proposal cannot be drafted from here, or null when it can. */
export function proposalUnavailable(
    whereWorkGoes: RequestWhereWorkGoes | null,
): string | null {
    if (whereWorkGoes === null) {
        return 'Only a workspace owner or admin can send a proposal.';
    }

    return whereWorkGoes.proposal_url === null
        ? 'This request already has a proposal out. Settle that one first.'
        : null;
}

/** What drafting a new engagement leads to: a project of its own, unless the request is already on one. */
export function newEngagementNote(currentProject: string | null): string {
    const accepted =
        currentProject === null
            ? 'When the client accepts, SVC approves the request and creates a project for the work.'
            : `When the client accepts, SVC approves the request, which stays on ${currentProject}. For a separate project, take it off that one first.`;

    return `Drafts a proposal from this request. Send it from the request once it reads right. ${accepted}`;
}

function versionOf(result: Extract<ApiResult<Saved>, { ok: true }>) {
    return typeof result.data?.version === 'string' &&
        result.data.version.trim() !== ''
        ? result.data.version
        : null;
}

function ApproveForm({
    action,
    request,
    updateUrl,
    assignee,
    projectValue,
    projects,
    whereWorkGoes,
    onDone,
}: {
    action: RequestAction;
    request: RequestDetail;
    updateUrl: string | null;
    assignee: string | null;
    projectValue: string | null;
    projects: RequestOption[];
    whereWorkGoes: RequestWhereWorkGoes | null;
    onDone: () => void;
}) {
    const [destination, setDestination] = useState<Destination>('existing');
    const [project, setProject] = useState(projectValue ?? '');
    /** The project a proposal for extra work is for; null for a new engagement. */
    const [proposalProject, setProposalProject] = useState<string | null>(null);
    const [items, setItems] = useState<ProposalItemRow[]>(() =>
        whereWorkGoes === null
            ? []
            : [
                  newProposalItem(
                      whereWorkGoes.proposal_items.cadences[0].value,
                      request.title,
                  ),
              ],
    );
    const [itemErrors, setItemErrors] = useState<ProposalItemErrors>({});
    /** Submits refused, so the same mistake twice still moves focus to it. */
    const [refusals, setRefusals] = useState(0);
    const form = useRef<HTMLFormElement>(null);
    const [validUntil, setValidUntil] = useState('');
    /** The rate as typed; null until it is, when the retainer's stands. */
    const [typedRate, setTypedRate] = useState<string | null>(null);
    const defaultRate =
        proposalProject === null
            ? (whereWorkGoes?.proposal_rate ?? null)
            : (whereWorkGoes?.destinations.find(
                  (row) => row.project === proposalProject,
              )?.proposal_rate ?? null);
    const rate = typedRate ?? rateText(defaultRate);
    const proposalAttempt = useRef<{ key: string; body: object } | null>(null);
    const [errors, setErrors] = useState<Errors>({});
    const [processing, setProcessing] = useState(false);
    const [unresolved, setUnresolved] = useState(false);
    const attempt = useRef<Attempt | null>(null);

    useFocusFirstInvalid(
        form,
        Object.keys(itemErrors).length === 0 && !errors.hourly_rate_amount
            ? ''
            : String(refusals),
    );

    useUnknownWriteGuard(
        () =>
            (attempt.current !== null && !attempt.current.approved) ||
            proposalAttempt.current !== null,
        () =>
            setErrors({
                expected_version:
                    'Check the original change before leaving this page.',
            }),
    );

    const refused = (
        original: { uncertain: boolean },
        result: Extract<ApiResult<Saved>, { ok: false }>,
        forget: () => void,
    ) => {
        setErrors({
            expected_version: result.message,
            ...Object.fromEntries(
                Object.entries(result.errors ?? {}).map(([field, messages]) => [
                    field,
                    messages[0],
                ]),
            ),
        });
        original.uncertain ||=
            result.status === 0 ||
            result.status === 408 ||
            result.status >= 500;
        setUnresolved(original.uncertain);

        if (!original.uncertain) {
            forget();
        }
    };

    const forgetApproval = () => {
        attempt.current = null;
    };

    const draftProposal = async () => {
        const url = whereWorkGoes?.proposal_url ?? null;

        if (url === null || whereWorkGoes === null) {
            return;
        }

        const entered = proposalItemsFrom(items);

        const hourly = rateFrom(rate);

        if (!entered.ok || hourly === 'invalid') {
            setErrors(
                hourly === 'invalid'
                    ? { hourly_rate_amount: RATE_NOT_AN_AMOUNT }
                    : {},
            );
            setItemErrors(entered.ok ? {} : entered.errors);
            setRefusals((count) => count + 1);

            return;
        }

        proposalAttempt.current ??= {
            key: newIdempotencyKey(),
            body: {
                expected_version: request.version,
                currency: whereWorkGoes.currency,
                hourly_rate_amount: hourly,
                ...(proposalProject === null
                    ? {}
                    : { project: proposalProject }),
                ...(validUntil === '' ? {} : { valid_until: validUntil }),
                items: entered.items,
            },
        };
        const original = { uncertain: unresolved };
        setErrors({});
        setItemErrors({});
        setProcessing(true);

        try {
            const drafted = await apiRequest<Saved>(
                'POST',
                url,
                proposalAttempt.current.body,
                proposalAttempt.current.key,
            );

            if (!drafted.ok) {
                refused(original, drafted, () => {
                    proposalAttempt.current = null;
                });
                const { rows, other } = proposalItemErrors(
                    drafted.errors ?? {},
                    items,
                );
                setItemErrors(rows);
                setRefusals((count) => count + 1);

                // Said once: the summary only repeats what each field now says.
                if (
                    Object.keys(rows).length > 0 &&
                    other.every((name) => DRAWN_FIELDS.includes(name))
                ) {
                    setErrors((all) =>
                        Object.fromEntries(
                            Object.entries(all).filter(([name]) =>
                                DRAWN_FIELDS.includes(name),
                            ),
                        ),
                    );
                }

                return;
            }

            await refreshPageProps({ requireSuccess: true });
            proposalAttempt.current = null;
            setUnresolved(false);
            onDone();
        } catch {
            setUnresolved(true);
            setErrors({
                expected_version:
                    'The proposal could not be confirmed on this page. Check the request before drafting again.',
            });
        } finally {
            setProcessing(false);
        }
    };

    const submit = async () => {
        if (project === '') {
            setErrors({ project: 'Choose the project this work goes to.' });

            return;
        }

        attempt.current ??= {
            project,
            saveKey: newIdempotencyKey(),
            approveKey: newIdempotencyKey(),
            uncertain: false,
            approved: false,
        };
        const original = attempt.current;
        setErrors({});
        setProcessing(true);

        try {
            let version = original.saved ?? request.version;

            // The project first, then the approval against the version that
            // save produced: approving with the version on screen would be
            // refused as stale the moment the project change landed.
            if (
                original.saved === undefined &&
                original.project !== (projectValue ?? '') &&
                updateUrl !== null
            ) {
                const saved = await apiRequest<Saved>(
                    'PATCH',
                    updateUrl,
                    {
                        ...requestPayload(
                            requestFormFrom(request, original.project),
                        ),
                        assignee,
                        expected_version: request.version,
                    },
                    original.saveKey,
                );

                if (!saved.ok) {
                    refused(original, saved, forgetApproval);

                    return;
                }

                const next = versionOf(saved);

                if (next === null) {
                    original.uncertain = true;
                    setUnresolved(true);
                    setErrors({
                        expected_version:
                            'The project was saved, but the request could not be reloaded. Check it before approving again.',
                    });

                    return;
                }

                original.saved = next;
                version = next;
            }

            if (!original.approved) {
                const approved = await apiRequest<Saved>(
                    'POST',
                    action.url,
                    { transition: action.key, expected_version: version },
                    original.approveKey,
                );

                if (!approved.ok) {
                    refused(original, approved, forgetApproval);

                    return;
                }

                original.approved = true;
            }

            await refreshPageProps({ requireSuccess: true });
            attempt.current = null;
            setUnresolved(false);
            onDone();
        } catch {
            original.uncertain = true;
            setUnresolved(true);
            setErrors({
                expected_version:
                    'The approval could not be confirmed on this page. Check the request before approving again.',
            });
        } finally {
            setProcessing(false);
        }
    };

    const locked = processing || unresolved;
    const otherErrors = [
        'expected_version',
        'transition',
        'message',
        'proposal',
        'items',
        'currency',
        // The project field is not drawn while drafting a proposal.
        ...(destination === 'proposal' ? ['project'] : []),
    ]
        .map((key) => errors[key])
        .filter((message): message is string => message !== undefined);
    const unavailable = proposalUnavailable(whereWorkGoes);
    const chosen =
        whereWorkGoes?.destinations.find((row) => row.project === project) ??
        null;
    const forProject =
        proposalProject === null
            ? null
            : (projects.find((option) => option.value === proposalProject)
                  ?.label ?? null);
    const choose = (next: Destination) => {
        if (!locked && (next === 'existing' || unavailable === null)) {
            setDestination(next);
            setErrors({});
            setItemErrors({});

            if (next === 'proposal' && destination === 'existing') {
                setProposalProject(null);
            }
        }
    };

    return (
        <form
            ref={form}
            className="grid grid-cols-1 gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                void (destination === 'existing' ? submit() : draftProposal());
            }}
        >
            <fieldset className="grid min-w-0 grid-cols-1 gap-3">
                <legend className="mb-3 text-sm font-medium">
                    Where does this work go?
                </legend>
                <div
                    data-selected={destination === 'existing'}
                    className={cn(
                        'grid grid-cols-1 gap-3 rounded-lg p-3',
                        destination === 'existing'
                            ? 'ring-2 ring-foreground'
                            : 'ring-1 ring-border',
                    )}
                >
                    <label className="flex items-center gap-2 text-sm font-medium">
                        <input
                            type="radio"
                            name="destination"
                            value="existing"
                            className="size-4 accent-foreground"
                            checked={destination === 'existing'}
                            disabled={locked}
                            onChange={() => choose('existing')}
                        />
                        Add to existing work
                    </label>
                    {destination === 'existing' && (
                        <>
                            <FormField label="Project" error={errors.project}>
                                {(id, aria) => (
                                    <OptionSelect
                                        id={id}
                                        {...aria}
                                        disabled={locked || updateUrl === null}
                                        placeholder="Choose a project"
                                        value={project}
                                        options={selectOptions(projects)}
                                        onValueChange={setProject}
                                    />
                                )}
                            </FormField>
                            {chosen !== null && (
                                <div
                                    data-testid="destination-terms"
                                    className="grid grid-cols-1 gap-1 text-sm"
                                >
                                    <p className="wrap-anywhere">
                                        {chosen.agreement !== null && (
                                            <span className="font-medium">
                                                {chosen.agreement}
                                                {destinationTerms(chosen) !==
                                                    '' && ' · '}
                                            </span>
                                        )}
                                        <span className="text-muted-foreground">
                                            {destinationTerms(chosen)}
                                        </span>
                                    </p>
                                    {chosen.not_covered !== null && (
                                        <div className="grid grid-cols-1 gap-2 rounded-md bg-muted p-2">
                                            <p className="wrap-anywhere">
                                                {chosen.not_covered}
                                            </p>
                                            {unavailable === null && (
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    className="w-fit"
                                                    disabled={locked}
                                                    onClick={() => {
                                                        choose('proposal');
                                                        setProposalProject(
                                                            chosen.project,
                                                        );
                                                    }}
                                                >
                                                    Send a proposal for the
                                                    extra work
                                                </Button>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}
                        </>
                    )}
                </div>
                <div
                    data-selected={destination === 'proposal'}
                    aria-disabled={unavailable !== null}
                    className={cn(
                        'grid grid-cols-1 gap-3 rounded-lg p-3',
                        destination === 'proposal'
                            ? 'ring-2 ring-foreground'
                            : 'ring-1 ring-border',
                        unavailable !== null && 'text-muted-foreground',
                    )}
                >
                    <label className="flex items-center gap-2 text-sm font-medium">
                        <input
                            type="radio"
                            name="destination"
                            value="proposal"
                            className="size-4 accent-foreground"
                            checked={destination === 'proposal'}
                            disabled={locked || unavailable !== null}
                            onChange={() => choose('proposal')}
                        />
                        New engagement — send a proposal
                    </label>
                    {unavailable !== null && (
                        <p className="text-xs wrap-anywhere">{unavailable}</p>
                    )}
                    {destination === 'proposal' &&
                        unavailable === null &&
                        whereWorkGoes !== null && (
                            <>
                                <p className="text-xs wrap-anywhere text-muted-foreground">
                                    {forProject === null
                                        ? newEngagementNote(
                                              request.project?.name ?? null,
                                          )
                                        : `For extra work on ${forProject}. Send it from the request once it reads right; approving follows when the client accepts.`}
                                </p>
                                <ProposalItemsEditor
                                    rows={items}
                                    onChange={setItems}
                                    errors={itemErrors}
                                    options={whereWorkGoes.proposal_items}
                                    currency={whereWorkGoes.currency}
                                    disabled={locked}
                                />
                                <ProposalRateField
                                    value={rate}
                                    onChange={setTypedRate}
                                    currency={whereWorkGoes.currency}
                                    retainerRate={defaultRate}
                                    error={errors.hourly_rate_amount}
                                    disabled={locked}
                                />
                                <FormField
                                    label="Valid until (optional)"
                                    error={errors.valid_until}
                                >
                                    {(id, aria) => (
                                        <Input
                                            id={id}
                                            {...aria}
                                            type="date"
                                            disabled={locked}
                                            value={validUntil}
                                            onChange={(event) =>
                                                setValidUntil(
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    )}
                                </FormField>
                            </>
                        )}
                </div>
            </fieldset>
            {otherErrors.map((message) => (
                <p
                    key={message}
                    role="alert"
                    className="text-sm wrap-anywhere text-destructive"
                >
                    {message}
                </p>
            ))}
            <DialogFooter>
                <DialogClose
                    render={
                        <Button
                            type="button"
                            variant="outline"
                            disabled={processing}
                        >
                            Cancel
                        </Button>
                    }
                />
                <Button type="submit" disabled={processing}>
                    {destination === 'existing'
                        ? action.label
                        : 'Draft proposal'}
                </Button>
            </DialogFooter>
        </form>
    );
}

/**
 * Approving a request, which is also deciding where its work lives.
 *
 * Two destinations. A project the client already has: the dialog says, from
 * the server, which agreement would bill the work there and whether it would
 * pay for it; changing the project saves the request first and approves it
 * against the version that save produced. Or a new engagement: a draft
 * proposal from the request (`requests.proposal.draft`), sent from the
 * request's proposal card, which approves the request, on a project of its
 * own, when the client accepts. Kept apart from the detail page so the inbox can open it from a
 * row later.
 */
export function ApproveRequestDialog({
    open,
    onOpenChange,
    ...props
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    action: RequestAction;
    request: RequestDetail;
    updateUrl: string | null;
    assignee: string | null;
    projectValue: string | null;
    projects: RequestOption[];
    whereWorkGoes: RequestWhereWorkGoes | null;
}) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90dvh] grid-cols-1 overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Approve request</DialogTitle>
                    <DialogDescription className="wrap-anywhere">
                        {props.action.description}
                    </DialogDescription>
                </DialogHeader>
                {open && (
                    <ApproveForm
                        {...props}
                        onDone={() => onOpenChange(false)}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}
