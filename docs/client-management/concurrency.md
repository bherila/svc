# Lock order and check-then-act

Fifty-one `lockForUpdate()` call sites across twenty-one files, and until this
document nothing anywhere said what order they were meant to be taken in. That
is how locking gaps kept being found one at a time — a claim released with no lock at
all, an invoice freeze that read outside the lock it depended on, credit spend
and claim release re-verified at issue time only after a reviewer asked. Each
fix was right, and none of them told the next reviewer anything.

This page is the answer to "is this lock in the right place?", and it is
enforced rather than aspirational:

- `App\Support\Concurrency\Locks::forUpdate()` is the only way to take a
  pessimistic lock. `Tests\PHPStan\DisallowRawLockForUpdateRule` fails the
  build on a raw `lockForUpdate()` anywhere else, so the record below is
  complete by construction.
- `App\Support\Concurrency\LockResource` declares the order, one case per
  lockable table, in acquisition order.
- `Tests\Feature\Concurrency\LockOrderConformanceTest` drives the concurrent
  writers with a recorder on and refuses any transaction that walks backwards
  through that list, except the one inversion it names.

## What is *not* claimed here

Ordering discipline, and only that.

The fast lane runs on SQLite, which cannot exercise a genuine multi-connection
race, and the conformance test is also single-connection in the MariaDB lane.
A separate `LegacyReceiptConcurrencyTest` uses two processes and a disposable
MariaDB schema to observe actual lock waits for the receipt-namespace cutover.
That focused probe does not cover the other business locks: a green conformance run is not evidence
that concurrent callers are safe — it says the code takes its locks in one
consistent order, which is the precondition for safety and not the thing itself.

The registry is also granular to the *table*, not the row. "Already locked"
means some row of that table. A transaction that locks invoice A, then a time
entry, then invoice B is monotonic by this measure and is not, in fact, ordered.
Making it stricter would mean ranking rows, which no static order can do.

Where a guarantee has to be absolute, the final arbiter is a database
constraint, not a lock. That is why the check-then-act inventory below names the
constraint wherever one exists.

## The acquisition order

Read off the code rather than chosen for it: every service was instrumented, the
whole suite was run with the recorder on, and the pairs the recorded
transactions actually fix are what the list encodes. Where two paths disagreed,
the majority order won and the minority is named as an inversion below.

| # | Resource | Why it sits here |
| --- | --- | --- |
| 0 | `agent_mutation_receipts` | Agent compatibility guards and authenticated receipt reservations precede the domain callback and its business locks |
| 1 | `client_proposals` | Acceptance starts from the proposal and reaches the company through it |
| 2 | `client_billing_schedules` | A schedule run starts from the schedule row and produces invoices |
| 3 | `client_agreements` | Generation serialises on the agreement, because the invoice rows it guards against may not exist yet |
| 4 | `client_invoice_payments` | Payment status and refund both start from the payment and reach the invoice through it — never the reverse |
| 5 | `payment_reconciliations` | Hangs off a payment already held |
| 6 | `client_invoices` | Every generator has an agreement or a schedule before it has an invoice |
| 7 | `client_invoice_lines` | Issued correction locks the invoice before preserving and changing its existing lines |
| 7a | `invoice_autopay_attempts` | Marking an agreement billed in Square reads its invoices' unsettled autopay claims under a share lock, after the agreement and its Stripe payments. A payment or claim whose invoice is newer than the transaction's snapshot counts as the agreement's, so the hand-off is refused rather than made without it. Every other writer holds the invoice, whose revision a claim advances, and reads the claim plainly |
| 8 | `workspaces` | Serialises the number counter, which is reached only once there is an invoice to number; also the workspace-wide access lock every access mutation takes first (see *Workspace access mutations*) |
| 9 | `workspace_invoice_counters` | Locked immediately after the workspace that serialises it |
| 10 | `client_time_entries` | What an invoice is built out of, drawn after the invoice exists |
| 11 | `client_invoice_line_time_entries` | Invoice time membership is checked after locking its entry |
| 12 | `client_tasks` | Milestone claims, composed after time in every path but one |
| 13 | `client_expense_schedules` | Recurrence generation locks its schedule before expense rows |
| 14 | `client_expenses` | Drawn into an invoice the way milestones are; #75 puts the generator hook beside the milestone one. **The one row not read off a recorded multi-lock sequence** — see below |
| 15 | `client_companies` | Last, and this is the surprise — see below |
| 16 | `client_projects` | Never co-acquired with the billing rows above; access mutations lock it after the workspace access lock |
| 17 | `workspace_memberships` | Project access locks the project before the target's staff membership; every access mutation re-checks the actor's authority here, under the workspace access lock |
| 18 | `client_project_memberships` | A staff removal deletes the person's assignments explicitly after locking their projects and membership |
| 19 | `client_portal_invitations` | Invitations for addresses with no account yet: created, resent and revoked after the actor's staff membership; applied at sign-in after the invited projects and the inviter's staff membership, and before the company membership it becomes |
| 20 | `client_company_memberships` | Portal access changes lock the company membership after the workspace access lock and the actor's staff membership |
| 21 | `client_portal_project_access` | The project limits hung off a portal membership, read and replaced after that membership is locked |
| 22 | `users` | Never co-acquired with anything above |
| 23 | `client_attachments` | Prepared attachment publication locks its tenant parent before its recovery row; all byte I/O precedes these locks |
| 24 | `client_invoice_email_deliveries` | A short post-commit client-email claim, or the result row after its invoice is locked so both sides of the result commit together |
| 25 | `client_invoice_administrator_notifications` | A short post-commit administrator-email claim; never co-acquired with billing locks |
| 26 | `invoice_reminder_logs` | A payment reminder's claim, retry or result, always after its invoice is locked (#438) |
| 27 | `oauth_access_tokens` | Agent disconnection, which takes no other lock; orders only against itself |
| 28 | `stripe_payment_method_states` | Provider state, a family of its own |
| 29 | `client_stripe_customers` |  |
| 30 | `client_stripe_payment_methods` |  |

The company being *last* is the one entry that reads wrong and is right. It
looks like a parent, so the intuitive order puts it first; the code puts it at
the end of three separate paths. `InvoiceLifecycleService::issue()` locks the
invoice and then the company whose overpayment credit pool it is about to spend.
`ProposalWorkflow::accept()` and `AgreementWorkflow::activate()` both lock the
row they started from and then take the company as the shared serialisation
point added in #209. Writing "company first" here would have been inventing an
order rather than recording one, and every one of those three paths would then
have needed changing to match a document.

`client_expenses` is the one entry that does **not** come from a recorded
sequence, and it is worth saying so rather than letting the table imply
otherwise. Nothing locks an expense alongside anything else yet: the approval
moves in `WorkspaceExpenses` lock the expense row and nothing more, so they
record a sequence of one, which cannot invert against anything. The position
comes from #75's own design — the expense generator hook sits beside the
milestone one — so a composer that reaches expenses reaches them after the
tasks it is written next to. The first transaction that locks an expense with
an invoice is what settles it, and if that transaction disagrees, the
conformance test fails and the case moves. That is the registry working, not
the registry being wrong.

### Sequences that fix these pairs

Recorded, not asserted from reading:

```
ClientProposal, ClientCompany                                  proposal acceptance
ClientProposal, ClientRequest, ClientCompany,
    ClientAgreementRevision, ClientProject,
    WorkspaceMembership                                        acceptance of a request's new engagement
ClientAgreement, ClientCompany                                 agreement activation
ClientBillingSchedule, ClientInvoice, ClientCompany            schedule run, issuing
ClientInvoicePayment, ClientInvoice                            payment status, refund
ClientInvoicePayment, PaymentReconciliation                    reconciliation upsert
ClientInvoice, ClientCompany                                   issuing, credit spend
ClientInvoice, ClientCompany                                   disabling automatic delivery after locking the affected invoices
ClientInvoice, ClientInvoiceLine                               issued correction
ClientAgreement, ClientInvoicePayment, InvoiceAutopayAttempt,
    ClientInvoiceEmailDelivery                                 marking an agreement billed in Square
ClientInvoice, ClientInvoiceEmailDelivery                      atomic client-delivery result persistence
ClientInvoice, InvoiceReminderLog                              payment reminder claim, retry and result
ClientAgreement, ClientInvoice, Workspace,
    WorkspaceInvoiceCounter, ClientTimeEntry, ClientTask       cadence generation
ClientAgreement, ClientInvoice, Workspace,
    WorkspaceInvoiceCounter, ClientTimeEntry                   interim overage
ClientInvoiceEmailDelivery                                    post-commit client delivery claim
ClientInvoiceAdministratorNotification                        post-commit administrator notification claim
StripePaymentMethodState, ClientStripeCustomer,
    ClientStripePaymentMethod                                  provider sync
Workspace, WorkspaceMembership                                 staff grant
Workspace, ClientProject, WorkspaceMembership                  staff role change, project assignment
Workspace, ClientProject, WorkspaceMembership,
    ClientProjectMembership                                    staff removal
Workspace, ClientProject, WorkspaceMembership,
    ClientCompanyMembership, ClientPortalProjectAccess         portal grant, scope change, revocation
Workspace, ClientProject, WorkspaceMembership,
    ClientPortalInvitation                                     portal invitation, superseding the pending one
Workspace, WorkspaceMembership, ClientPortalInvitation         invitation resend, revocation
Workspace, ClientProject, WorkspaceMembership,
    ClientPortalInvitation, ClientCompanyMembership            invitation applied at sign-in
ClientRequestCounter                                           request submission (numbering)
ClientRequest                                                  request edit, transition, comment
ClientRequest, ClientProjectParticipation,
    ClientRequestParticipant                                   request opened to a subcontractor
ClientRequest, ClientRequestParticipant                        request closed to a subcontractor
ClientProposal, ClientRequest, ClientRequestParticipant        subcontractor's comment
```

