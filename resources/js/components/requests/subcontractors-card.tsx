import { PlusIcon, UserMinusIcon } from 'lucide-react';
import { useRef, useState } from 'react';
import { FormField } from '@/components/form-field';
import { ConfirmedAction } from '@/components/shared-projects/participation-panels';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { OptionSelect } from '@/components/ui/option-select';
import { apiRequest, newIdempotencyKey } from '@/lib/api';
import { formatTimestampDate } from '@/lib/datetime';
import { reloadPageProps } from '@/lib/refresh-page-props';
import type { RequestSubcontractors } from '@/types/requests';

type Participant = RequestSubcontractors['participants'][number];

/** Everyone in the business, in the person field. */
const EVERYONE = '';

/** The change is saved by now. A page that cannot refresh shows the old list, and must not hold the form or call it a failure. */
const showSaved = () => reloadPageProps().catch(() => undefined);

function ParticipantRow({ participant }: { participant: Participant }) {
    const [confirming, setConfirming] = useState(false);
    const key = useRef(newIdempotencyKey());
    const { revoke_url: revokeUrl } = participant;
    const who = participant.person_name ?? participant.workspace_name;

    return (
        <li className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 py-3 first:pt-0 last:pb-0">
            <div className="min-w-0 flex-1 basis-40">
                <p className="text-sm font-medium wrap-anywhere">{who}</p>
                <p className="text-xs wrap-anywhere text-muted-foreground">
                    {participant.person_name === null
                        ? 'Everyone there'
                        : participant.workspace_name}{' '}
                    · since {formatTimestampDate(participant.granted_at)}
                </p>
            </div>
            {revokeUrl !== null && (
                <>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        aria-label={`Remove ${who}`}
                        onClick={() => setConfirming(true)}
                    >
                        <UserMinusIcon aria-hidden="true" />
                        Remove…
                    </Button>
                    <ConfirmedAction
                        open={confirming}
                        onOpenChange={setConfirming}
                        title={`Remove ${who} from this request?`}
                        description="This access ends at once. Someone who also has it another way, by name or through their business, keeps that one until you remove it too. What they wrote and sent stays on the request."
                        confirmLabel="Remove"
                        run={async () => {
                            const result = await apiRequest(
                                'POST',
                                revokeUrl,
                                {},
                                key.current,
                            );

                            if (!result.ok) {
                                return result.message;
                            }

                            await showSaved();

                            return null;
                        }}
                    />
                </>
            )}
        </li>
    );
}

function GrantForm({
    url,
    options,
    onDone,
}: {
    url: string;
    options: RequestSubcontractors['options'];
    onDone: () => void;
}) {
    const [business, setBusiness] = useState(
        options[0]?.participant_workspace_id ?? '',
    );
    const [person, setPerson] = useState(EVERYONE);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [failure, setFailure] = useState<string | null>(null);
    // One key for one choice: a lost answer is sent again as it was, and a changed choice is a new one.
    const attempt = useRef<{ body: string; key: string } | null>(null);
    const people =
        options.find((option) => option.participant_workspace_id === business)
            ?.people ?? [];

    // A refusal is about the choice it answered, so another choice drops it.
    const choose = (nextBusiness: string, nextPerson: string) => {
        setBusiness(nextBusiness);
        setPerson(nextPerson);
        setErrors({});
        setFailure(null);
    };

    const submit = async () => {
        const body = {
            participant_workspace_id: business,
            user_id: person === EVERYONE ? null : person,
        };
        const signature = JSON.stringify(body);

        if (attempt.current?.body !== signature) {
            attempt.current = { body: signature, key: newIdempotencyKey() };
        }

        setBusy(true);
        setErrors({});
        setFailure(null);
        const result = await apiRequest('POST', url, body, attempt.current.key);

        if (!result.ok) {
            setBusy(false);
            setErrors(result.errors ?? {});
            setFailure(
                Object.keys(result.errors ?? {}).length === 0
                    ? result.message
                    : null,
            );

            return;
        }

        await showSaved();
        onDone();
    };

    return (
        <form
            className="grid grid-cols-1 gap-4"
            onSubmit={(event) => {
                event.preventDefault();
                void submit();
            }}
        >
            <FormField
                label="Business"
                error={errors.participant_workspace_id?.[0]}
            >
                {(id, aria) => (
                    <OptionSelect
                        id={id}
                        {...aria}
                        disabled={busy}
                        value={business}
                        options={options.map((option) => ({
                            value: option.participant_workspace_id,
                            label: option.workspace_name,
                        }))}
                        onValueChange={(value) => choose(value, EVERYONE)}
                    />
                )}
            </FormField>
            <FormField label="Who there" error={errors.user_id?.[0]}>
                {(id, aria) => (
                    <OptionSelect
                        id={id}
                        {...aria}
                        disabled={busy}
                        value={person}
                        options={[
                            {
                                value: EVERYONE,
                                label: 'Everyone there',
                            },
                            ...people.map((option) => ({
                                value: option.user_id,
                                label: option.name,
                            })),
                        ]}
                        onValueChange={(value) => choose(business, value)}
                    />
                )}
            </FormField>
            {failure !== null && (
                <p
                    role="alert"
                    className="text-sm wrap-anywhere text-destructive"
                >
                    {failure}
                </p>
            )}
            <DialogFooter>
                <DialogClose
                    render={
                        <Button type="button" variant="outline" disabled={busy}>
                            Cancel
                        </Button>
                    }
                />
                <Button type="submit" disabled={busy || business === ''}>
                    Give access
                </Button>
            </DialogFooter>
        </form>
    );
}

/**
 * The subcontractors this request is open to, and for a manager a way to open
 * it to another. Offered only while the request's project is shared.
 */
export function SubcontractorsCard({
    access,
    reference,
}: {
    access: RequestSubcontractors;
    reference: string;
}) {
    const [granting, setGranting] = useState(false);
    const { participants, options, grant_url: grantUrl } = access;

    return (
        <Card data-test="request-subcontractors">
            <CardHeader>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <CardTitle>Subcontractors</CardTitle>
                    {grantUrl !== null && options.length > 0 && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setGranting(true)}
                        >
                            <PlusIcon aria-hidden="true" />
                            Give access
                        </Button>
                    )}
                </div>
            </CardHeader>
            <CardContent>
                {participants.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Only your team and the client see this request.
                    </p>
                ) : (
                    <ul className="grid grid-cols-1 divide-y divide-border">
                        {participants.map((participant) => (
                            <ParticipantRow
                                key={participant.id}
                                participant={participant}
                            />
                        ))}
                    </ul>
                )}
            </CardContent>
            {grantUrl !== null && (
                <Dialog open={granting} onOpenChange={setGranting}>
                    <DialogContent className="sm:max-w-md">
                        <DialogHeader>
                            <DialogTitle>
                                Give a subcontractor access
                            </DialogTitle>
                            <DialogDescription>
                                They read {reference}, its conversation and its
                                files, and can reply and add files. The client
                                sees what they write, with their name. They
                                never see internal notes, the budget or a
                                proposal.
                            </DialogDescription>
                        </DialogHeader>
                        {granting && (
                            <GrantForm
                                url={grantUrl}
                                options={options}
                                onDone={() => setGranting(false)}
                            />
                        )}
                    </DialogContent>
                </Dialog>
            )}
        </Card>
    );
}
