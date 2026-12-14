import type {
    RequestAction,
    RequestDetail,
    RequestFormOptions,
    RequestSummary,
    RequestTimelineItem,
} from '@/types/requests';

/**
 * Synthetic client requests for the request page tests. Every name, address
 * and project here is made up; long variants are deliberately hostile so the
 * overflow rules have something to fire on.
 */

/** A title with nowhere to break, the shape a pasted URL or identifier takes. */
export const UNBROKEN_TITLE = `Integrate-${'SyntheticUnbrokenRequestTitle'.repeat(6)}`;

/** A client with no space in its registered name. */
export const UNBROKEN_CLIENT =
    'WolfeschlegelsteinhausenbergerdorffSyntheticRoboticsHoldingsAG';

export function summary(
    overrides: Partial<RequestSummary> = {},
): RequestSummary {
    return {
        id: '0193f0a0-0000-7000-8000-000000000147',
        reference: 'REQ-0147',
        title: 'SSO for the synthetic partner portal',
        kind: 'feature',
        kind_label: 'New feature',
        status: 'reviewing',
        status_label: 'Reviewing',
        priority: 'normal',
        priority_label: 'Normal',
        waiting_on: 'workspace',
        waiting_on_label: 'Synthetic Studio',
        client: null,
        project: {
            name: 'Synthetic partner portal',
            url: '/portal/company-1/projects/project-1',
        },
        assignee_name: null,
        comment_count: 2,
        submitted_at: '2026-12-03T15:00:00Z',
        updated_at: '2026-12-10T09:12:00Z',
        url: '/portal/company-1/requests/0193f0a0-0000-7000-8000-000000000147',
        ...overrides,
    };
}

export function formOptions(): RequestFormOptions {
    return {
        kinds: [
            {
                value: 'proposal',
                label: 'Proposal',
                description: 'Get a scoped, priced proposal before deciding',
            },
            {
                value: 'feature',
                label: 'New feature',
                description: 'Something the product cannot do yet',
            },
            {
                value: 'change',
                label: 'Change',
                description: 'Adjust something that exists',
            },
            {
                value: 'implementation',
                label: 'Implementation',
                description: 'Set up, integrate or migrate',
            },
            {
                value: 'support',
                label: 'Bug / support',
                description: 'Something is broken or confusing',
            },
            {
                value: 'question',
                label: 'Question',
                description: 'Advice, no work requested yet',
            },
        ],
        priorities: [
            { value: 'low', label: 'Low', description: null },
            { value: 'normal', label: 'Normal', description: null },
            { value: 'urgent', label: 'Urgent', description: null },
        ],
        budget_bands: [
            { value: 'under_1k', label: 'Under $1,000', description: null },
            { value: '1k_5k', label: '$1,000 – $5,000', description: null },
            { value: '5k_15k', label: '$5,000 – $15,000', description: null },
        ],
        projects: [
            {
                value: 'project-public-id-1',
                label: 'Synthetic partner portal',
                description: null,
            },
            {
                value: 'project-public-id-2',
                label: 'Synthetic storefront',
                description: null,
            },
        ],
        limits: {
            title_max: 200,
            body_max: 20000,
            message_max: 5000,
            needed_by_min: '2026-12-15',
            needed_by_max: '2031-12-14',
        },
    };
}

export function detail(overrides: Partial<RequestDetail> = {}): RequestDetail {
    return {
        ...summary(),
        body: 'Partners keep a separate password for the portal. We would like them to sign in with their own identity provider.',
        needed_by: '2027-02-26',
        budget_band: '1k_5k',
        budget_band_label: '$1,000 – $5,000',
        requested_by_name: 'Dana Synthetic',
        decline_reason: null,
        version: 'a'.repeat(64),
        steps: [
            { key: 'submitted', label: 'Submitted', state: 'done' },
            { key: 'reviewed', label: 'Reviewed', state: 'current' },
            { key: 'approved', label: 'Approved', state: 'upcoming' },
            { key: 'in_progress', label: 'In progress', state: 'upcoming' },
            { key: 'delivered', label: 'Delivered', state: 'upcoming' },
        ],
        ...overrides,
    };
}

export function comment(
    overrides: Partial<RequestTimelineItem> = {},
): RequestTimelineItem {
    return {
        id: 'comment-1',
        type: 'comment',
        author_name: 'Sam Operator',
        author_side: 'workspace',
        body: 'Should partners without an identity provider keep password sign-in?',
        summary: null,
        internal: false,
        created_at: '2026-12-04T10:00:00Z',
        ...overrides,
    };
}

export function event(
    overrides: Partial<RequestTimelineItem> = {},
): RequestTimelineItem {
    return {
        id: 'event-1',
        type: 'event',
        author_name: 'Sam Operator',
        author_side: 'workspace',
        body: null,
        summary: 'Sam Operator moved this to Reviewing',
        internal: false,
        created_at: '2026-12-04T09:00:00Z',
        ...overrides,
    };
}

export function action(overrides: Partial<RequestAction> = {}): RequestAction {
    return {
        key: 'withdraw',
        label: 'Withdraw request',
        description: 'Stop the request; Synthetic Studio is told.',
        url: '/api/v1/workspaces/ws-1/requests/0193f0a0-0000-7000-8000-000000000147/transition?side=client',
        needs_message: false,
        message_label: null,
        tone: 'destructive',
        ...overrides,
    };
}
