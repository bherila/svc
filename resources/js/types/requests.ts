import type {
    ProposalCadenceTotal,
    ProposalItemOptions,
} from '@/types/proposals';
import type {
    InterruptedUploadsProps,
    RequestFileItem,
    RequestFilesPanelProps,
    RequestFileUploadLimits,
} from '@/types/request-files';
/**
 * Client requests (slice 1): the props the server sends the request pages.
 *
 * Copied from the shared contract; the backend emits exactly these shapes.
 * Every label, URL and capability arrives finished: the browser never maps an
 * enum to words, assembles a URL from ids, or decides what a viewer may do.
 */
export type RequestStatus =
    | 'submitted'
    | 'needs_info'
    | 'reviewing'
    | 'proposal_sent'
    | 'approved'
    | 'in_progress'
    | 'delivered'
    | 'closed'
    | 'declined'
    | 'withdrawn';
export type RequestKind =
    | 'proposal'
    | 'feature'
    | 'change'
    | 'implementation'
    | 'support'
    | 'question';
export type RequestPriority = 'low' | 'normal' | 'urgent';
export interface RequestOption {
    value: string;
    label: string;
    description: string | null;
}
export interface RequestSummary {
    id: string; // public id (uuid)
    reference: string; // "REQ-0147"
    title: string;
    kind: RequestKind;
    kind_label: string;
    status: RequestStatus;
    status_label: string;
    priority: RequestPriority;
    priority_label: string;
    waiting_on: 'client' | 'workspace' | null;
    waiting_on_label: string | null;
    client: { name: string; url: string | null } | null; // present on operator workspace-scope list only
    project: { name: string; url: string | null } | null;
    assignee_name: string | null;
    comment_count: number; // comments visible to this viewer
    submitted_at: string;
    updated_at: string; // ISO 8601
    url: string; // detail page in this viewer's route family
}
export interface RequestTab {
    key: string;
    label: string;
    count: number;
    url: string;
    active: boolean;
}
export interface RequestFormOptions {
    kinds: RequestOption[];
    priorities: RequestOption[];
    budget_bands: RequestOption[];
    projects: RequestOption[];
    limits: {
        title_max: number;
        body_max: number;
        message_max: number;
        needed_by_min: string;
        needed_by_max: string;
    };
}
export interface RequestStep {
    key: string;
    label: string;
    state: 'done' | 'current' | 'upcoming';
}
export interface RequestDetail extends RequestSummary {
    body: string;
    needed_by: string | null; // Y-m-d
    budget_band: string | null;
    budget_band_label: string | null;
    requested_by_name: string;
    decline_reason: string | null;
    version: string; // opaque API version, sent back as `expected_version` on update/transition
    steps: RequestStep[]; // Submitted, Reviewed, (Proposal sent — only when status is proposal_sent), Approved, In progress, Delivered; terminal side states shown by status badge
}
export interface RequestTimelineItem {
    id: string;
    type: 'comment' | 'event';
    author_name: string;
    author_side: 'client' | 'workspace';
    author_workspace_name?: string | null; // a subcontractor's business, on their comments; never told to the client
    body: string | null; // comment text (plain text, rendered with whitespace-pre-wrap)
    summary: string | null; // event sentence, e.g. "Sam Lee moved this to Reviewing"
    internal: boolean; // never true in portal payloads
    created_at: string;
    attachments?: RequestFileItem[]; // a comment's available files the viewer may see; [] for events
}
export interface RequestAction {
    key: string; // transition key
    label: string;
    description: string;
    url: string; // /api/v1 requests.transition: POST { transition: key, expected_version, message? }
    needs_message: boolean;
    message_label: string | null;
    tone: 'default' | 'primary' | 'destructive';
}
/**
 * "Open in an agent": the reference to paste into an MCP client, what to ask
 * it, and where this viewer connects one. Null while SVC serves no MCP.
 */