Client requests (docs/client-requests.md) take one lock per transaction, except
where a proposal is sent or accepted.
Submitting one upserts and locks its workspace's `client_request_counters`
row - a key of its own, not the workspace row the agent receipt insert's
foreign key check share-locks - and every later act locks only the request.
Both sit after the numbering rows and before `client_tasks`, where a later
slice reaches them: approval may create tasks under the request's lock.
Sending or accepting a request's proposal locks the proposal and then the
request. Accepting a new engagement goes on to the company, the project it
creates and its author's staff membership (*Project administration*).

Opening a request to a subcontractor locks the request, the participation it is
given under and the grants already held. It takes no workspace lock: the agent
receipt's insert already share-locks that row, and two calls raising it to
exclusive would deadlock. Ending a participation holds the workspace row, writes
the participation and only then ends the grants under it with one update, so
either the grant sees the participation ended or the update sees the grant.
Moving a request to another project holds the request, as a grant does.
A subcontractor's comment is written first, as anyone's is, and its grant is
locked and checked last, rolling the comment back without one: holding the grant
while the insert's foreign key waits for the workspace row would deadlock with a
participation ending.

## The known inversions

Two were recorded when the registry was written. Both were real and both were
reachable; their decisions are kept here rather than deleted, because the
next reader's question is "was this ever the other way round, and why", and a
deleted entry answers it with silence. Ordinary inversions remain pinned as an exact set in
`LockOrderConformanceTest::KNOWN_INVERSIONS`; the exclusive maintenance exemption
is pinned separately and cannot multiply.

**1. `client_time_entries` before `workspaces` / `workspace_invoice_counters` —
fixed in #222.** `InterimOverageGenerator::generateInterimOverageInvoice()`
recombined fragments — which locks a lineage group of time entries — and *then*
created the invoice, which allocates a number and so locks the workspace and its
counter. Every cadence path does the reverse: invoice and number first, time
second. A cadence generation holding the counter and reaching for that client's
time was holding exactly what an interim run was waiting for, and waiting for
exactly what it held.

The recombination could not simply move after the create, because whether an
invoice is created at all depends on the hours the recombined entries carry: the
merge has to happen before the decision. So the generator takes the two
numbering rows first instead, through `InvoiceNumberAllocator::lockNumbering()`,
and allocates the number at the create as before. The rows are held to commit
whenever they are acquired, so nothing is held longer than it was; what changed
is that a run which then finds nothing to bill has serialised numbering for the
workspace for the rest of its transaction without consuming a number. That is
the price of one order for everybody. The invoice this path produces is
unchanged — `CapacityAndScopeGuardsTest`'s interim cases pass untouched — and
`::test_an_interim_month_with_no_time_of_its_own_allocates_no_invoice_number`
pins the distinction the fix rests on: the counter is *locked* early and the
number is still drawn at the create, so a month that turns out to have nothing
to bill leaves no gap in the client's invoice sequence.

Bending the registry so `client_time_entries` outranked numbering was the
alternative and it was rejected twice: once when the registry was written and
again here. It would have made the exception invisible and left the cadence
paths — the majority, and the request paths — walking backwards instead.

**2. `client_tasks` before `client_time_entries` — resolved by the owner’s
bounded maintenance exclusion decision in #223.** The ordering inside a period
already was correct. A first period creates the fragments a later period
recombines, and the first period’s task locks survive because replay and rehearsal
retain one outer transaction. Moving calls within a period cannot release those
locks. Committing per period would persist a rehearsal; rolling back per period
would discard rows required for the final comparison. Neither preserves the
commands’ whole-run, unconditional rollback.

The commands therefore acquire their workspace’s `billing_maintenance_locks`
row exclusively before any history preparation, clearing or generation, and hold
it until rollback. The row is provisioned with the workspace, including a
migration backfill for existing workspaces: normal writers never insert or
upsert it while acquiring a share lock, which would accidentally serialize
otherwise compatible share holders.

The named property is **writers that lock time entries or tasks take the
maintenance share lock first**. It covers cadence generation, schedule runs,
time approval/edit/unapproval/deletion, task/milestone edits and claims,
allocation/recombination, selected-time invoices and their regeneration, invoice
allocation release, and revision-checked task attachment publication. Time
creation and splitting also join the protocol. Nested writers retain the same
outer transaction’s share or exclusive protection. Each acquisition is
workspace-scoped; maintenance of one workspace leaves others available.

Recorded sequences place maintenance after agent receipt reservations and before
all billing rows, including agreements, invoices, numbering, time and tasks.
Ordinary writers still obey the original registry order. `KNOWN_INVERSIONS` is
empty. The conformance test exempts only transactions whose first acquisition is
an exclusive maintenance lock successfully acquired by `svc:billing:replay` or
`svc:billing:rehearse-generation`. The two exclusive call sites are pinned, and
the writer fixture enumerates source lock sites and requires each to be reached
under share-first protection. Adding a writer site requires adding its proof;
it cannot silently inherit an exemption.

Both sides use a two-second acquisition wait bound, restoring the prior session
setting afterwards. A command that times out reports that writers are in
progress and nothing changed. A waiting writer that times out receives a
retryable conflict saying billing maintenance is in progress. Missing maintenance
rows fail closed; they never mean the workspace is unprotected. The commands
still have no commit path, and their rollback runs on refusals as well as success.

The database CI lane runs the actual commands and generation on independent
connections. It observes real lock waits in both acquisition orders, proves a
waiting generator succeeds after maintenance rolls back, proves a busy writer
makes maintenance fail within its bound without changing data, checks every
workspace-owned table after successful maintenance, and exercises writer timeout
and cross-workspace isolation. These proofs include replay’s implicit clearing
writes, rather than only generation’s explicit locks. The prior operational rule
against overlapping maintenance and billing writers is now enforced by the
shared protocol instead of being advisory.

### Time-mutation snapshot validation

A row lock does not refresh ordinary relationship reads under `REPEATABLE READ`.
`TimeEntryMutationService` keeps the invoice models returned by its locking read,
then locks the time entry and its tenant-owned allocation pivots. It compares the
current pivot line IDs with the transaction snapshot before interpreting that
snapshot's invoice relationships. A difference returns 409 without changing the
entry: the caller must read again and retry. An invoice discovered after the
invoice-lock phase is also refused rather than acquired out of order.

The pivot resource `client_invoice_line_time_entries` follows `client_time_entries`
in the registry. This adds a bounded lock on one entry's allocations, not locks
on all unbilled time. `TimeMutationConcurrencyTest` drives a separate invoice
writer after the initial probe, including a caller with an existing transaction
snapshot, and checks committed billing state from a fresh connection. It also
covers issuance winning that race. A failed draft regeneration restores approval,
pricing and allocation together.

## Check-then-act inventory

Every guard that reads a condition and then writes on the strength of it, with
what makes it sound. A guard with neither a lock nor a constraint is a gap, and
gets a follow-up rather than an inline fix.

