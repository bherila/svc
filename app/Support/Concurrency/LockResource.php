<?php

namespace App\Support\Concurrency;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use RuntimeException;

/**
 * Every row this application takes a pessimistic lock on, in acquisition order.
 *
 * The order is declaration order, and it was read off the code rather than
 * chosen for it. Every service was instrumented, the whole suite was run with
 * the recorder on, and the pairs the recorded transactions actually fix are
 * what this list encodes; where two paths disagreed, the majority order won and
 * the minority is named as an inversion rather than accommodated.
 * `docs/client-management/concurrency.md` is that derivation written out, with
 * the pair-by-pair evidence.
 *
 * Bending the order around a disagreement would have been the tempting move and
 * it is the wrong one: it makes the exception invisible, and a registry that
 * has been quietly reshaped to fit whatever the code does cannot answer the
 * next ordering question, which is the only thing it is for. So
 * `LockOrderConformanceTest` refuses any sequence that walks backwards through
 * this list, with only the pinned, exclusively protected maintenance command
 * transactions exempted. Ordinary inversions remain an exact set.
 *
 * What none of this does is prove race freedom. It proves ordering discipline.
 * The conformance fixture runs on one connection; separate receipt probes
 * exercise real contention, but do not prove this whole registry race-free;
 * a green conformance run says the code takes its locks in one consistent
 * order, not that concurrent callers are safe. See the doc's honest-limits
 * section.
 */
enum LockResource: string
{
    // Tenant creation reserves the actor/client/key before a tenant exists.
    case AgentWorkspaceCreation = 'agent_workspace_creations';

    // Agent receipt reservations precede domain callbacks and every business lock.
    case AgentMutationReceipt = 'agent_mutation_receipts';

    // An import claims its source identity before any native business locks.
    case HistoricalSource = 'historical_sources';

    // Shared by billing writers, exclusive only for whole-run rollback maintenance.
    case BillingMaintenance = 'billing_maintenance_locks';

    // Service packages are upstream of the agreements and invoices a sign-up
    // produces; package writes lock only the package row (its versions and
    // components are written under it).
    case ServicePackage = 'service_packages';
    // Read under a shared lock when a decision derives an agreement from them,
    // so a version published after the transaction's snapshot is seen.
    case ServicePackageVersion = 'service_package_versions';
    case ServicePackageComponent = 'service_package_components';
    // A sign-up request is decided under its own lock, before the client,
    // project, agreement and access its approval writes (and before
    // PortalInvitations' workspace lock).
    case ServicePackageRequest = 'service_package_requests';
    // One address's requests in a workspace (#667): a public submission locks
    // it before counting the address's open requests; erasing a request,
    // already under that request's lock, deletes it.
    case ServicePackageRequestAddress = 'service_package_request_addresses';
    case ServicePackageEnrollment = 'service_package_enrollments';
    // A move to a new version (MIG-1 to MIG-5): its subscribers are locked
    // after their enrollments - automatic invoicing asks under the
    // enrollment's lock whether a move is due - then the move, then each
    // subscriber's target, before the agreement it ends and the one it starts.
    case ServicePackageMigration = 'service_package_migrations';
    case ServicePackageMigrationTarget = 'service_package_migration_targets';

    // Engagement, which is upstream of everything it produces.
    case ClientProposal = 'client_proposals';
    case ClientBillingSchedule = 'client_billing_schedules';
    case ClientAgreement = 'client_agreements';
    // Cancellation (EDGE-9): every path - a client's request or self-serve
    // end, a decision, an undo, an operator's edit of the end date, and the
    // scheduled termination - locks the agreement first, then the request,
    // then the scheduled end it writes or undoes.
    case AgreementCancellationRequest = 'agreement_cancellation_requests';
    case AgreementScheduledTermination = 'agreement_scheduled_terminations';

    // Money already taken, before the invoice it is taken against: payment
    // status and refund both start from the payment row and reach the invoice
    // through it, never the other way.
    case ClientInvoicePayment = 'client_invoice_payments';
    case PaymentReconciliation = 'payment_reconciliations';

    case ClientInvoice = 'client_invoices';
    case ClientInvoiceLine = 'client_invoice_lines';
    // An invoice's autopay claim is written under the invoice lock and moves
    // the invoice's revision, so the invoice's own writers read it plainly.
    // Marking an agreement billed in Square has no invoice locked: it reads
    // its invoices' unsettled claims under a share lock, after the agreement
    // and the Stripe payments it reads first, and before the email deliveries.
    case InvoiceAutopayAttempt = 'invoice_autopay_attempts';

    // Numbering, which every generator reaches only once it has an invoice to
    // number, and the workspace row that serialises the counter.
    // Reused processor credentials rank source, target and target borrowers by id;
    // source revocation then locks current dependents before writing workspace
    // credential generations. Health itself locks only the workspace fence.
    case WorkspacePaymentConnection = 'workspace_payment_connections';

    case Workspace = 'workspaces';
    case WorkspaceInvoiceCounter = 'workspace_invoice_counters';

