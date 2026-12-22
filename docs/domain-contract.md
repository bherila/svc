# Engagement, billing, and migration contract

This document fixes the shared names and invariants for the first complete SVC
workflow. It is intentionally provider-neutral and contains no production data.

## Cross-cutting invariants

- Every business row has an immutable UUID `public_id` and a direct
  `workspace_id`, even when ownership can also be reached through a parent.
- Every update and delete of a tenant-owned row names `workspace_id` in its own
  statement, not only in the read that found the row:
  `App\Models\Concerns\BelongsToWorkspace` overrides `setKeysForSaveQuery()`,
  which Eloquent would otherwise key by primary key alone. A tenant-owned pivot
  adds `ScopesPivotDeletesToWorkspace`, because `detach()` through a custom
  pivot class writes its own delete without that hook. A model may
  additionally declare `workspaceOwnershipIsImmutable()`, and the same override
  then refuses a save that changes `workspace_id`; expenses do, the Stripe event
  ledger deliberately does not.
- Nested writes verify that every supplied parent belongs to the route
  workspace. Workspace administrators can manage records; client-company
  members can only see records explicitly exposed to their company.
- Money is stored as integer minor units (`*_amount`) with an ISO 4217
  `currency` code. Durations are stored as integer `minutes`.
- Provider identifiers are opaque strings. Finance reconciliation uses an
  external UUID and never a foreign key into another application's database.
- Domain state changes run through services and are covered by tenant-isolation
  and idempotency tests.

## Engagement tables

`client_time_entries`

- workspace, client company, project, optional task, and worker user
- `worked_on`, `minutes`, `description`
- `is_billable`, `is_deferred`, optional `billing_rate_amount`, `currency`
- client visibility requires an explicit client-facing description; internal
  descriptions are never used as a client-facing fallback
- status: `draft`, `approved`, or `invoiced`
- lifecycle edges: `draft` → `approved`, `approved` → `draft`, `approved` →
  `invoiced` when its invoice is issued, and `invoiced` → `approved` when that
  invoice is voided. Withdrawing an approval is a workspace owner/admin act,
  clears the approver, the timestamp and any rate not stated explicitly, and is
  refused for time on an issued, paid, void or unrecognised invoice; time on a
  draft invoice is released and the draft rebuilt in the same transaction
- optional approval user/time and subcontractor cost metadata
- billable approval snapshots the rate/currency from the most recently effective
  active project agreement, falling back to a company-wide agreement; an
  explicit manager override is required when no applicable rate exists
- the same order decides which agreement bills a project's work on a day, so an
  hour is billed by the agreement that priced it
  ([cadence billing](client-management/cadence-billing.md))
- an agreement created from a proposal takes the proposal's hourly rate. When
  the proposal states none, billable time it covers has no price. Its page and its project's page say so to workspace
  owners and admins, with a link to the rate; the client is not told. An
  agreement that grants retainer hours, or has a rate (zero included), shows
  no notice
- time-derived invoice totals use integer `minutes * hourly_rate / 60` rounding;
  decimal hours are display metadata and never the authoritative amount
- workspace managers see workspace time; project owners/managers see team time in
  managed projects; contributors see their own assigned-project time; viewers see
  no time; clients see only approved entries explicitly shared with their company

`client_proposals` and `client_proposal_items`

- proposal belongs to a workspace/client and optionally a project
- title, summary/terms, currency, validity and lifecycle timestamps
- status: `draft`, `sent`, `accepted`, `declined`, `withdrawn`, or `expired`; a
  `sent` proposal past its valid-until day reads as `expired` before a write
  stores it
- an optional hourly rate, in minor units: what an hour of time on the work
  costs. A draft written without one starts from the client's active retainer:
  the project's own when the proposal names a project that has one, else the
  company-wide one, and only a rate in the proposal's currency. An explicit
  null states no rate. The proposal keeps what it was drafted with, whatever
  the retainer does later, and acceptance copies it to the agreement