export interface RequestAgentHandoff {
    reference: string; // "REQ-0147"
    suggestion: string; // "Get request REQ-0147 from SVC and download its files"
    setup_url: string; // the viewer's own MCP setup page (workspace or portal)
}
/** One inbox filter; every option is the finished URL of the list with it chosen. */
export interface RequestInboxFilterField {
    key: 'client' | 'kind' | 'assignee' | 'priority';
    label: string;
    value: string; // '' for "any"
    options: { value: string; label: string; url: string }[];
}
export interface RequestInboxFilters {
    fields: RequestInboxFilterField[]; // client only on the workspace inbox
    clear_url: string | null; // null while no filter is on
}
// page `portal/requests/index`
export interface PortalRequestsIndexProps {
    requests: RequestSummary[];
    next_url: string | null;
    waiting_on_you: RequestSummary[];
    tabs: RequestTab[];
    empty: 'none_yet' | 'none_in_tab' | null;
    create_url: string | null;
    workspace_name: string;
}
// page `portal/requests/create`
export interface PortalRequestCreateProps {
    store_url: string; // /api/v1 requests.create, side=client
    upload_limits: RequestFileUploadLimits | null; // null while request files are off
    options: RequestFormOptions;
    workspace_name: string;
}
// page `portal/requests/show`
export interface PortalRequestShowProps {
    request: RequestDetail;
    timeline: RequestTimelineItem[];
    comment_url: string | null; // /api/v1 requests.comment, side=client
    actions: RequestAction[];
    proposal: RequestProposalCard | null; // null until one is sent and visible to this contact
    files: RequestFilesPanelProps | null; // null while request files are off
    interrupted_uploads: InterruptedUploadsProps | null; // the viewer's own; null when they may not upload
    agent: RequestAgentHandoff | null;
    workspace_name: string;
}
// page `requests/index`
export interface RequestsIndexProps {
    scope: 'workspace' | 'client';
    client: { name: string } | null;
    requests: RequestSummary[];
    next_url: string | null;
    tabs: RequestTab[];
    filters: RequestInboxFilters;
    counts: {
        submitted: number;
        waiting_on_us: number;
        waiting_on_client: number;
        in_progress: number;
    };
    empty: 'none_yet' | 'none_in_tab' | 'none_matching' | null; // none_matching: filters on, nothing matches
    create: {
        url: string;
        upload_limits: RequestFileUploadLimits | null; // null while request files are off
        options: RequestFormOptions;
    } | null; // client scope only, when the viewer may log one; url is /api/v1 requests.create, side=workspace
}
// page `requests/show`
export interface RequestShowProps {
    request: RequestDetail;
    timeline: RequestTimelineItem[];
    comment_url: string | null;
    can_comment_internally: boolean;
    subcontractors: RequestSubcontractors | null; // null while the request's project is shared with nobody, or the viewer does not hold it
    files: RequestFilesPanelProps | null; // null while request files are off
    interrupted_uploads: InterruptedUploadsProps | null; // the viewer's own; null when they may not upload
    agent: RequestAgentHandoff | null;
    actions: RequestAction[];
    update_url: string | null; // /api/v1 requests.update: PATCH { ...fields, expected_version }
    options: RequestFormOptions & { assignees: RequestOption[] };
    assignee: string | null; // current value in options.assignees
    project_value: string | null; // current value in options.projects
    proposal: RequestProposalCard | null;
    where_work_goes: RequestWhereWorkGoes | null; // null unless the viewer manages the workspace and the request can be approved
}
// The subcontractors the request is open to, and who a manager may open it to.
export interface RequestSubcontractors {
    participants: {
        id: string;
        workspace_name: string;
        person_name: string | null; // null: everyone in the business
        granted_at: string;
        revoke_url: string | null; // /api/v1 requests.participants.revoke, for a manager
    }[];
    options: {
        participant_workspace_id: string;
        workspace_name: string;
        people: { user_id: string; name: string }[];
    }[];
    grant_url: string | null; // /api/v1 requests.participants.grant, for a manager
}
// The request's proposal, as either side's request page shows it.
export interface RequestProposalCard {
    id: string;
    title: string;
    status: string; // stored enum: draft | sent | accepted | declined | expired | withdrawn; print through statusLabel
    totals_by_cadence: ProposalCadenceTotal[]; // what it comes to; never one sum of them
    currency: string;
    hourly_rate_amount: number | null; // minor units an hour; null states no rate
    valid_until: string | null; // Y-m-d
    sent_at: string | null;
    accepted_at: string | null;
    declined_at: string | null;
    decline_reason: string | null;
    url: string | null; // team: the proposal page; client: the page they review and answer it on
    send: { url: string; version: string } | null; // /api/v1 proposals.send, for a manager holding a draft
    withdraw: { href: string; version: string } | null; // /api/v1 proposals.withdraw, for a manager while it is unanswered
}
// For one project: the agreement that would bill work added to it.
export interface RequestWorkDestination {
    project: string; // a value in options.projects
    agreement: string | null; // its title; null when none bills the project
    terms: string | null; // "6.5 of 10 h left this month"; null for hourly (see hourly_rate)
    hourly_rate: { amount: number; currency: string } | null;
    not_covered: string | null; // why the agreement would not pay for this work, so a proposal is offered
    proposal_rate: number | null; // the hourly rate a proposal for extra work on it starts with
}
export interface RequestWhereWorkGoes {
    destinations: RequestWorkDestination[];
    proposal_url: string | null; // /api/v1 requests.proposal.draft; null while a proposal is out
    currency: string; // the client's, for a new proposal
    proposal_rate: number | null; // the hourly rate a new engagement's proposal starts with: the client's retainer's
    proposal_items: ProposalItemOptions; // what the draft form offers
}
