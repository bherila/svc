# Client Management — Billing and Invoicing

This page introduces the billing model and points to its implementations and
focused references. It does not define a second inventory of routes, enums or
screen controls. See [setup](setup.md) for workspace access.

## Related billing topics

- [Cadence billing and regeneration](cadence-billing.md): period placement,
  cycle reconciliation, regeneration and interim overage.
- [Milestone billing](milestone-billing.md): fixed-price task charges.
- [Payments](payments.md) and [Stripe billing](stripe-billing.md): payment records
  and the processor integration.
- [Deferred billing](deferred-billing.md): allocation of deferred work.
- [Overpayment credits](overpayment-credits.md): carrying excess payments forward.
- [Billing CLI](cli.md): inspection, generation rehearsal and audits.
- [Concurrency](concurrency.md): transaction and lock-order constraints.

## Core Concepts

### Prior-Period Billing Model

A cadence-period invoice reconciles work from a service period and can charge
for the following retainer cycle. For example, a monthly February retainer
invoice can reconcile January work. The stored invoice columns are
`service_period_start` / `service_period_end` for work and `cycle_start` /
`cycle_end` for the cycle. These dates are different from `issue_date` and
`due_date`; see [Invoice Period](cadence-billing.md#invoice-period).

[ClientInvoicingService](../../app/Services/Billing/ClientInvoicingService.php)
composes the agreement invoice and its allocation plan.
[BillingScheduleService](../../app/Services/Billing/BillingScheduleService.php)
provides the due-schedule generation path. The existence of an engine method
such as `generateAllInvoices()` does not imply a corresponding browser action;
consult [the billing routes](../../routes/billing.php) for request entry points.

### Billing Cadence and Cycle Fields

[BillingCadence](../../app/Support/Billing/BillingCadence.php) owns cadence values,
month counts and calendar boundaries.
[BillingCycleResolver](../../app/Services/Billing/BillingCycleResolver.php)
places an agreement within those cycles, including its start, end and first-cycle
proration. Do not infer cycle anchoring from a cadence label alone.

[InvoiceKind](../../app/Support/Billing/InvoiceKind.php) owns invoice kinds.
[ServicePeriodRequirement](../../app/Support/Billing/ServicePeriodRequirement.php)
combines kind and schedule ownership to decide whether issuance requires a
complete service period. This includes handling legacy null and unsupported
kind values; it is not just a list of enum cases.

### Opening Retainer Cycles

Monthly cycles use calendar months. A mid-month opening month follows
`first_cycle_proration`: `prorate_hours` prorates the opening hours and fee,
while `full_period` grants and charges the whole opening month. The legacy
`align_next_cycle` value uses the existing monthly proration path.

Quarterly, semi-annual and annual cycles start on the agreement's own start
date under every first-cycle setting. Those dates do not determine whether
the agreement sells calendar-month grants or a pool for the whole period:

- **Monthly accrual:** when `period_retainer_minutes` and
  `period_retainer_amount` are absent, the monthly ledger remains authoritative.
  `first_cycle_proration` still governs its opening calendar-month grant, and
  the cadence invoice aggregates the calendar-month rows assigned to it.
  A quarterly agreement starting on 16 January with 10 hours and $300 per
  calendar month has an opening invoice of 35.161 hours (displayed as 35:10)
  and $1,054.83 under `prorate_hours` or `align_next_cycle`: the January grant
  of 16/31 of a month, rounded by the monthly calculation, plus February,
  March and April's grants. Under `full_period`, January's grant is whole,
  so the opening invoice is 40 hours and $1,200. The following invoice is
  30 hours and $900. Capacity still accrues and expires by calendar month;
  billing quarterly does not make unused January capacity available in a
  later month unless the agreement's rollover terms allow it.
- **Native period terms:** a period override states what one whole cycle
  includes. For 30 hours and $900 per quarter, the opening and following
  cycles each sell 30 hours and $900 under all three settings. These hours
  form one cycle pool. Longer-cadence service packages write native period
  terms; standalone agreements can carry those overrides too.

Both examples have the same opening dates, 16 January through 15 April,
followed by 16 April through 15 July. The larger opening invoice under monthly
accrual is a grouping of calendar-month entitlements, not an extra dated
alignment period. `align_next_cycle` does not realign a longer cadence to a
calendar-quarter boundary. No agreement is converted between the two retainer
models, and monthly accrual and rollover arithmetic remain unchanged.

An agreement end can shorten its final cycle. Native period terms prorate
that cycle, while monthly terms retain their calendar-month coverage rules.
An interim ledger read does not shorten the native period pool the client
bought.

### Rollover Hours

[RolloverCalculator](../../app/Services/Billing/RolloverCalculator.php) maintains
chronological monthly balances. `rollover_months = 0` expires unused capacity at
the end of its earning month. A value of `1` lets January capacity be spent in
February; `2` also allows March. Expiry uses elapsed calendar months, including
months with no remaining balance.

Cadence grouping does not replace this monthly calculation.
[InvoiceLedgerBuilder](../../app/Services/Billing/InvoiceLedgerBuilder.php)
builds the ledger, while
[BilledOverageLedger](../../app/Services/Billing/BilledOverageLedger.php) places
already-charged overage in the month it settled. A charged nonzero overage with
no service-period end cannot be placed and refuses chronological pricing,
rather than disappearing from the calculation.

#### Opening Rollover

`client_agreements.initial_rollover_minutes` stores opening capacity;
[ClientAgreement](../../app/Models/ClientAgreement.php) exposes it to the engine
in hours. `InvoiceLedgerBuilder::withOpeningRollover()` grants it in the month
before the recorded agreement start, subject to the agreement's ordinary
rollover expiry. The period-retainer ledger path returns before that grant.

### Minimum Availability Rule (Catch-up Billing)

The threshold is configurable through
`client_agreements.catch_up_threshold_minutes`; it is not always one hour.
`ClientAgreement::getCatchUpThresholdHoursAttribute()` defaults an unset value
to one hour capped at the period retainer's hours. Generation stops maintaining
a future availability buffer after termination.

The monthly catch-up path in `ClientInvoicingService` combines the allocation
plan's uncovered work with the buffer needed for the remaining capacity. The
retainer being sold is lent to the reconciled month's overflow only net of debt
that month could not absorb (`opening.remainingNegativeBalance`), because the
ledger spends the next retainer on that older debt first; lending all of it
let the lines claim hours the invoice's own opening balance recorded as owed
(`CarriedDeficitCapacityTest`). It is lent only when it is another month: a work period ending
inside its month (a correction range, a final period cut short by termination)
derives "the month after" as the same month, and lending it again let one pool
absorb the same overflow twice (`NextRetainerLending`, `CorrectionPoolDrawTest`). Catch-up bills ordinary (non-deferred) time; approved expenses are billed at cost on the same invoice by `ExpenseInvoiceAllocations`; and deferred work never reaches a catch-up charge, directly or by leaving the next month short (`CatchUpBillsOrdinaryWorkAndExpensesTest`). For a
synthetic example with a one-hour threshold, an opening net capacity of minus
six hours needs seven catch-up hours to reach that threshold. The agreement's
actual terms and the charged-overage ledger determine the real calculation.

That ledger books every month's work from the time entries but reads catch-up
hours only from charged invoices. An earlier invoice that is still a draft -
last month's, or an earlier correction's in the same month - therefore has its
work counted and its catch-up missed, and the next invoice would open on the
debt that draft already bills and charge it again once both are issued. So
generation overlays each earlier cadence draft's `hours_billed_at_rate` on the
ledger in that draft's own work month, as though it were issued, exactly as it
overlays the invoice's own catch-up. A draft counts when its service period
ends on or before the end of the range being generated, which is the window the
billed-overage ledger uses once it is issued, so a draft never counts a later
one; invoices ending on the same day are ordered by id. The guards below use
that same order, so a period widened backwards by a backdated line does not
hide a dependency and two same-day drafts cannot each wait for the other; a
void or
deleted draft charged nothing and is not counted, and a draft whose
`hours_billed_at_rate` is unknown (null) beside an additional-hours line is
refused rather than read as zero.

The later invoice then relies on a charge nobody has made yet, so
`DraftCatchUpDependencies` makes the lifecycle keep the order. A cadence invoice
cannot be issued while an earlier cadence draft of its agreement still bills
catch-up. That draft cannot be discarded or voided while a later live invoice of
the agreement exists: discard the later one first, then regenerate it. Both
guards cover every cadence, not only monthly, because an agreement's cadence can
change after its monthly drafts exist. Discarding and voiding take the agreement
lock that generation holds while it reads the overlay, and read later invoices
with a locking read, so neither can pass under a generation in progress.

Order alone does not say which figure the later invoice relied on, so monthly
generation also records it. `client_invoices.catch_up_basis` holds every earlier
charge the invoice was sized against - each charged invoice of the agreement in
the billed-overage ledger's window and each draft the overlay counted - by
invoice, with its `hours_billed_at_rate` and the date the ledger was measured
through (`CatchUpBasis`). Two guards read it:

- **Issuing** measures the same window again under the agreement lock that
  generation holds, reading those rows with locks so that a stale snapshot
  cannot pass, and refuses when any charge has moved
  since: an earlier draft regenerated to a different figure, an earlier invoice
  created after this one, or one voided. The refusal names the invoice that
  moved and asks for this one to be regenerated, which re-sizes it against the
  debt actually left. Regenerating the earlier draft is itself allowed - a time
  entry change does it automatically - because the later draft cannot be issued
  until it is rebuilt to match (`generateAllInvoices` rebuilds them in order).
- **Voiding an issued invoice** is refused while a live later invoice - draft or
  issued - recorded its charge: voided, the debt it paid would be billed by
  neither. Void or discard the later invoice first; once it has taken payment
  it cannot be voided, and neither can this one while it stands. An invoice whose wording or
  operator-authored lines are wrong can instead be corrected in place
  ([Correction boundary](invoice-delivery.md#correction-boundary)), which keeps
  its charge. Voiding takes the agreement lock generation holds for every
  invoice with an agreement, not only cadence ones, since the ledger reads
  every kind.

### Reopen and reissue

A cadence draft snapshots its time application when it is generated, and issue
re-measures priced charges but not the $0 retainer-application lines, so time
approved after generation can leave an issued invoice with correct totals and
stale application lines. `InvoiceLifecycleService::reopen()` (#594) is the
remedy that keeps the invoice number, where void and regenerate does not and is
refused once a later invoice was sized against the charge.

- **Reopen** applies void's guards (nothing paid, no pending or unreadable
  payment, no delivery in flight), releases the allocations under the agreement
  lock exactly as void does, returns the invoice to a draft with `reopened_at`
  and a required reason, cancels its automatic delivery as void does, and
  regenerates it with `ClientInvoicingService::regenerateDraftInvoice()` in the
  same transaction. The time returns to `approved` and the regenerated draft
  consumes it again.
- It is **refused** for an invoice Square collects (unlink it first), one
  corrected in place, a billing schedule's invoice, a kind that cannot be
  regenerated, and a regeneration that would change the catch-up charge a later
  charged invoice recorded (`DraftCatchUpDependencies::assertChargeUnchanged()`).
  A deferred buy-down settlement is unwound during reopen: its reserved entries
  return to the shelf, its settlement and discount lines are removed, the hours
  statement is refreshed, and `invoice.deferred_buydown_unwound` records the
  entry count and net amount. The same charge check runs again at the reissue,
  because the reopened invoice is an ordinary draft that time edits can
  regenerate before it is issued.
- **Reissue** is the ordinary `issue()`. The document revision advances,
  `reissued_at` is set, the delivery, email, subject and PDF say it was
  reissued under the same number, and the client history reads
  `invoice.issued` -> `invoice.reopened` -> `invoice.reissued`
  (`ReopenAndReissueInvoiceTest`). The invoice screen offers Reopen beside Void
  on an issued cadence invoice and the ordinary Issue once it is a draft again.

Invoices generated before the column existed, and every kind the monthly
generator does not write (the non-monthly path, which does not read the
billed-overage ledger, clears it), record none: they issue and void exactly as
they did before, under the ordering guards alone. A basis that cannot be read
is refused at issue (regenerate the draft) and read as recording nothing at
void (`EarlierDraftCatchUpTest`, `CatchUpBasisTest`).

What remains accepted rather than fixed (see the concurrency guidance in
`AGENTS.md`):

- **An earlier draft whose charge moves after a later invoice is issued.**
  The issue guard refuses a later invoice while an earlier draft still bills
  catch-up, so this needs an earlier draft that billed nothing when the later
  one was issued and is then regenerated to bill something - a late time entry
  in an already-invoiced month, the staleness the ledger has always had for
  work changed after a later invoice. Nothing re-checks issued invoices, and
  guarding it would mean refusing to issue or regenerate the earlier month
  while any later invoice is issued. Worth building if late time on invoiced
  months becomes routine rather than exceptional.

### Late work

Each period's generator selects its own dates, so an hour that arrives after the
invoice for its own period was charged would otherwise never be billed. Generation
rolls it forward by how it is priced:

- **Priced alone** (a flat-hourly subcontractor hour, or any hour on an agreement
  with no retainer): it goes on the next draft, at its own date.
- **Drawing on a retainer:** it becomes deferred work, as an hour answered late
  does, and draws on later free capacity, is settled by a buy-down, or is collected
  at termination. It cannot go on the next draft as ordinary work, because the
  ledger reads work by its date and would count it in its own month as well.
  With no capacity free it waits in the backlog and adds no overage to the draft.

On a project divided between a company-wide agreement and the project's own
([cadence billing](cadence-billing.md)), any unbilled hour in a period its
agreement has charged is late, whenever it was logged. Work there changes hands
without being logged again, when the project's agreement is ended in the past or
the invoice that held the hour is voided, and no other period would bill it.

An hour that becomes billable after a period's draft was generated and before it is
issued is not on that invoice either (#824). The issue does not refuse the draft:
its own charges are still right. It records each such hour as eligible after itself,
so the hour rolls forward by the same rules. A later draft written after the hour was
logged is refused until it is regenerated; one written before it issues without it, and
the draft after that takes it. When the agreement ends within the draft's period there
is no later draft, so the issue is refused while any unbilled hour that arrived since
the draft was priced is left, one dated in an earlier period included, and regenerating
the draft takes it. An hour with no recorded
eligibility event (an imported one) is left alone. See
[WorkLeftOffAtIssue](../../app/Services/Billing/WorkLeftOffAtIssue.php).

An hour on a hand-made or interim invoice is on no period's invoice, and its period may
be issued without it. When that invoice is discarded or voided, or an edit takes the
hour off it, the hour is recorded as eligible from then
(`InvoiceKind::releasesTimeAsNewWork()`): a period not yet issued bills it as its own,
and one already issued makes it late. Time a cadence invoice gives up keeps its place,
because its period is there to be generated again.

Hours missed before these rules are never billed by themselves, because they may have
been billed by hand. `billing_audit.stale_and_missing.time_left_off_invoices` lists
them as `missed_at_issue`, and unapproving and approving one rolls it forward by the
rules above: onto the next draft if priced alone, into the deferred backlog if it draws
on a retainer. An agreement that has ended may write no further draft, so an hour that
arrives after its last invoice has nothing to roll onto: the same audit lists it as
`agreement_ended` once the end has passed and no open draft of the agreement reaches
its day. Invoice it from selected time. See
[TimeLeftOffInvoicesAudit](../../app/Services/Billing/TimeLeftOffInvoicesAudit.php).

New work and approvals are ordered against the first issue by per-company commit
sequence, including operations in the same stored second. Entry creation,
approval, system release and changes to its eligibility record explicit events;
wording edits and unchanged eligibility do not. An already allocated entry is
still excluded, and reissuing an invoice preserves its first issue boundary.
Existing rows without ordering evidence retain the strict timestamp rule: equal
legacy timestamps are ambiguous and require an explicit operator correction,
not automatic rebilling. [Eligibility ordering](eligibility-ordering.md) records
the transaction boundary, supported writers and rollback behavior.

Only a charged cadence invoice of the same agreement makes a row late. A period
that is drafted or voided still bills its own work. An issued invoice with no
linked time still closes its period: work logged afterwards rolls forward by
the same rules. Imported invoices are excluded by their recorded provenance in
`external_import_items`, scoped through the import run's workspace, rather than
by the absence of time links. Ordinary late work stays
inside the agreement's handovers (`LateWork::withinSegment()`, #699): an
outgoing final invoice spans its whole cycle past the successor's start, and a
successor's opening invoice is dated over its predecessor's last period, but a
late hour on the other agreement's days is that agreement's - it is neither put
on this draft nor deferred into this pool. Flat-hourly time is not handed over. A disputed row stays held until
its answer decides how it waits. Late ordinary work needs a later draft to land
on. Deferred work after termination remains available for an explicit buy-down,
even when no later retainer period remains. See
[LateWork](../../app/Services/Billing/LateWork.php).

## Invoice Line Items

The persisted column is `client_invoice_lines.type`.
[InvoiceLineType](../../app/Support/Billing/InvoiceLineType.php) defines its known
values and the subsets used for regeneration and work-period dating. These
subsets differ: for example, a recurring charge billed in advance should not
extend the period of work being reconciled.

[InvoiceLineComposer](../../app/Services/Billing/InvoiceLineComposer.php) and
[ClientInvoicingService](../../app/Services/Billing/ClientInvoicingService.php)
compose lines; [AllocationService](../../app/Services/Billing/AllocationService.php)
records the time-entry allocation. Invoice lines may summarize hours, so an
invoice's total hours alone is not evidence that a particular entry is linked.

**Types a manual line may not carry (#349).** The operator invoice form, the
agent invoice API and billing-schedule templates all refuse the system-only
types (`InvoiceLineType::systemOnlyValues()`), and so does
`InvoiceLifecycleService::createLines()` behind them:
- `credit`: issuing spends the overpayment credit pool by it.
- `expense`: the expense-claim code's. Bill a hand-typed charge as an
  `adjustment`, or record the expense so its claim bills it.
- `retainer`, `prior_month_retainer`, `prior_month_billable`,
  `additional_hours`: the generator's wording, which the cycle-sold, capacity
  and overage code reads back.
- the carried-deferred types.

A generated draft is regenerated, not edited. The agent update replaces every
line, and a generated line's time links with it, so it accepts only an
ad-hoc draft, as adding time already did. `SystemOnlyLineTypesTest` covers
each door.

### Subcontractor billing

Time entries identify the person through `user_id` and the billed client through
`client_company_id`. Subcontractor billing uses `subcontractor_billing_mode` and
the `subcontractor_cost_amount`, `subcontractor_cost_currency` and
`subcontractor_cost_metadata` snapshots. There is no
`client_subcontractors` table. Inspect the scopes on
[ClientTimeEntry](../../app/Models/ClientTimeEntry.php) and the allocation/composer
paths for the distinction between retainer, flat-hourly and direct billing.
See [the overview](overview.md) for the surrounding access model.

## Invoice Balance Fields

Monetary invoice fields such as `total_amount`, `paid_amount` and
`balance_amount` are integer minor-unit amounts. Retainer balances such as
`unused_hours_balance`, `negative_hours_balance`, `starting_unused_hours` and
`starting_negative_hours` are hour quantities. The generation paths write these
snapshots; they are not interchangeable with a payment balance. Both generation
paths measure them, and the monthly path `rollover_hours_used` too, from the
same ledger as the hours statement, re-run after the draft's own deferred work
is applied: measured before it, they read the pool that work drew on as still
unused (`StoredBalanceAfterDeferredWorkTest`, #353). On the monthly path that
ledger also settles deferred work billed at the rate on termination, as the
statement does, so a termination invoice no longer stores that work as debt.

### Server serialization and invoice pages

The operator invoice page is rendered by
[ClientDirectoryController](../../app/Http/Controllers/ClientDirectoryController.php)
as `clients/invoice`; the portal invoice page is rendered by
[ClientPortalController](../../app/Http/Controllers/ClientPortalController.php)
as `portal/invoice`. Both use Inertia props with page-specific payloads.
The portal payload is narrower than the operator's and should not be inferred
from it. The controllers construct the props for their respective React pages.

[InvoiceLineDetail](../../app/Support/Billing/InvoiceLineDetail.php) supplies the
line itemization with operator and client visibility modes (see
[the invoice document](#appendix-and-client-wording)). Inspect those
payloads and their React pages when changing invoice display fields.

## The invoice document

`InvoiceDocumentService` renders the invoice PDF for both audiences - the
client's copy (portal, client email) and the administrator's review copy
snapshotted at issue - from `resources/views/invoices/show.blade.php`.

- **US Letter, 8.5 x 11 in.** The renderer is given the page box in points
  (`InvoiceDocumentService::US_LETTER_POINTS`, 612 x 792) and the template
  states `@page { size: 8.5in 11in }`, so neither depends on a paper-name
  table. `InvoiceHoursStatementTest::test_every_page_of_both_copies_is_us_letter`
  reads every page's MediaBox back from generated PDFs of both audiences.
- **Pages.** Page 1 is the invoice. A cadence invoice's hours statement starts
  a page of its own, and the appendix of time entries another; both continue
  onto as many pages as they need. A running header (invoice number, client,
  and on the administrator copy a note that it includes internal descriptions)
  and a footer with "Page N of M" repeat on every page, and a table that
  crosses a page repeats its header row.

### Hours statement

A cadence invoice carries an `InvoiceHoursStatement`: the opening pool of the
work period it reconciles (retainer hours, rollover in, deficit carried in,
hours that expired at its start), the ordinary work and how it was placed
(the period's own pool, the retainer being sold, the hourly rate), flat-hourly
subcontractor hours billed separately at their own rate (on their own row, never
counted against the pool), deferred
work applied and re-carried deferred work settled, catch-up billed with the
minimum-availability hours shown as their own row, what carries forward
(unused hours rolling in or expiring, hours still owed, the deferred backlog
still waiting, re-carried hours still to settle), and the closing position of
the period the invoice sells.

A correction range inside a cycle an earlier invoice already sold neither opens
nor closes that period, so its statement has its own shape: the pool position
for that period (naming the invoice that sold it, with a note that this one
does not sell it again), the work this correction reconciles against it,
catch-up billed, what remains in the pool afterwards (`poolRemainingHours`,
from the same ledger), and any deferred work still waiting. When earlier work
in the month - an earlier correction's - already drew on the pool, the pool
opens where that left it (`availableBeforeHours`, with a row saying how much was
already drawn), so available less this correction's draw is what remains. The
allocator offers the correction exactly that pool, so overflow a later
correction causes is billed on it rather than surfacing as debt on the next
month's invoice (`CorrectionPoolDrawTest`). An earlier correction in the month
that is still a draft counts too: its catch-up is overlaid on the ledger as
though issued, as any earlier draft's is (see the minimum availability rule
above), since the billed-overage ledger reads only charged invoices and would
otherwise leave the later correction to bill the same debt again. A range
that runs to a mid-month termination date bills no minimum availability, since
it sells no later month whose work could use it. The work draws on
that pool once; a correction snapshotted before that was so shows its second
draw as the separate line it was. There is no
opening/closing pair. `poolRemainingHours` and `availableBeforeHours` are
stored only for corrections, so
ordinary statements keep exactly their stored shape
(`InvoiceHoursStatementSnapshotTest`); a correction snapshotted before they
existed prints without the remaining figure and opens at the month's opening.
`InvoiceHoursStatementRows` lays it out; its
two net lines are arithmetic over the rows printed above them.

**It comes from the computation that wrote the lines.** Both cadence
generators build it inside the generating transaction, after every hour-bearing
line is composed: the allocation plan they billed from, and the same capacity
ledger re-run now that the draft's deferred work is linked, with the draft's
own catch-up overlaid exactly as the catch-up path overlays it. Deferred
figures are read back from the draft's own lines.

**It is a snapshot, not a rendering.** It is stored as JSON in
`client_invoices.hours_statement` and printed from there. The generators never
touch an issued invoice, so the statement freezes with the lines it explains;
recomputing it when the PDF is requested would let a later ledger change - late
time for a closed month, a correction, an agreement edit - silently rewrite an
invoice a client already holds (`InvoiceHoursStatementTest::test_an_issued_invoices_statement_does_not_move_when_the_ledger_does`).
Invoices generated before the column existed, ad-hoc and interim invoices carry
none and print without one; nothing backfills them from today's ledger.
A generated draft's lines are never replaced by hand: `invoices.update_draft`
accepts only an ad-hoc draft (the agent invoice payload reports it as
`editable`), so a statement always describes the lines it was measured with.
Should a hand edit ever replace a draft's lines, `updateDraft` still withdraws
the statement rather than keep one describing lines the draft no longer has.

### Appendix and client wording

The appendix lists every time entry on each line, with a per-line total, so it
adds up to the hours the lines and the statement report.
[InvoiceLineDetail](../../app/Support/Billing/InvoiceLineDetail.php) decides the
wording per audience. The administrator copy prints the internal description,
as it always has. The client copy never does: an entry visible to the client
with a `client_visible_description` prints that text, and every other entry
prints the neutral label `Professional services` (`InvoiceLineDetail::CLIENT_GENERIC_LABEL`).
Such entries used to be left out of the client's appendix entirely; they are
billed work, and an appendix that silently dropped them totalled fewer hours
than the line above it.

Line descriptions are stored on the invoice line and printed as they are. A
line the ad-hoc path builds from one time entry (`InvoiceFromTimeService`,
when it is created and whenever the draft is rebuilt) takes its description
from the same client wording rule, `InvoiceLineDetail::clientWording()`: the
entry's `client_visible_description` when it is visible to the client and has
one, and `Professional services` otherwise - never the internal description,
which a document sent to the client must not carry. The wording belongs to the
entry: time-linked lines are derived and every rebuild writes them again, so
different wording is written as the entry's client description. The operator's
screens keep the internal notes in the line's appendix. A draft built before
this rule that still prints an entry's internal note has those lines rewritten
to the client wording when it is issued, exactly as a rebuild would write them.

## Billing Validation and Automation

[InvoiceLifecycleService](../../app/Services/Billing/InvoiceLifecycleService.php)
controls draft issuance, voiding and payment-related state. Its issuance guard
refuses a required but incomplete service period before turning a draft into a
charge. Generating a correctly dated interim beside an incomplete draft remains
allowed: the incomplete draft has charged nobody, but it must not later issue
as a second charge.

[TimeEntryMutationService](../../app/Services/AgentApi/TimeEntryMutationService.php)
handles updates and deletion, delegating draft rebuilding to
[DraftInvoiceTimeRegenerator](../../app/Services/Billing/DraftInvoiceTimeRegenerator.php).
The mutation guards distinguish the linked invoice from other invoices covering
the proposed work date. See
[Draft Invoice Regeneration](cadence-billing.md#draft-invoice-regeneration) for
the related billing workflow; do not reduce the guards to a two-status UI list.

## Recurring Items

Recurring charges are stored in `client_agreement_recurring_items` and billed by
[RecurringItemBiller](../../app/Services/Billing/RecurringItemBiller.php). Consult
that service for incidence dates. There are no dedicated recurring-item CRUD
routes in the current route files; the predecessor's `/api/client/mgmt/...`
endpoints are not the SVC route contract.

An item with no anchor of its own, recurring, on a quarterly, semi-annual or
annual agreement is placed on the agreement's billing periods
(`RecurringItemBiller::followsBillingCycles()`): the periods are
`BillingCycleResolver`'s, anchored on the agreement's start, so the item is
charged on the same grid as the retainer it sits beside.

- **On the agreement's cadence** (#685): once per billing period, on the day
  the period starts.
- **Recurring items on another cadence** (#695): once per period of the item's
  own cadence, laid on the agreement's periods.
  - A shorter cadence - a monthly item in a quarterly, semi-annual or annual
    agreement, a quarterly one in an annual agreement - divides each billing
    period from its first day, by the item's months, never past a month's end.
    A quarterly agreement started on 9 January charges a monthly item on
    9 January, 9 February and 9 March, then 9 April, 9 May and 9 June; one
    started on 31 January charges 31 January, 28 February and 31 March, then
    1 May, 1 June and 1 July, the grid's next period starting on 1 May.
  - A longer cadence - an annual licence in a quarterly agreement - groups
    whole billing periods, counted from the period the item starts in, and
    charges on the first day of each group: from 9 January, on 9 January of
    each year.
  - In the period the item starts inside, the charge falls on the item's start
    instead, as for an item on the agreement's cadence.

  The rule keeps every charge inside the billing period it is invoiced with,
  charges each period the same number of times, and charges the item exactly
  once per period of its own cadence. The alternative - calendar months, with
  the first prorated or dropped - was rejected: it puts charges on days the
  agreement's periods do not, a proration the engine does not do anywhere
  else for an item (items are never prorated; `first_cycle_proration` applies
  to the retainer), and a dropped first month leaves the start unbilled.
- **Unchanged**: an agreement started on the 1st, with its items started with
  it, is charged on the same dates as before, and so is every monthly
  agreement. An item on a monthly agreement, a one-time item, and an item
  carrying an anchor - a move's successor (`ContinuedRecurrence`) or a day set
  by hand - is placed by its anchor day and month (unset, the 1st and its start
  month), with a first charge on its start date when the anchor has passed.

The anchor rule put an extra charge inside the item's first period of its own
cadence whenever a longer agreement started on any day but the 1st: a
quarterly item from 9 January on 9 January and 1 April, a monthly one on
9 January, 1 February, 1 March and 1 April, an annual one on 9 January and
again on 1 January. `svc:billing:audit-first-cycle-charges` lists the
agreements whose invoices hold one, reading each item's first group of its own
cadence from the period the item starts in, so an item added later is covered
(docs/service-packages.md). Invoices,
the sign-up estimate (`SignupCharges`), the revenue projection and the
portal's next-invoice estimate all read the rule through `RecurringItemBiller`.

## Agreement Transitions

There is no `AgreementTransitionService` or matching transition endpoint in the
current application. Agreement actions are declared in
[routes/engagement.php](../../routes/engagement.php); the engine's treatment of
terminated and successor agreements is implemented in
[ClientInvoicingService](../../app/Services/Billing/ClientInvoicingService.php).
A rule used during calculation does not by itself expose a workflow for changing
an existing agreement's terms.

### Who bills work around a handover

When a successor agreement for the same project scope starts, ordinary work
(consultant and retainer-mode time) dated from its start is the successor's, at
its terms; work before it is the outgoing agreement's. The outgoing agreement's
final reconciliation still spans its whole natural cycle, but selects no
ordinary work from the successor's start, and the successor selects none from
before its own (`DeferredBacklogReader::handedOverAfter()` and `tookOverOn()`,
applied in `ClientInvoicingService::unbilledEntriesBetween()`). The overlapping
invoice guard compares the two agreements' invoices by the days each can bill,
so the successor's first period is not refused by the outgoing final invoice.

That holds at a period close too (#699). Each cadence invoice reconciles one
work period and sells the next cycle in advance, so a successor starting on
1 October dates its first invoice over September - the outgoing agreement's
last work period - to sell October, or Q4 on a quarterly agreement. That
opening period bills no ordinary work, only the successor's first cycle, so
the guard does not hold it against the outgoing final invoice; measured by its
dates, the successor's first cycle was never sold. Any other period lying
wholly before an agreement took over still refuses on its dates.

The outgoing agreement's drafts for work periods after its handover - written
while it was open and emptied by the next walk after a backdated termination -
do not block the successor either. The guard sets aside another agreement's
invoice dated wholly after that agreement's handover only when it carries no
line and totals zero; one that charges anything there is history nobody can
explain and still refuses. Such a draft is left in place rather than voided:
a discard would waive its cycle for good, and if the history is corrected - the
successor's start moved, say - the draft is regenerated and bills what is then
the outgoing agreement's again. An operator may still discard it.

The outgoing agreement's last work is billed by its **closing period**, the
cycle after the one it ends in (`BillingCycleResolver::closingCycle()`), whether
or not there is a successor. `CadencePeriodGuard` accepts every period through that
one, whatever ended the agreement, and none after it; a paused agreement drafts
nothing. `UncoveredCadencePeriods` finds the closing period while it is the current
one and `ClosingWork` finds something for it to bill, so the stale-and-missing audit
lists it and the scheduled cadence drafts write it, unless the agreement has an
active billing schedule: that command always leaves such an agreement alone, so an
owner drafts its closing period. It is only ever a draft: a
package that issues its own invoices leaves it to an owner
(`PackageRecurringInvoices::issuesFor()`). Pinned by `ClosingPeriodDraftTest`.

A termination with no successor hands nothing over: work logged after it still
bills on the outgoing agreement's post-termination invoices, monthly and
non-monthly alike (#689). Such a draft never sells a retainer, and a cycle
with nothing to bill gets none; where there is work, it is an ordinary draft
on the client's Invoices tab for an owner to review and issue
(`SuccessorFirstCycleTest`). Retainer capacity and automatic termination
collection stop at the agreement's end. Deferred work dated after that end
remains on the visible backlog and may be settled by an explicit buy-down at
the agreement's hourly rate (or its flat-hourly snapshot). This applies to
already-stranded work and later deferrals alike; no migration is required.
The operator previews and creates a settlement draft, then issues it normally.
No issued final invoice is rewritten and no new retainer capacity is sold.
If a successor for the same project scope begins, the outgoing agreement's
settlement backlog stops the day before that handover; later work belongs to
the successor. This is the settlement decision for #703's termination case;
quarterly first-cycle proration is a separate question.

A draft generated before the successor was added, or before a backdated
termination made room for it, still carries what it selected then. Issue
refuses it (`work_outside_agreement_segment`, 422) until it is regenerated.
Flat-hourly and direct time is priced at its own terms and is not handed over.
Pinned by `AgreementSegmentBoundaryTest` and the handover histories in
`BillingHistoryInvariantTest`.

The same holds for what a draft sells. One written while the agreement was
open sells the next cycle's retainer, and its item incidences, in advance; a
termination dated before that cycle, backdated or not, leaves it selling past
the end (#670). Generation walks every cadence, with or without a successor,
to the horizon it would reach if the agreement had none, and regenerates such
a draft so it sells nothing after the end; a cycle past a successor's cap with
no invoice is not opened. A termination now regenerates every one of its
agreement's drafts itself, in the request, once the end has committed
(`ClientInvoicingService::regenerateAgreementDrafts()`, under the generators'
own locks): the cycle the end falls in is prorated, the final reconciliation
collects the deferred work, and no draft sells past the end (#699). A rebuild
that is refused is reported and left. Until it is regenerated, issue refuses a
draft selling a retainer cycle or an item incidence dated after its
agreement's `ends_on`. Pinned by
`BillingHistoryInvariantTest::test_a_termination_after_its_drafts_refreshes_every_draft_past_the_end`.

## Payment Handling

See [Payments](payments.md), [Stripe billing](stripe-billing.md), and
[Overpayment credits](overpayment-credits.md). The current request entry points
are in [routes/billing.php](../../routes/billing.php), with agent invoice writes
separately controlled as documented in [MCP](../mcp.md).