| Guard | Backed by |
| --- | --- |
| `InvoiceLifecycleService::issue()` — only a draft may be issued | The invoice row lock taken by `lockInvoice()` at the top of the same transaction |
| `InvoiceLifecycleService::issue()` — a row that claims a span states one, and its `invoice_kind` is readable | The same invoice row lock. The period, kind and interval-direction checks read the **locked** row and run before `$issueDate` and every mutation, so a concurrent `updateDraft()` cannot slip a boundary out from under them and a refusal leaves the draft byte-identical. Not backed by a constraint: both boundaries are nullable by design (#73) and stay that way, because an incomplete draft has charged nobody and must remain creatable. Covered by `UndatedPeriodIssueRefusalTest` |
| `InvoiceLifecycleService::refreshStatus()` — a status nobody can read is neither rewritten nor valued at zero | The invoice row lock its three callers already hold, plus the payment row lock in `setPaymentStatus()` / `setRefundedAmount()`. It refuses a draft invoice, an unrecognised invoice status, and any payment row whose status is outside `InvoicePaymentStatus`; all three throw inside the payment transaction, so the insert or update rolls back. The repair path stays open because `setPaymentStatus()` writes its recognised replacement *before* recomputing. Covered by `PaymentStatusVocabularyTest` and `UndatedPeriodIssueRefusalTest` |
| `InvoiceLifecycleService::issue()` — an interim claim never charges more than the cycle's cumulative excess | The **agreement** row lock, taken before the invoice from the caller's copy and checked against the locked invoice, then a locking read of the cycle's charged interim claims before the company — see [Issuing an interim overage claim](#issuing-an-interim-overage-claim). Refuses rather than recomputing the reviewed amount. Covered by `InterimClaimValidityTest` and `InterimClaimConcurrencyTest` |
| `InvoiceLifecycleService::issue()` — overpayment credit is not spent twice | The **company** row lock, taken straight after the invoice lock and before `issue()`'s first ordinary read, plus the `credit_revision` check in `OverpaymentCreditService::lockForSpending()` — see [Spending overpayment credit](#spending-overpayment-credit). The lock alone was not enough: the ledger is built from ordinary reads, and a transaction whose snapshot predated a competing spend could wait for the lock and still read the credit as unspent. Covered by `CreditSpendConcurrencyTest` and, sequentially, `BillingTenantIsolationTest::test_two_drafts_cannot_both_spend_the_same_credit` |
| `InvoiceLifecycleService::applyPayment()` — one payment per idempotency key | `payment_idempotency_unique` on `(workspace_id, idempotency_key)`. The constraint, not the lock, is what makes this absolute |
| `InvoiceLifecycleService::applyPayment()` — payment does not overtake an automatic provider call | The invoice lock, then the automatic delivery claim lock. A claim newer than one hour refuses payment; an older ambiguous claim remains as audit evidence while the invoice workflow is cancelled and payment may proceed |
| `InvoiceEmailService::record()` — one client delivery per workspace/idempotency key | `cied_idempotency_unique` on `(workspace_id, idempotency_key)`. Cross-invoice insert collisions reload the winner and return the same result or a bounded domain conflict; `InvoiceDeliveryConcurrencyTest` forces both MariaDB processes past the initial empty lookup before either insert |
| `InvoiceDeliveryStatusService::record()` — a later provider event never overwrites a more severe one | The delivery row lock, and the severity comparison reads the status from the **locked** row. The provider retries and batches independently, so a hard bounce and a late `delivered` for one message can arrive together; read unlocked, both saw no status and the second write won. Covered by `InvoiceDeliveryStatusConcurrencyTest` (two MariaDB processes, the bounce held after its comparison) |
| `InvoiceLifecycleService::issue()` — a monthly invoice is not issued on earlier catch-up that has moved since it was generated | The **agreement** row lock, taken from the caller's copy before the invoice when that copy records a basis and checked against the locked row - the lock generation and void hold, so two issues re-reading each other's rows are serialised rather than deadlocking - then the invoice row lock, then `DraftCatchUpDependencies::assertSizedAgainstCurrentCharges()`: a **locking** read of the earlier invoices its `catch_up_basis` window covers (and, for a draft with no figure, of its additional-hours lines), straight after the invoice's own lock and before the credit lines and company. It carries no subquery, so it fixes no snapshot before the credit lock. A locking read returns the current row, so an agent transaction whose snapshot predates the lock cannot pass on an old figure. It locks every charged invoice of the agreement through the window, a set that grows with the agreement's history; the transaction is short and a single operator's, so a payment on an old invoice waits for it rather than racing it. Covered by `EarlierDraftCatchUpTest`. Accepted, not fixed: an earlier draft that billed nothing when the later invoice was issued and is regenerated afterwards (see [billing.md](billing.md#minimum-availability-rule-catch-up-billing)) |
| `InvoiceLifecycleService::issue()` — a draft charges only work its agreement bills, where a company-wide agreement and a project's own divide a project (#819) | The client's **agreement** row locks taken first for the handover check, from which `ProjectWorkOwnershipReader::fromLockedSegments()` derives the rule again; then, after the draft's lines and before any other time, a locking read of time the other agreement charged, and in `assertChargesOnlyWorkItsAgreementBills()` of the draft's own time, milestones and expenses. The overlap guard's reads are ordinary and decide nothing alone: a row can be allocated once (unique workspace, time entry). Covered by `CompanyWideBesideProjectAgreementTest` and `LockOrderConformanceTest` |
| `InvoiceLifecycleService::void()` — an issued invoice a live later invoice was sized against is not voided | The **agreement** row lock for any invoice with an agreement, taken from the caller's copy before the invoice and checked against the locked row, which monthly generation holds while it records its basis; then a locking read of the agreement's live invoices whose `catch_up_basis` names this one. Covered by `EarlierDraftCatchUpTest` |
| `InvoiceLifecycleService::void()` / `releaseAllocations()` — released time is re-approved, not left invoiced | The invoice row lock, then the time-entry rows before they are rewritten |
| `InvoiceNumberAllocator::next()` / `forIssueMonth()` — the next number is not handed out twice | The workspace row lock, then the counter row; and `(workspace_id, invoice_number)` unique behind both. `forIssueMonth()` reads the highest `PREFIX-YYYYMM-NNN` sequence under the same two locks, so two cadence runs in one workspace are serialised before either reads it |
| `BillingScheduleService::generateDue()` — a period is not billed twice, by this schedule or by the agreement's own cadence path | The schedule row lock, then the agreement row lock, plus the application guard in `BillingPeriodCollisionResolver`. `billing_schedule_service_period_unique` **does not** carry this: a unique index does not constrain a null, so it never covered the unlinked case. Since #219/#224 the guard matches the tenant and the *overlapping* period first and reads ownership only to decide whose invoice it is — a null `client_billing_schedule_id` means *unclaimed* rather than no match, narrowed to this agreement and, for unlinked rows only, to the kinds `InvoiceKind::cycleGuardExclusions()` allows to block. Every non-null id is resolved against the invoice's own workspace and client, so lineage that dangles, crosses tenants or contradicts itself is refused rather than read as someone else's; so is a row attributable to nobody when any other agreement or active schedule could own it, one of this schedule's own invoices that states no complete period, and one carrying a status no enum case matches (unknown statuses fail closed, matching `InvoiceStatus::isSettledValue()`). Complete and incomplete periods are fetched by one query and classified by one set of ownership rules — a missing boundary reads as unbounded in that direction, and only candidates that could overlap *this* period are considered at all. A **known** void clears before any of that unless it covers the period exactly, so voiding stays the documented way out. Serialised against itself by the schedule lock, and against the other cadence generator by the **agreement** row lock it takes next — see below. Covered by `BillingWorkflowTest::test_an_unlinked_invoice_stops_a_schedule_billing_its_period_again`, `::test_an_invoice_owned_by_another_schedule_does_not_block_this_one`, `::test_an_ad_hoc_invoice_sharing_the_period_does_not_block_the_schedule`, `::test_another_agreements_unlinked_invoice_does_not_block_this_schedule`, `::test_an_invoice_naming_a_schedule_that_does_not_exist_is_refused`, `::test_an_invoice_naming_another_clients_schedule_is_refused`, `::test_an_invoice_naming_another_companys_agreement_is_refused`, `::test_an_invoice_whose_schedule_and_agreement_disagree_is_refused`, `::test_an_unattributed_invoice_is_refused_when_a_scheduleless_agreement_could_own_it`, `::test_an_invoice_containing_the_period_is_refused_rather_than_billed_again` and `::test_an_invoice_of_this_schedule_with_no_period_end_is_refused`, `::test_an_unrecognised_status_refuses_rather_than_clearing`, `::test_a_voided_overlap_clears_even_with_dangling_lineage`, `::test_a_periodless_invoice_that_cannot_reach_this_period_does_not_halt_it` and `::test_consecutive_periods_are_adjacent_for_every_cadence_and_awkward_start` (the adjacency the overlap refusal rests on). `::test_a_pending_draft_for_the_period_neither_bills_it_nor_advances_the_schedule` (a draft has claimed the period without billing it, so the schedule stops rather than advancing past it). `ScheduleGenerationPreflightTest::assertPredictionMatchesTheRun()` asserts the pre-deployment preflight and this run agree in both directions |
| `ClientInvoicingService::generateMonthlyInvoiceForWorkPeriod()` — one cadence invoice per period | The agreement row lock, taken first because the invoice rows it guards against may not exist yet |
| `AgentInvoiceOperations::generate()` (`invoices.generate_period`) — one draft per cadence period, whatever the idempotency key | The maintenance share lock, then the agreement row lock, then a **locking** read of the period's non-void cadence invoice, before the engine. A second call with another key waits on the agreement and is refused once the first draft is visible; a retry with the same key waits on its receipt and replays. `invoices.preview_period` takes the same guard in its own transaction, which it always rolls back, so it blocks and is blocked exactly like generation and is not a maintenance exemption. Covered on MariaDB by `GeneratePeriodConcurrencyTest` |
| `InterimOverageGenerator::generateInterimOverageInvoice()` — no interim after the cycle is charged, no duplicate interim draft | The agreement row lock, then the candidate invoice rows under it. On the create path it then takes the numbering rows through `InvoiceNumberAllocator::lockNumbering()` **before** recombining fragments, so this path reaches `client_time_entries` after `workspaces` and `workspace_invoice_counters` like every cadence path (#222) |
| `InterimOverageGenerator::releaseUnchargedInterimClaims()` — only an unsettled draft is stripped | Locks the drafts, then **re-reads each one and re-checks its status** before rewriting. The cadence path holds the agreement and `issue()` holds the invoice and the company, so nothing else stops an operator issuing a draft between the read and the delete |
| `AllocationService::recombineUnlinkedFragments()` — only a wholly unbilled group merges | Locks the lineage group, then validates the project chains **after** taking those locks, so a concurrent edit cannot move a fragment between the check and the destructive merge |
| `TimeEntryMutationService::update()` — an entry on a draft may be edited | Locks the company's agreements, then its invoices, then the entry — then re-verifies that the entry's allocated invoice is among the ids it locked, and refuses if the allocation moved |
| `InvoiceFromTimeService::addTime()` — an existing ad-hoc draft gains only unallocated time | Locks the target invoice, verifies its version and draft kind, then locks selected entries in ID order and reads their allocation pivots with a current locking read. Existing lines are retained; totals increment from the locked invoice state. A two-process MariaDB test covers an allocation committed after an older transaction snapshot |
| `TimeEntryMutationService::unapprove()` — billed time keeps its approval | The same agreement, invoice, entry and allocation-pivot locks as `update()`. Snapshot pivot membership must match the current read, and invoice status comes from the locked invoice model, so an `issue()` that commits first leaves the entry `invoiced` (refused) and one that waits finds it already returned to draft and the draft rebuilt without it |
| `PaymentReconciliationService::upsert()` — active allocations do not exceed the payment net of refunds | Locks the payment, the existing reconciliation, and the sibling active rows it sums, all before the write; `pr_payment_system_transaction_unique` behind it |
| `SubjectBoundAccounts::resolve()` (package), through `App\Auth\OAuthAccounts::lockForUpdate()` — one account per provider subject and per email | Locks the provider subject's row, then the holder of the address about to be written, and refuses with a 409 before any write if that is another account; `users.email` unique behind it |
| `PackageRequestWorkflow::submit()` — an address has at most `MAX_OPEN_PER_ADDRESS` open sign-up requests in a workspace | The address's lock key, `service_package_request_addresses` on `(workspace_id, email_hash)`: upserted, then locked `FOR UPDATE` before the open requests are counted, so a second submission from the address waits at the upsert until the first has inserted its request and committed, whether or not the key existed. An upsert, not an ignored insert: InnoDB locks a duplicate an upsert meets exclusively, while an ignored insert takes a shared lock two submissions would each hold while waiting to upgrade it (#715). Not the workspace row, which every workspace-scoped insert's foreign key check reads. `LockResource::ServicePackageRequestAddress` sits after `ServicePackageRequest`, because `erase()`, under the request's lock, deletes the key, which holds nothing but the hash. Covered on MariaDB by `PackageRequestAddressConcurrencyTest` (#667) |
| `ManualClientEmailBudget::admit()` — a workspace addresses at most `svc.client_email.daily_recipients` people by hand in a rolling day (`invoices.send`, manual payment reminders) | The workspace's budget key, `client_email_budget_locks` on `workspace_id`: upserted, then locked `FOR UPDATE` under the invoice lock, before the recent manual deliveries and reminders are counted and in the transaction that inserts the new one, so a second send in the workspace waits for the first to commit. Not the workspace row: the agent API's receipt insert has already share-locked it through its foreign key in both transactions, and two upgrades would deadlock. The count is an ordinary read, and the agent API's snapshot can predate the lock, so the key also carries `admitted_recipients`, a total only admissions add to: read through the snapshot before the upsert and again under the lock, the difference is the recipients of sends the snapshot cannot see, and it is counted on top. `LockResource::ClientEmailBudgetLock` sits after `ClientInvoice` and before the delivery and reminder rows. One admission per workspace per transaction: the snapshot read is only a snapshot read before the transaction first writes the key, and the upsert writes it even on a refusal, so a second `admit()` would read its own write and miss what committed after the snapshot. `admit()` therefore throws on a second call for the same workspace in one application transaction (a savepoint counts as the same one) and on a call outside any transaction, and a caller admits every recipient of a send in one call. A manual reminder is admitted for the recipients it is registered with; `PaymentReminderService::sendRegistered()` claims it later, under the reminder's lock, where taking the budget key would invert the order, so a claim that would reach anyone not in the registered list cancels the reminder instead and the person asks again, which admits the whole list. A claim that reaches fewer still sends, and its admission is not refunded. Not covered: a keyed retry of a failed manual delivery resends without being counted again. Covered by `ManualClientEmailBudgetTest`, `PaymentReminderServiceTest` and, on MariaDB, `ManualClientEmailBudgetConcurrencyTest` |
| `ProposalWorkflow::accept()` — a proposal is accepted once, and a request's new engagement creates one project | The proposal row lock, then the request it answers, then the company; `client_agreements.source_proposal_id` unique behind it. The project is created under all three, so the second of two acceptances finds the proposal accepted and creates nothing. Covered on MariaDB by `EngagementAcceptanceConcurrencyTest` |
| `WorkspaceExpenses::approve()` / `unapprove()` — only a status the lifecycle allows may move | The expense row lock, taken through the workspace-scoped query so the lock statement itself carries the tenant predicate; the status is then re-read from the **locked** row, never from the model the caller passed in |
| `WorkspaceExpenses::update()` — only a draft's facts may be rewritten | The same expense row lock and the same re-read. An approved expense is refused, so the amount a manager passed is the amount that is billed |
| `WorkspaceExpenses::discard()` — an invoiced expense is not withdrawn | The same lock, and `ExpenseStatus::hasBeenInvoicedValue()`, which answers yes to a status it does not recognise |
| `CredentialRevoker::revoke()` — an unrevoked agent credential is revoked once, whether a connection disconnects itself, an operator revokes a named token or every connection a person holds, or the deployment smoke ends its own | The selected access-token row locks, taken before any refresh credential is revoked so a concurrent refresh cannot mint a replacement between the read and the write; refresh tokens and authorization codes are then revoked before the access tokens themselves |

### The two cadence generators exclude each other on the agreement

Two paths can create a cadence invoice for one agreement and period:

- `BillingScheduleService::generateDue()`
- `ClientInvoicingService::generateMonthlyInvoiceForWorkPeriod()` and the
  non-monthly cadence path

They used to lock **different rows** — the schedule and the agreement — so
neither lock was visible to the other, both transactions could read "no invoice
covers this period", and both could insert. `billing_schedule_service_period_unique`
does not reject the pair: the schedule path writes its own id and the other
writes null, and a unique index does not constrain a null in any case.

`generateDue()` now takes the agreement row lock immediately after the schedule
lock and before anything reads a period, so the two generators serialise on one
row and the second reads what the first wrote. The registry already ranks
`client_billing_schedules` before `client_agreements`, so this is an acquisition
in order rather than a new pair, and `LockOrderConformanceTest` records it.
`CadenceGeneratorConcurrencyTest` runs the two generators in separate MariaDB
processes, each held after its guard and before its insert, in both orders:
before the change both reached the insert and August was billed twice; now the
second waits on the agreement and finds the first one's invoice.

## Spending overpayment credit

At issue the system checks the reviewed source-to-charge allocation against current eligible funds. A different allocation requires refreshing the draft. Funding comes from canonical payments. The append-only journal fixes issue attribution and records holds and reversals. Under REPEATABLE READ an ordinary read returns
the snapshot fixed by the transaction's *first* ordinary read, and taking a lock
later does not refresh it. So before this section existed, the company lock
serialised spenders without making them see each other: a transaction whose
snapshot predated a competing spend waited for the lock, got it, read the credit
as unspent, and spent it again. `CreditSpendConcurrencyTest` reproduced that on
MariaDB 10.11 (`innodb_snapshot_isolation=OFF`) in both shapes below — 100.00 of
credit consumed twice — before the change.

**What serialises consumption.** The company row lock, as before. It ranks after
invoices and payments, so it is taken after them: `issue()` takes it straight after
the invoice lock; the payment writers after the payment, the invoice and the
reconciliation rows they lock. Nothing locks an invoice or a payment after the
company, and no lock is added beneath it.

**Which reads are authoritative.** The locked invoice and the locked company row
(a locking read is a current read). The ledger's ordinary reads are trusted only
when `lockForSpending()` has shown the snapshot is not older than the last pool
change: it reads `client_companies.credit_revision` once through the lock and
once through the snapshot, and refuses with `CreditPoolChanged` when they differ.
The revision is compared only when the draft carries credit to spend — known from a locking read of its own credit lines, taken after the invoice and before the company — so a draft spending nothing is never refused because another invoice of the company moved the pool. That refusal is the only defined outcome for a stale snapshot — it cannot be
refreshed from inside the transaction — and it writes nothing, so the draft is
exactly as reviewed and no delivery or notification is registered. A retry in a
fresh transaction is always safe.

Two shapes of stale snapshot, and what each now does:

- **`issue()` owns its transaction.** The company is locked before its first
  ordinary read, so the snapshot starts after any competitor has committed. The
  revision check passes by construction and the allocation must match the preview.
- **The caller's transaction already read something** — `generateDue()` plans
  inside its transaction and then issues, and any caller can do the same. The
  snapshot predates `issue()`; if a pool change committed after it, the issue
  refuses. Before, it spent credit the snapshot still showed.

**Which writers participate.** Every writer that can *shrink* available credit
advances `credit_revision` through `recordPoolChange()`, in the same transaction
as its change and under the company lock:

An issue writes the allocation in the same transaction as its invoice. A permitted void or reopen records compensating movements. Purchase receipts, status changes, refund updates and operator decisions use the same account lock. Reservations and holds are part of available credit. A draft refresh replaces its preview without consuming funds. An unchanged amount from a different source still requires review.

**Auditing a pool.** `svc:billing:audit-overpayment-credit` compares funded with
consumed per workspace, company and currency in integer minor units. The ledger
clamps what remains at zero, so "no credit available" says nothing about whether
credit was ever spent twice; the audit asks directly. A deficit is never offset
by another pool's surplus, and a pool holding data the ledger cannot read is
reported as unevaluable, with reasons, rather than as zero. A deficit is a
current state to investigate, not proof of its cause, and the command repairs
nothing.

## Issuing an interim overage claim

An interim overage draft bills `cumulative excess through its month - interim
hours already charged before it`. A draft is not a charge, so two drafts
generated before either is issued each claim the overage the other covers.
`InterimClaimValidityTest` reproduced it on the legacy monthly-terms branch
(quarterly, interim billing, 10 retainer hours a month, 15 worked in each of
January and February): the January draft claimed 5 hours, the February draft
10, both issued in either order, and 15 hours were charged against 10 of
excess. The cycle's closing invoice then recorded the 15 as "already billed" in
a zero-value reconciliation line and corrected nothing.
`InterimClaimConcurrencyTest` reproduced the same outcome with the two issues in
separate MariaDB processes.

**The invariant**, per agreement cycle: at the end of every month before the
closing one, the hours on charged interim invoices ending on or before that month
never exceed the cumulative excess through that month. `issue()` refuses a draft
that would break it, through `InterimOverageGenerator::assertClaimIssuable()`.
Cumulative excess never decreases through a cycle, so it is checked at the
draft's month end and at the end of every charged claim that ends later.

The check, the cycle's claims and the cadence reconciliation are all found by
agreement id, so `issue()` refuses a complete `interim_overage` draft naming no
agreement outright (#342): it would be invisible to its real agreement's cycle,
and the closing invoice could bill its hours again. The generator never writes
that shape; the refusal is for imports and hand edits. A charged one keeps its
idempotent `issue()`. The same refusal covers an interim naming a missing agreement
or another company's, before the credit and company locks. Covered by
`InterimAgreementLinkIssueTest`.

**Out-of-order issuance.** When the check fails, it is repeated at the figure a
regeneration would target now. If that passes, the draft is stale — a claim
before it was charged after it was generated — and the refusal
(`InterimClaimRefused`, `regenerate: true`) says to regenerate it. If it fails
too, a later month's claim has already charged this overage, and no regeneration
of this month changes that: the refusal (`regenerate: false`) names the later
invoice and says to discard the draft or close the cycle, which releases
uncharged interim drafts. The reviewed amount is never rewritten at issue, and
drafts are still not counted as charged, so an abandoned draft cannot cause
underbilling. A draft that is stale in the other direction — its claim is now
*smaller* than the cycle could bear, for example after an earlier interim was
voided — is not refused: it cannot overcharge, and the cycle's closing invoice
bills the remaining overage.

**Serialisation and lock order.** Two interim issues of one agreement must not
be checked at once. `issue()` locks the agreement first — from the caller's copy
of the invoice, because nothing may be read or locked ahead of it — then the
invoice, and refuses if the locked invoice names a different agreement. The
cycle's charged interim claims are then locked (`lockCycleClaims()`, a current
read, so a claim voided or charged a moment ago is seen as it is), then the
draft's lines, then its time (`lockTimeFingerprint()`, the dispute guard's
locking read of the charged time and its pivots, and a cadence draft's
held-work basis, `HeldWorkBasisRecorder::assertCurrent()`), then its expenses, then the
company, and only then is the ledger read. The order is agreement → invoice →
cycle claims → lines → time → expenses → company, which the registry already
declares; nothing is locked inside an invoice-locked body that ranks before
invoices. The fingerprint was once taken inside `lockCycleClaims()`, before the
lines: an inversion the conformance fixture did not see while it lost the
frames of transactions followed by an after-commit transaction (Laravel runs
those callbacks before it announces the commit). The recorder now archives
such a frame instead of dropping it.

**What is authoritative.** The charged claims, through the locking read, and
the time the ledger is built from, through a fingerprint. `lockTimeFingerprint()`
fingerprints the company's time entries in the agreement's scope (its project,
when it names one) from the agreement's first month to the cycle's end — every column the ledger's arithmetic reads, the dispute, settlement and version columns, soft-deleted rows
included — with a locking read (time entries rank after invoices and before the
company); `assertClaimIssuable()` fingerprints the same rows with an ordinary
read after every lock. When `issue()` owns its transaction the two agree by
construction. A caller whose transaction already read something — the agent
API's `invoices.issue` runs inside its receipt transaction — may see time
through a snapshot older than a committed change, and then the fingerprints
differ and the issue is refused with the retryable `InterimLedgerChanged`,
writing nothing (`InterimClaimConcurrencyTest::test_a_stale_time_snapshot_cannot_approve_an_interim_claim`
cut January's time after such a snapshot; before this check February's 10-hour
claim issued against 5 hours of excess). A time entry inserted into the range
between the two reads can also make them differ; that refusal is conservative
and a retry resolves it.

**Where the time was placed (#718).** The ledger also reads rows no time entry
records: the line and invoice that absorbed deferred work (its capacity month),
and live invoices' re-carried deferred lines. With rollover, deferred hours
placed in a month use capacity that would otherwise roll into the next, so a
released allocation or a redated line changes the excess without touching a
time entry. `issue()` therefore also takes, with share locks, the client's other
invoices (`lockLedgerInvoices()`, in the invoice phase after the claims), their
lines (`lockLedgerLines()`, after the draft's lines) and those lines' allocations
(`lockLedgerAllocations()`, after time and before the disputed expenses), and
`assertClaimIssuable()` compares each with the same read through the snapshot
(`InterimLedgerFingerprint`), refusing with `InterimLedgerChanged` on any
difference. The draft is left out, since the issue writes it before the check.
`InterimClaimConcurrencyTest::test_a_stale_allocation_snapshot_cannot_approve_an_interim_claim`
releases the allocation, or redates its line, after the caller's snapshot;
before this, February's 5-hour claim issued against no excess. The share locks
on every invoice of the client make a concurrent write to any of them wait for
the issue, and every writer of those pivots takes its invoice lock first, so
the allocation lock after time cannot wait on a pivot writer that holds time.

**Unreadable statuses fail closed.** An interim invoice of the cycle whose status is not one the application recognises may have charged the client, so it is not left out of the claims: the draft is refused until that status is classified, as `InvoiceStatus::hasChargedValue()` treats an unknown value everywhere else.

**Scope.** Only drafts with an agreement and a complete, ordered period are
checked; the period checks refuse the rest with their own repair advice,
unchanged. The native period-retainer branch caps each month's claim by that
month's own hours against a pool that already includes earlier months, so it
does not produce the overcharge in the reproduced shape; it is covered by the
same tests as regression coverage and must keep issuing both drafts.

## Reading after a lock: the snapshot ratchet

Under REPEATABLE READ a locking read sees the latest committed rows and an
ordinary read sees the transaction's snapshot, fixed by its first ordinary
read - possibly in a caller, before any lock: the API's mutation executor
reads the target before the billing action locks anything. A transaction
that checks state with locking reads and then derives a write from an
ordinary read of the same table can write back state older than it checked.
#655 found two: a buy-down attached to a draft renewed its held-work basis and
totalled its lines from the snapshot, and an issue marked time invoiced and
wrote the accounting journal from lines a regeneration had replaced.

So a write derived from rows the transaction has locked reads them with a
lock (`HeldWorkBasisRecorder::renewCurrent()`, the attach's line totals), or
the transaction refuses when its snapshot disagrees with the locked rows
(`InvoiceLifecycleService::assertSnapshotHoldsTheLockedLines()`, which every
later ordinary read of the draft's lines then relies on). Issue also locks the time a
cadence draft's *Still deferred* statement may list, with the draft's other
time and before the company (`lockDeferredCandidates()`), and the statement it
freezes from ordinary reads must list each of those rows as it is now, or the
issue refuses: a deferred hour withdrawn after the caller's snapshot would
otherwise be printed as it was.

`LockOrderConformanceTest` records, on the MariaDB lane, every ordinary read
of a table its transaction has already locked, keyed `opener > reader table
#shape` - the shape a hash of the statement with its values taken out - in
`tests/Concerns/RecordsSnapshotReads.php`, and requires the set to equal
`tests/Fixtures/Concurrency/snapshot-reads.txt`. A second, different read in
a method already listed is therefore a new entry. Some entries predate the
check and are unreviewed; those with a `# reason` were reviewed, issue's among
them (#661). A new one fails until it is made a locking read, refused, or
pinned with the reason it cannot change money.

The three generation openers (`generateMonthlyInvoiceForWorkPeriod`,
`BillingScheduleService::generateDue`, `generateInterimOverageInvoice`) are
reviewed in full (#718). Their reasons rest on two facts:

- **The snapshot follows the agreement lock.** Each generator opens its own
  transaction and takes the maintenance share lock and the agreement row lock
  before its first ordinary read, and InnoDB fixes the snapshot at that first
  ordinary read. So the agreement's own invoices, lines and row are read as
  every writer that holds that lock left them: the generators, void, discard
  and reopen. A hand edit reaches only an ad-hoc draft.
- **The issue re-reads what can still move.** Time, expenses, other agreements
  and the company's credit have writers that do not take the agreement lock.
  Generation's reads of them are either checked against the row's lock where
  they are written (`attach`, `pricedEntry`, the expense claim's locking
  re-read) or re-read under lock at issue:
  - the pricing, held-work and catch-up bases;
  - the segment checks over the agreements `lockHandoverSegments()` locks;
  - the interim claim's ledger;
  - `lockForSpending()` and the credit cap.

One gap is not the snapshot's. A schedule period's handover check can miss a
successor activated after generation's snapshot, because activation takes the
company lock rather than the outgoing agreement's. This is reachable only when
the outgoing agreement is not active: activation refuses a successor that
overlaps an active agreement in its scope (`assertNoOverlappingActiveAgreement`).
A schedule, though, generates whatever its agreement's status. A successor
activated just after generation commits meets the same invoice, since
activation does not check the outgoing agreement's invoices, so a lock in the
generator would not close it.

Package acceptance (`PackageEnrollmentWorkflow::accept`) runs the same engine
for a sign-up's first period. Its transaction can read before the agreement
lock, but the second fact needs no snapshot timing. The engine's time reads
are checked where the rows are linked, or are recorded in the pricing and
held-work bases. Acceptance issues that first-period draft in the same
transaction, so `issue()`'s locked re-reads run before it commits.

The payment writers (`applyPayment`, `writeRefundedAmount`,
`writePaymentCorrection`) lock the invoice before their first ordinary read.
Every write of a payment's money holds that lock too: `applyPayment`,
`writePaymentStatus` and `writeRefundedAmount`. So `refreshStatus` sums the
invoice's payments as they stand when it writes the paid amount, balance and
status. The processor callers keep to this: `StripeWebhookService::handle`
resolves its scope outside the transaction, and `refundExisting` locks the
payment first. The hand-recorded path compares the invoice's revision instead
(`assertCurrentInvoiceSnapshot`). Nothing enforces that ordering for a new
caller of the processor path. A caller that reads before the invoice lock
would need that revision check too.

The agent API's time edits (`TimeEntryMutationService::serialized`) read the
entry before any row lock, so their snapshot predates every lock they take.
`allocatedInvoice()` compares the entry's allocation rows in the snapshot
with a locking read of them, and refuses a difference with a 409. Every later
read of the allocation then agrees with the locked rows, and stays agreeing
while they are held. Whether the allocated invoice is a draft is decided from
the invoice row locked earlier, never from a re-read.

### Agreement overlap checks refuse an older snapshot (#718)

The overlap check (`hasOverlappingActiveAgreement`) and proposal acceptance's
active-agreement check are ordinary reads under the company lock
(`ProposalAcceptanceAgreementQuery::lockCompany`). They see their
transaction's snapshot, which could predate an activation that committed while
they waited for that lock. Both agreements then went live.

The snapshot can be fixed before the lock in two ways:
- **In activation itself:** a draft's package sign-up check was its first
  ordinary read. Activation now takes the company lock first.
- **In the caller:** the agent API's executor and package enrollment read
  before calling in. No lock taken later can move that snapshot.

So each company has an agreement revision, a row of its own in
`client_agreement_revisions`. Every write that can make two agreements
overlap advances it under the company lock (`recordAgreementChange`):
- activation;
- a date edit on an active agreement;
- an undone scheduled end of an active agreement;
- a proposal accepted into an active agreement.

`lockCompany` reads the revision with a lock and through the snapshot, and
refuses a difference with the retryable `AgreementsChanged`. Undoing a
scheduled end is covered the same way, though it reads before its company
lock, which must follow the cancellation-record locks.

The revision is not a column on the company. An ordinary read of a row the
transaction has already written returns that row's current version, and a
package sign-up spends overpayment credit, which writes the company row,
before it activates. A revision there would match whatever the snapshot's age.
Nothing but the writes above touches the revision row, and each of them comes
after its own check.
`AgreementActivationConcurrencyTest` holds one activation with its snapshot
taken while another commits, at top level and inside a caller transaction that
read first. Before the fix both went live.

With this, every entry in `snapshot-reads.txt` carries a reviewed reason.

`tests/Feature/Billing/BuyDownAttachSnapshotTest.php` holds the two-session
regressions, run from a worker whose snapshot predates the state it acts on;
`tests/Feature/Billing/IssueTimeLockOrderTest.php` holds issue's lock-order
races against approval, ad-hoc rebuilds and hand edits.

## Adding a lock

1. Write `->tap(Locks::forUpdate())` where you would have written
   `->lockForUpdate()`. It goes in the same chain and returns the same builder.
2. If the table has no `LockResource` case, add one **in the position the
   acquisition order puts it** — not at the end. An unregistered table is
   refused at runtime rather than silently unranked.
3. Run `LockOrderConformanceTest`. If it reports a new inversion, the lock is in
   the wrong place, or the registry is, and the failure names which pair
   disagrees. Deciding it is the registry means moving the case *and* saying why
   here.

The table a lock is filed under is read off the query's own `from`, for a model
builder as much as a plain one — never off `$query->getModel()->getTable()`.
They agree for every chain in this application, and they are still not the same
fact: `for update` locks the rows the statement selects, so a builder repointed
at another table locks that table, and filing it under the model would record a
lock on rows nobody held. So a lock on a table with no case is refused even when
the model in the chain has one.


## Prepared attachment publication

Agent receipt uploads prepare and verify bytes before reserving a mutation receipt or locking an expense. A staged recovery row records both keys outside that mutation transaction. The recorded publication order is `AgentMutationReceipt`, `ClientExpense`, `ClientAttachment`; only database state changes in the locked section. Rollback leaves the durable row staged, so repair can remove either object after a terminated request. Failed cleanup retains that row.
### Project administration

Project creation locks its tenant-owned client company before inserting a child.
Project edits and member access changes lock the tenant-owned project, constrained
to its company, before checking the expected revision. Access changes first take
the workspace access lock (see *Workspace access mutations*), and after the
project re-read the actor's own staff membership under it, refusing an actor
demoted since the fast manager check. They then lock the target's
`workspace_memberships` row and refuse workspace owners/admins.
`WorkspaceMembership` therefore follows `ClientProject` in the lock registry.
Every access change advances the project revision in the same transaction, so a
concurrent access decision or project edit requires a fresh read. API receipt
locks still precede these domain locks. These order assertions cover one
connection; they do not claim a multi-connection race test.

`createForAcceptedProposal` creates the project of a request's new engagement
inside the acceptance, which holds the proposal, the request and the company.
It looks for a free project name with a locking read, because the acceptance's
snapshot can predate a project another transaction committed, and locks the
proposal author's `workspace_memberships` row before assigning them to the
project. A request already on a project has that project locked instead, after
the company, so its status, visibility and existence are current. It does **not** take the workspace access lock, the one assignment
write that does not: `Workspace` ranks before the request already held. The
membership lock is what makes the write safe: a removal or role change of the
author locks the same row, so it either commits first, and the acceptance reads
the role it left, or waits and then finds the assignment with its own locking
read. Covered on MariaDB by `EngagementAcceptanceConcurrencyTest`.

Task web and agent mutations share `WorkspaceTaskMutationAction`. Agent updates
now lock the tenant-owned task before checking `expected_version` and applying
title, description, status or visibility changes. Both task → project → company
ownership links are checked against the workspace, including replay reads. The
existing `ClientTask` lock rank applies; no new resource rank is introduced.


Proposal REST/MCP create locks the tenant-owned company before checking its opaque
revision. Send and accept lock the tenant-owned proposal before checking its opaque
revision. Acceptance takes the existing company serialization lock before portal
visibility reads, item snapshots or agreement decisions. This preserves the
proposal → company order and the current-read agreement guard. Proposal status and
terms changes advance `lock_version`; accepted business facts remain immutable.
### Workspace creation and attachment API locks (#386)

Fresh workspace creation locks its actor/client/idempotency-key reservation in
`agent_workspace_creations` before entering `AgentMutationExecutor`. This is the
only resource before `AgentMutationReceipt`: a tenant must exist before a
workspace-owned receipt can be reserved. The reservation's unique actor/client/key
constraint serializes competing creates, and its nullable workspace reference is
filled in the same outer transaction as workspace and owner membership creation.
The creation replay holds this same reservation and checks current membership.

Generic attachment upload first prepares verified bytes and commits a staged
recovery row recording both keys. It then takes the receipt lock and the explicit
tenant-scoped parent lock, checks its opaque version, and publishes only database
state under the attachment lock. A terminated request leaves its staged recovery
row available to repair. It appends a file
without changing the parent's business revision. Generic deletion takes its
receipt then the attachment row (`ClientAttachment`, after the supported parents),
checks the attachment version and changes lifecycle state. The existing web
attachment action shares storage/deletion behavior; staged web uploads retain the
storage adapter's repair contract. Signed URL preparation takes no mutation lock
and does not reserve a receipt. These order assertions are also covered by the
focused workspace/misc API fixture; SQLite checks ordering, not contention.

### Workspace access mutations

Staff memberships, staff project assignments and portal memberships change only
through `App\Services\Access\WorkspaceAccess` (and, for one project's
assignment, `WorkspaceProjectMutationAction::updateAccess`, which shares its
coordination). The exception is `createForAcceptedProposal`, which assigns a
project it has just created under the assignee's membership lock alone
(*Project administration*). Every other mutation runs in one transaction that:

1. refuses early from an unlocked read, so an obviously unauthorised call takes
   no lock;
2. locks the `workspaces` row first - the workspace-wide access lock, which
   serialises access changes within a workspace (it is the same row invoice
   numbering serialises on; both hold it briefly);
3. locks any projects whose revision it will advance, in id order;
4. re-reads the actor's staff membership with a locking read and decides again.
   A locking read sees the latest committed role even inside an enclosing
   transaction whose snapshot predates the lock, so an actor demoted or removed
   after the early check cannot complete the change;
5. locks and writes the assignment or portal rows, advances each affected
   project's revision, and appends an `access_audit_events` row carrying the
   context's operation and request ids.

Staff removal deletes the person's `client_project_memberships` explicitly, one
by one, each advancing its project's revision and leaving its own audit event,
before deleting the `workspace_memberships` row. The cascading composite key is
only a backstop.

Every read that decides what is locked, what revision advances or what an audit
event records is a current read. Plain reads only *propose*: a role change or
removal locks the projects a plain read of the person's assignments names, and
after the authority re-check takes a locking read of the assignments, which is
what decides - a project only it names is locked then, and one only the plain
read named is left alone. Portal changes do the same with the projects their
limits point at and the projects the caller asked for, so both the audit's
before state and the check that each project belongs to the company come from
locked rows. Locking a further project after the memberships happens only when
an enclosing transaction's snapshot predates the workspace lock. It cannot
deadlock with another access mutation, because each locks projects and
memberships under the workspace access lock. A request's new engagement does
not. While it waits for its author's membership it holds the project it has
just inserted, which no assignment names yet, and what its search for a free
name locked: each of the client's projects already using the title or a
numbered form of it, and the gap where the free name goes. Those rows are taken
in name order, not id order, so an access mutation locking two of them could in
principle deadlock with it; the database then rolls one side back whole. Project assignment changes read the
previous role for their audit event from the locked assignment row.

**Delegated staff writes** (`DelegatedStaffAccess`) change several workspaces in
one transaction and compare the provider's revision first. They lock every
workspace the actor manages, in id order, then the projects the person is
assigned to there, then the actor's and the person's staff memberships and the
person's assignments, all with locking reads; the revision is compared against
those rows, every change is decided, and only then are the `WorkspaceAccess`
operations called, re-taking locks this transaction already holds. Because each
read is a locking read, a caller whose snapshot predates another connection's
commit still compares against the committed rows:
`DelegatedStaffAccessRaceTest` (MariaDB) commits an assignment after the
caller's snapshot and requires the removal to be refused rather than take an
assignment it never disclosed.

**Portal invitations** (`PortalInvitations`, #430) call the identity provider,
and a network call never runs under the workspace access lock. Each operation
refuses early from an unlocked read, asks the provider with no lock held, and
then records the result in one access transaction that decides again: the
workspace, the invited projects (in id order, this client's only), the actor's
staff membership, then the invitation rows - the client's pending invitation to
the same address is locked and superseded before the new one is written. If
that decision refuses, or the write fails, the provider invitation just issued
is revoked again, so nothing refused here can admit anyone. Revocation asks the
provider first and records nothing if it cannot.

At sign-in, `WorkspaceAccess::applyPortalInvitation` takes each pending
invitation for the address in its own workspace's access transaction: the
workspace, the invited projects, the inviter's staff membership, the invitation
(re-read with a locking read: still pending, unexpired, same address), then the
portal membership it creates. The inviter's authority and each project's client
are decided from those locked rows, so an inviter demoted, or a project moved,
after the invitation was sent leaves it `not_applied` or the project dropped.

`LockOrderConformanceTest` drives every one of these writers. As elsewhere, the
assertions run on one connection and prove ordering, not contention.

### Square payout entries waiting for a payment (#495)

Payout webhooks and payout backfills store waiting facts in a short producer transaction that
locks only `square_pending_settlements`; it commits before attempting delivery. Delivery takes
the existing billing-maintenance share lock, the workspace's invoice payment, then its pending
settlement. The pending read is current even inside invoice reconciliation's outer transaction.
The recorder re-enters the already-held payment lock. A missing payment leaves the entry durable;
otherwise applying and consuming it commit together. Producers never hold a pending row while
waiting for a payment, so invoice reconciliation's retained billing locks cannot form the reverse
cycle. `SquarePendingSettlement` follows the billing resources and precedes the final Square-link
read in the lock registry.

### Generation writes from its snapshot (#718)

Cadence generation reads time, expenses and earlier invoices through its
transaction's snapshot and then writes rows from what it read. A time or
expense writer takes the row's lock, not the agreement's, so it can commit in
between - before generation's own locks, and before a caller's older snapshot
was even taken. Each write that is derived from such a read now confirms the
row is still the one it read, or reads it with a lock:

- **Splitting and linking time** (`TimeEntrySplitter::splitEntry`,
  `InvoiceLineComposer::attach`, `pricedEntry`) lock the row and refuse with the
  retryable `TimeChangedDuringBilling` when its minutes or version differ from
  the copy that was priced. A split otherwise wrote the old minutes back over a
  committed edit, and a whole entry was charged at minutes it no longer had.
  "The copy that was priced" is carried, not re-read: each `TimeEntryFragment`
  holds the entry's minutes and version from pricing, and `pricedEntry`
  compares the locked row with those. A second ordinary read would do at
  REPEATABLE READ, where it returns the snapshot, but at READ COMMITTED it is
  as current as the lock and agrees with it
  ([billing-simplification-plan.md](billing-simplification-plan.md), Part 1).
- **Recombining fragments** (`AllocationService::group`) decides a fragment is
  billed from its allocation rows read with a share lock, scoped to the
  workspace so the read is a bounded lookup. An eager load through the snapshot
  let a fragment billed since look free and be merged away with its allocation.
- **Claiming expenses** (`ExpenseInvoiceAllocations::rebuild`) prices the
  claimed expenses from a locking re-read, not the snapshot.
- **Releasing consultant time** (`ConsultantTimeReleaser`) and **deferring late
  work** (`LateWork::deferFromThePool`) are compare-and-sets that now also
  match the version the decision was made at; a moved row waits for the next
  generation.

`CadenceGenerationSnapshotTest` holds a generator at its first ordinary read,
commits each change from a second session, and checks the outcome. Ledger
quantities that are not tied to a linked row - re-carried deferred work and the
balance columns - are covered at issue by the pricing basis below.

### A cadence draft is issued only from the inputs it was priced from (#718)

A cadence or terminal draft's figures come from its agreement's ledger, and a
draft can sit for days before it is issued. `PricingBasisRecorder::record()`
stores on the draft, as `pricing_basis`, what its ledger read: the scope's time
through the work period's end (stopping the day before a successor in the same
scope takes over), where each row was placed - the line type and capacity date
of every allocation outside the draft - and the agreement's other live
invoices' billed overage and re-carried deferred lines. Only columns that can
move money are digested: an earlier draft's issue marking its time invoiced, paying an
earlier invoice, or editing a description refuses nothing. The basis also
records the last time entry and invoice it saw, so work logged afterwards is
later work for a later invoice, not a reason to refuse this one.

`issue()` recomputes the basis with locking reads and refuses with
`PricingBasisChanged` - after the more specific checks have had their say, so
work now outside the agreement's segment is reported as that - telling the
owner to regenerate, review and issue. A cadence draft with no basis is refused
with `PricingBasisMissing`. A reopened invoice's reissue is held to its basis
too. The reopen regenerates the draft, which records a fresh basis, and the
reopen's own charge check (`assertChargeUnchanged`) asks only whether a later
invoice was sized against it. Where the reads sit in the issue's lock order:

- The agreement's invoices and their re-carried lines are read with share
  locks at the time phase, after the invoice and lines they rank behind; every
  writer of those rows holds the agreement lock, which the issue of a draft
  with a basis takes first. The invoice read names only the agreement (no id
  range), so it scans the agreement's index and never touches a hand-edited
  ad-hoc draft (`IssueTimeLockOrderTest`).
- The time rows and the allocations reaching them are locked exclusively,
  after the maintenance share lock, as every billing writer that locks time
  does (`LockOrderConformanceTest::BILLING_WRITER_SITES`); exclusive from the
  first read, so the issue never upgrades a share lock it holds.
- The successor's start comes from the client's agreements the issue locked
  first (`lockHandoverSegments()`), not a later read.

At generation the basis is read through the generator's own snapshot, which is
the point: it must describe what the draft was priced from, and the issue's
locking re-read is what notices that the rows have since moved. Those reads are
pinned in the snapshot ratchet with that reason.

### Deferred buy-down reservation

`DeferredBuyDownAction::create` follows the enforced registry, whose agreement
lock precedes numbering, time entries and pivot claims. It locks the client's
agreements first (`DeferredBacklogReader::lockedSegments()`, the order `issue()`
uses) and prices the backlog from those rows: a successor for the same scope
ends the agreement's segment and so how far its backlog reaches, and read
through a caller's older snapshot a successor added since was missed and its
deferred work bought down at the outgoing terms (#718,
`BuyDownAttachSnapshotTest::test_a_buy_down_from_a_snapshot_older_than_a_successor_is_refused`). The company is scoped
and read here, not locked before the agreement: the current registry places
company locks after billing rows. The agreement lock is the serialisation point
shared with cadence regeneration. Selected entries are locked in id order, their
revisions are rechecked, and a current locking pivot read refuses allocation-only
changes even under REPEATABLE READ. Draft discard takes that agreement lock too.
The interleaving tests cover both reservation orders, and the existing lock-order
recorder checks the new writer's acquisition order. These single-connection tests
establish refusal/reservation semantics and lock order, not an independent
multi-process database stress test.

### Processor movement facts

The movement recorder takes the existing billing-maintenance share lock, re-reads the
workspace-owned payment under its row lock, then locks the provider/account/entry tuple in
`processor_movements`. The new child resource follows the late billing resources; recording
a movement takes no invoice lock and does not return to payment or invoice mutations after
locking the child. The payment lock serializes delivery for the same payment, and the unique
workspace/provider/account/entry index refuses a second binding to a different payment.
This preserves the existing order rather than changing any existing lock's rank.

## Historical sources and contacts

`historical_sources` serializes source-key reservations before native business
locks. HistoricalRecordRepository takes the source lock before checking or creating
a snapshot, so concurrent attempts cannot overwrite or retarget the same original.
Future import transactions must claim that source before native mutation, not
append a source lock after holding a billing/company lock.

`client_contacts` follows company/project locks. Contact creation locks the company;
editing locks the contact alone after a workspace/company-scoped lookup. No contact
operation creates or locks authentication, invitation, or billing records.

Historical library publication and blob metadata creation use that same source
lock after re-reading the source record in its workspace. Entries and file
metadata are immutable, so replay compares fingerprints/digests and never takes
an entry lock followed by a source lock. Private content-addressed file copies
can be repaired without changing the original source record.

### Covered Square payment recording (#499)

Recording a reviewed covered payment reserves its receipt, takes shared billing
maintenance and the target invoice lock, then calls the canonical provider-payment
ledger. It verifies the actor’s current workspace-manager membership with a
share lock after ledger writes, then checks the active `square_invoice_coverages` row with a current share
read last, after the ledger locks, while still holding the covering invoice.
`SquareInvoiceCoverage` follows the final `InvoiceSquareLink` resource. Coverage
changes take the invoice lock and advance its revision; stale preview versions or
a changed current coverage roll back both payment and receipt. Provider HTTP and
dispute reads happen before the transaction. Settlement metadata is applied after
the receipt transaction through the existing settlement recorder.

### Generation follow-ups (#735)

Draft regeneration deletes allocation and line rows by their primary keys. A
range DELETE through a line/time secondary index can next-key-lock the next
draft's allocation; after that is removed, the equivalent line-range DELETE can
produce the same cycle. Allocation ids are read currently through
`cilte_ws_line_idx`, and both deletes name the exact primary keys.

Recombination during generation visits only the agreement's project scope. It
locks selected roots in primary-key order, reads each root separately from its
siblings through `time_entry_split_parent_idx`, and reads existing allocations
through `invoice_time_entry_once`. The former root-or-sibling query could scan
and lock the whole workspace, and an allocation scan could then wait for a
second draft's detach while that draft waited for the first lineage lock.

Compare-and-set UPDATEs acquire row locks. New monthly generation reserves its
issue-month number before consultant release and late-work deferral. Non-monthly
generation reserves numbering before those writes when it can create its own
invoice or missing interim invoices. Existing monthly refreshes keep their number
and do not acquire the counter. The short, standalone release transaction has
no later numbering step.

Selected-time creation inserts its invoice header before locking the selected
work. Line preparation and totals are completed inside the same transaction,
before the generated activity is recorded, so invalid selections roll the
header back. An interim issuer may hold the client's invoice range before
reaching time; a selected creator waiting for that range must hold no time row.
The MariaDB regression overlaps these operations; whether the insert blocks
varies with the optimizer's range plan, so a separate query-order assertion
pins header-before-time on every engine.

An interim ledger refuses a same-workspace time allocation outside its locked
company-invoice line set, including legacy/imported allocations to another
company. It takes the current allocation read after the time phase and before
company credit locks, and a refusal leaves the draft and foreign allocation
unchanged.

Before a draft's exact-id reset, generation also verifies that its caller's
snapshot contains the current line set. A locking `MAX(id)` detects newly
allocated lines, then locking primary-key reads compare every snapshot line's
raw attributes (including identity). A mismatch raises the retryable
`InvoiceChangedDuringGeneration` before any detach or delete. This protects
later snapshot-based totals as well as replacement membership. The caller owns
the invoice lock; all legitimate line writers serialize on it, and every new
line receives its database auto-increment id. No current writer reassigns a line
id or reparents an existing line to another invoice.

Normal expense claiming creates a new `Expense` line rather than linking an
expense to a pre-existing generated line. A concurrent expense rebuild therefore
changes that verified line set and is refused, preserving its claim without
acquiring expense locks ahead of time. Legacy claims to generated lines have no
current writer. Credit cleanup, whose production callers all compose a new
header or a reset-verified draft, also deletes only its exact credit-line ids:
an empty range DELETE was enough to scan and lock another draft's lines.


### Stripe credential generations (#753)

Autopay health takes only the workspace row under an exclusive registered lock:
its current nonsecret generation must equal the local/source row identities that
were captured alongside the actual request key. No ordinary credential lookup is
used to approve a health write, so a REPEATABLE READ snapshot cannot approve A
after B reconnects. Health and its once-per-breakage activity commit together;
the external Stripe request and actual payment recording are outside that short
transaction.

Connection reuse takes a current locking read of the effective source, target
and target's borrowers together, ordered by connection id, before retiring or
inserting anything (#757). Reciprocal requests therefore rank the same rows
together rather than locking their different chosen sources first. It revalidates
the selected source after waiting and retires the target it locked, rather than
one from an ordinary-read snapshot. Source revocation still serializes on that
source and takes a current locking read of
its dependents on `(reuses_connection_id, id)`. These credential locks precede the
workspace-generation writes. The new `WorkspacePaymentConnection` registry entry
therefore sits before `Workspace`; existing billing locks retain their relative order.
The source lock prevents reuse from appearing after a completed revocation
cascade, and the current dependent read includes a borrower committed after the
revoker's ordinary snapshot. Each dependent's generation is invalidated in the
same transaction as revocation, including source reconnects and same-second
replacements. The MariaDB two-session controls in
`StripeCredentialGenerationSnapshotTest` exercise those current-read boundaries.
`ReciprocalPaymentReuseConcurrencyTest` pauses at the actual SQL lock boundary
and observes an InnoDB lock wait in a second process, in both start orders. One
request completes and the other sees its selected source revoked and returns the
ordinary domain refusal; neither leaks a deadlock or lock-timeout exception.

The refusal marker also records the effective generation, including a keyed
nonsecret environment-key version for the legacy path. Reads compare that
identity before showing a warning or applying backoff, so replacing an already
refused environment key immediately admits the replacement. Timestamp-only
markers created before this migration have no recoverable key identity;
they retain their previous conservative backoff until expiry or a fresh answer.
This compatibility fallback applies to every retained pre-upgrade marker,
including owned/reused connections: the original race could write old A's
refusal after B saved, so the current row cannot prove the historical key.
Migration backfills only the current connection fence, never the refusal owner;
concurrent new health writes retain their actual request attribution. No secret
is read by migration.

### Eligibility commit order (#752)

`BillingEligibilityOrder` reserves anonymous IDs without foreign-key parents
while the domain transaction runs. At its physical outer commit, it publishes
its actual event rows in sorted workspace/company order, acquiring company
foreign-key shares before any counter fence. It then locks preseeded eligibility
counters in that same order. Only own event/counter updates and own anonymous
reservation cleanup follow; no business or foreign-key parent lock follows a
counter. This orders commits rather than ID allocation, including a lower-ID
transaction that commits later. Nested/savepoint events remain provisional to
the registering connection until the actual outer commit. The six physical
MariaDB cases exercise reversed commit orders, approval versus issue and actual
time creation versus issue.