    // Client requests (docs/client-requests.md). Submitting one locks only its
    // workspace's request counter, a key of its own rather than the workspace
    // row (which the agent receipt insert's foreign key check share-locks);
    // every later act locks only the request. Ranked after the engagement and
    // invoice rows a later slice reaches first (accepting a request's proposal
    // locks the proposal, then the request) and before the tasks approval may
    // create under it.
    case ClientRequestCounter = 'client_request_counters';
    case ClientRequest = 'client_requests';

    // Opening a request to a subcontractor (RequestParticipants) reads the
    // participation it is given under and any grant already held, in that order,
    // under the request; a subcontractor's reply reads their grant under it.
    case ClientProjectParticipation = 'client_project_participations';
    case ClientRequestParticipant = 'client_request_participants';

    // What an invoice is built out of.
    case ClientTimeEntry = 'client_time_entries';

    // Time mutation verifies snapshot membership against these current pivots
    // after locking the entry; invoice state was already locked before it.
    case ClientInvoiceLineTimeEntry = 'client_invoice_line_time_entries';
    // Organization serializes current topology before sorted task rows.
    case ClientTaskGraphState = 'client_task_graph_states';
    case ClientTask = 'client_tasks';
    case ClientTaskList = 'client_task_lists';
    // Responsibility reads are current after the task lock, before access facts.
    case ClientTaskAssignment = 'client_task_assignments';
    // Planning catalog and associations follow task locks; contacts/access follow them.
    case ClientTaskLabel = 'client_task_labels';
    case ClientTaskLabelAssignment = 'client_task_label_assignments';
    case ClientTaskDependency = 'client_task_dependencies';
    case ClientTaskContactResponsibility = 'client_task_contact_responsibilities';

    // Collaboration locks its tenant access boundary, then the topic or task
    // parent, then a comment. Private file publication follows its parent.
    case ClientCollaborationTopic = 'client_collaboration_topics';
    case ClientComment = 'client_comments';

    // Recurrence locks its schedule before inserting draft expense rows.
    // Invoice allocation locks expenses after invoice/time/task composition;
    // regeneration retains claims until that phase, before company credits.
    // Replay's exclusive maintenance exemption is documented in #223.
    case ClientExpenseSchedule = 'client_expense_schedules';
    case ClientExpense = 'client_expenses';

    // The company is last because that is where the code puts it: issuing locks
    // the invoice and then the company whose credit pool it spends, and
    // proposal acceptance and agreement activation both reach it after the row
    // they started from. It reads like a parent and behaves like a shared
    // resource acquired at the end.
    case ClientCompany = 'client_companies';
    // A company's agreement revision (#718): under the company lock, the overlap
    // and active-agreement checks lock it to compare with their snapshot, and
    // the writes that can create an overlap advance it. A row of its own,
    // because a transaction that has written the company row - a credit spend
    // advancing `credit_revision` - reads that row's current version through
    // its snapshot, and a revision kept there could no longer show the
    // snapshot's age.
    case ClientAgreementRevision = 'client_agreement_revisions';
    case ClientProject = 'client_projects';
    // Contact edits are scoped to their company; future combined edits take the company first.
    case ClientContact = 'client_contacts';
    // Project access serialises on the project before checking the target's
    // workspace membership, so a concurrent workspace removal cannot admit a grant.
    case WorkspaceMembership = 'workspace_memberships';

    // Access mutations. Each one first takes `Workspace` as the workspace-wide
    // access lock, then any projects whose revision it advances, then the
    // staff memberships it re-checks authority against, and only then the
    // assignment or portal rows it writes: a staff removal deletes the
    // person's project assignments after locking their membership, and a
    // portal change locks the company membership before the project limits
    // hung off it.
    case ClientProjectMembership = 'client_project_memberships';
    // A portal invitation is locked after the inviter's staff membership and
    // before the company membership it becomes at sign-in.
    case ClientPortalInvitation = 'client_portal_invitations';
    case ClientCompanyMembership = 'client_company_memberships';
    case ClientPortalProjectAccess = 'client_portal_project_access';

    case User = 'users';

    // Prepared bytes publish only after the tenant parent and receipt are locked.
    case ClientAttachment = 'client_attachments';

    // A workspace's manual client-email budget: `invoices.send` and a manual
    // payment reminder lock it under the invoice lock, before counting the
    // workspace's recent deliveries and reminders and inserting their own.
    // Not the workspace row, which the agent receipt insert's foreign key
    // check has already share-locked in both transactions.
    case ClientEmailBudgetLock = 'client_email_budget_locks';

