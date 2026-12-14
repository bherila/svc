import type { RequestFilesPanelProps } from '@/types/request-files';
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
    body: string | null; // comment text (plain text, rendered with whitespace-pre-wrap)
    summary: string | null; // event sentence, e.g. "Sam Lee moved this to Reviewing"
    internal: boolean; // never true in portal payloads
    created_at: string;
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
    options: RequestFormOptions;
    workspace_name: string;
}
// page `portal/requests/show`
export interface PortalRequestShowProps {
    request: RequestDetail;
    timeline: RequestTimelineItem[];
    comment_url: string | null; // /api/v1 requests.comment, side=client
    actions: RequestAction[];
    files: RequestFilesPanelProps | null; // null while request files are off
    workspace_name: string;
}
// page `requests/index`
export interface RequestsIndexProps {
    scope: 'workspace' | 'client';
    client: { name: string } | null;
    requests: RequestSummary[];
    next_url: string | null;
    tabs: RequestTab[];
    counts: {
        submitted: number;
        waiting_on_us: number;
        waiting_on_client: number;
        in_progress: number;
    };
    empty: 'none_yet' | 'none_in_tab' | null;
    create: { url: string; options: RequestFormOptions } | null; // client scope only, when the viewer may log one; url is /api/v1 requests.create, side=workspace
}
// page `requests/show`
export interface RequestShowProps {
    request: RequestDetail;
    timeline: RequestTimelineItem[];
    comment_url: string | null;
    can_comment_internally: boolean;
    files: RequestFilesPanelProps | null; // null while request files are off
    actions: RequestAction[];
    update_url: string | null; // /api/v1 requests.update: PATCH { ...fields, expected_version }
    options: RequestFormOptions & { assignees: RequestOption[] };
    assignee: string | null; // current value in options.assignees
    project_value: string | null; // current value in options.projects
}