- a decline records who declined and an optional reason
- immutable acceptance metadata records the local accepting user when present,
  plus the supplied signer name/title; it never stores an authentication secret
- items store description, decimal quantity, unit amount, cadence, and ordering

`client_agreements` and `client_agreement_recurring_items`

- agreement belongs to a workspace/client, optionally a project and source
  proposal
- status: `draft`, `active`, `paused`, `terminated`, or `expired`
- effective dates, provider-neutral agreement text, portal visibility, signer
  metadata, currency, hourly rate, retainer amount/minutes, billing cadence, and
  rollover policy
- cadence values: `one_time`, `monthly`, `quarterly`, `semi_annual`, or `annual`
- recurring items retain their own cadence, anchor month/day, effective dates,
  amount, taxability, and active state

`client_expenses`

- reimbursable expense belonging to a workspace and client company, optionally
  attributed to one of that company's projects
- `spent_on`, integer minor-unit `amount`, ISO 4217 `currency`, `description`
- status: `draft`, `approved`, or `invoiced`, with optional approval user/time
- a reimbursable expense reaches an invoice at cost: there is no markup column,
  and no generator applies one
- an expense is invoiceable only once approved; approval is a manager act and
  recurrence, when it arrives, generates occurrences that must each be approved
  rather than pre-approving them
- reads and writes go through a workspace-scoped boundary, and the company
  reference carries a composite `(workspace_id, client_company_id)` key; the
  optional project reference is exempt from that key and checked in the
  application, per [tenant foreign keys](client-management/tenant-foreign-keys.md)
- lifecycle edges: `draft` → `approved`, `approved` → `draft`, and
  `approved` → `invoiced`. Nothing leaves `invoiced`, and no status moves to
  itself
- only a draft's facts may be rewritten; an approved expense is frozen until the
  approval is withdrawn, and withdrawal clears the approver and the timestamp
  rather than keeping them as history
- an expense that has been invoiced cannot be discarded; a status the vocabulary
  does not recognise refuses every move
- the approver must be a member of the workspace: `approved_by_user_id` points at
  `users`, which is not tenant-owned, so no key can refuse a stranger
- every transition locks the row and re-reads its status under that lock, through
  the registry in [concurrency](client-management/concurrency.md)
- every update and delete carries `workspace_id` in its own statement, through
  the cross-cutting rule above rather than through anything expense-specific

## Billing tables

`client_invoices` and `client_invoice_lines`

- invoice belongs to a workspace/client and optionally an agreement
- invoice number is unique inside a workspace
- status: `draft`, `issued`, `partially_paid`, `paid`, or `void`
- issue/due/service dates, currency, subtotal/tax/total/paid/balance minor units,
  notes, and lifecycle timestamps
- issued invoices are immutable except through explicit payment, void, email,
  or correction operations; generation never silently rewrites them
- an invoice that claims a **span of time** may not be issued without stating
  both `service_period_start` and `service_period_end`. That covers
  `cadence_period`, `interim_overage`, `terminal`, a null kind (which reads as
  legacy cadence), and **any** row naming a billing schedule whatever kind it
  carries. Only an unlinked `ad_hoc` invoice bills a thing rather than a span,
  and it is the one exempt shape
- an `invoice_kind` this application does not recognise may not be issued at
  all, complete period or not. The model reads such a row as `cadence_period`
  while the raw-column cycle guard does not, so issuing one produces a cadence
  invoice invisible to the guard that stops the same retainer being sold twice
- a service period whose start follows its end may not be issued, for any kind.
  It overlaps nothing, so it leaves the collision guards entirely, and the
  unique index does not object because the reversed tuple differs from either
  valid one
- lines store type, description, quantity, unit amount, tax amount, total amount,
  and ordering
- `client_invoice_line_time_entries` explicitly associates billed time entries
  with lines and prevents one entry from being billed twice
- draft replacement and discard release removed time allocations; voiding an
  unpaid invoice restores linked `invoiced` time to `approved` and releases it