    // Durable email claims are taken in short transactions after the billing
    // mutation commits. Client-delivery result persistence locks the invoice
    // and then its delivery so those two local facts commit atomically; the
    // administrator claim remains a notification-only lock.
    case ClientInvoiceEmailDelivery = 'client_invoice_email_deliveries';
    case ClientInvoiceAdministratorNotification = 'client_invoice_administrator_notifications';
    // Payment reminders (#438) follow the same shape: claimed and resolved
    // under the invoice lock, then the reminder row.
    case InvoiceReminderLog = 'invoice_reminder_logs';
    // Pending Square settlement delivery takes payment first, after any billing locks already
    // held by invoice reconciliation. Producers hold only this lock in a separate transaction.
    case SquarePendingSettlement = 'square_pending_settlements';

    // Movement ingestion locks its owned payment before the immutable child entry.
    // It does not return to invoice or other billing writes after this lock.
    case ProcessorMovement = 'processor_movements';

    // Reconciling one Square-linked invoice (#458) re-reads its link under a
    // share lock after the invoice lock, so a re-link committed meanwhile is
    // seen; link changes themselves lock only the invoice.
    case InvoiceSquareLink = 'invoice_square_links';
    // Confirmed covered-payment recording makes its final current coverage
    // check after ledger writes, still under the covering invoice's lock.
    case SquareInvoiceCoverage = 'square_invoice_coverages';

    // Credentials. Revoking an agent credential (CredentialRevoker) locks its access
    // token rows, then revokes their refresh tokens and then the access tokens
    // themselves, and takes no other lock on the way; nothing else in the
    // application locks either table, so this pair orders only against itself.
    case OAuthAccessToken = 'oauth_access_tokens';

    // Provider state, which no sequence mixes with any of the above.
    case StripePaymentMethodState = 'stripe_payment_method_states';
    case ClientStripeCustomer = 'client_stripe_customers';
    case ClientStripePaymentMethod = 'client_stripe_payment_methods';

    // Assigned only in TransactionCommitting, after every business/parent
    // lock. Counters are preseeded; only own event rows are updated afterwards.
    case BillingEligibilityCounter = 'client_billing_eligibility_counters';

    /**
     * Where this resource sits in the acquisition order.
     *
     * Positions are derived from declaration order rather than written down a
     * second time, so inserting a case cannot leave a rank stale - and cannot
     * silently renumber an existing pair either, because a case may only be
     * inserted where the recorded sequences already put it.
     */
    public function rank(): int
    {
        foreach (self::cases() as $position => $case) {
            if ($case === $this) {
                return $position;
            }
        }

        // Unreachable: `$this` is always one of `self::cases()`. Stated rather
        // than assumed because the alternative is an implicit null rank that
        // would compare as smaller than every real one and make any sequence
        // containing it monotonic.
        throw new RuntimeException('A lock resource is not one of its own cases.');
    }

    /**
     * The resource a locking query is about to take a lock on.
     *
     * Resolved from the table rather than passed in by the caller, because a
     * caller that names its own resource can name the wrong one, and the whole
     * value of the registry is that the recorded sequence is the real one.
     *
     * Which is also why a model query is read through its underlying `from` and
     * not through `$query->getModel()->getTable()`. The two agree for every
     * query in this application, and the model's table is the more readable of
     * them - but they are not the same fact. `for update` locks the rows the
     * statement selects, so a builder repointed at another table locks that
     * table while the model still names its own, and the registry would record
     * a lock nobody took on rows nobody held. The whole claim here is that the
     * recorded sequence is the real one; reading anything but the table the SQL
     * will carry gives that up for a nicer-looking failure message.
     *
     * @param  EloquentBuilder<covariant Model>|QueryBuilder  $query
     */
    public static function forQuery(EloquentBuilder|QueryBuilder $query): self
    {
        $from = $query instanceof EloquentBuilder ? $query->getQuery()->from : $query->from;

        if (! is_string($from)) {
            throw new RuntimeException('A pessimistic lock was taken on a query whose table is an expression, so it cannot be placed in the lock-order registry. Lock a plain table, or a model.');
        }

        // Taken whole, so `from ... as alias` is refused rather than resolved.
        // An earlier revision split it on Laravel's own `\s+as\s+`; that was
        // defence against a shape nothing here produces - a lock is taken on
        // rows by key, and no call site aliases the table it locks - and it
        // bought that defence with a fallback branch and a cast the analyser
        // requires and no test can reach. Failing closed and naming the table
        // in full is the direction a registry whose whole point is "an unranked
        // lock is refused" should be wrong in. Add the split back alongside a
        // call site that needs it.
        return self::forTable($from);
    }

    /**
     * Fails closed on an unregistered table.
     *
     * A silently unranked lock is worse than no registry: it would be recorded
     * nowhere, ordered against nothing, and pass every conformance check. The
     * cost of the refusal is one enum case, and adding it forces whoever adds
     * the lock to say where in the order it belongs.
     */
    public static function forTable(string $table): self
    {
        $resource = self::tryFrom($table);

        if (! $resource instanceof self) {
            throw new RuntimeException(sprintf(
                'No lock-order registry entry for table "%s". Add a case to %s in the position the acquisition order puts it, and record why in docs/client-management/concurrency.md.',
                $table,
                self::class,
            ));
        }

        return $resource;
    }
}