- `workspace_invoice_counters` allocates monotonic `SVC-*` numbers under a row
  lock in the same transaction that creates the invoice, while preserving the
  highest existing SVC sequence among externally imported numbers
- every project-attributed manual line belongs to the invoice client as well as
  the workspace

`client_invoice_payments`

- payment belongs to the same workspace as its invoice
- status: `pending`, `succeeded`, `failed`, `refunded`, `disputed`, or
  `canceled`. `InvoicePaymentStatus` is the whole vocabulary, and it is enforced
  at the **service** boundary rather than only the HTTP one, so no supported
  path — form request, API, console or MCP — can store another value
- amount/currency, received date, method, reference, notes, optional provider and
  provider payment identifier, and optional external finance transaction UUID
- successful non-refunded payments determine invoice paid and balance amounts,
  together with the undisputed part of a partly disputed one: `disputed_amount`
  is what a processor's dispute holds back (null: the whole payment, as for
  every dispute recorded before amounts were); transitions are idempotent. That sum is a *positive* filter, so a stored
  status outside the vocabulary is **not** silently counted as zero:
  recomputation refuses, rather than leaving money already received outstanding
  and collectible a second time. Reclassifying the row through
  `setPaymentStatus()` is the repair, and it recomputes *after* writing the
  replacement so that path stays open; a second unreadable row rolls it back

`payment_reconciliations`

- allocation belongs directly to a workspace and invoice payment
- external system slug plus external transaction UUID identify the finance-side
  record without creating a cross-database foreign key
- allocated amount and currency allow one finance transaction to cover multiple
  payments and one payment to use multiple finance transactions
- active allocations written by the finance system cannot exceed a successful
  payment amount net of refunds; a hand-recorded refund, failure or withdrawal
  enforces the same invariant
- a payment processor's refund or dispute is recorded regardless: active
  allocations are kept as written and flagged with `review_reason`
  (`processor_refund` or `processor_dispute`) and `review_flagged_at`, which the
  next finance write that fits the payment, or deactivation, clears
- deactivation preserves reconciliation history instead of deleting it

`client_billing_schedules`

- provider-neutral recurring invoice definition tied to an agreement
- cadence, anchor month/day, next run date, due-days, active state, and a JSON
  line template constrained to descriptions and numeric pricing metadata
- generation is idempotent per schedule and service period

`client_invoice_email_deliveries`

- append-only delivery attempts with recipients, subject, status, provider
  message reference, lifecycle timestamps, and a redacted error summary

`client_stripe_customers`, `client_stripe_payment_methods`, and
`client_stripe_events`

- optional adapter metadata only; no card or bank credentials
- Stripe event IDs are globally unique and processed exactly once
- webhook signature verification occurs before persistence or state changes

## Private attachments

`client_attachments` belongs directly to a workspace and identifies an allowed
record by `record_type` plus immutable `record_public_id`. It stores an opaque
object key, encrypted original filename, media type, byte count, SHA-256 digest,
uploader, and lifecycle state. Controllers use the attachment service rather
than Laravel storage directly. Upload promotion and deletion follow the
two-phase process in `file-storage-plan.md`.

## External data import

`external_import_runs`, `external_import_items`, and
`external_import_failures` form the import ledger. Source identity is the
tuple `(source_connection, source_table, source_key)`. Successful items map that
tuple to an SVC record type and public UUID. A run records source high-water
marks, redacted counts, deterministic fingerprints, mode, and completion state.

These tables are **read-only history**. The importer that wrote them has been
retired, no code writes them, and no migration may drop them — they are the only
record of which destination row came from which source row, and that mapping has
already been needed once to repair a defective import. See
[the retired external data import](external-data-import.md).

`external_import_attachment_copies` is the same contract for files: it pairs a
stored blob with the source file it was copied from, by digest and byte count,
storing no raw source path.

Should a second onboarding import ever be built, the contract it must meet is in
this file's history alongside the tooling that met it.
