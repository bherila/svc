# Tenant foreign keys

A tenant-owned row's parent must live in the same workspace. Since #113 the
database refuses to store one that does not.

## Why this is schema work rather than another scoped query

The single most-repeated finding across the review cycles on this port was a
tenant-owned row reached on its parent's authority: a ledger lookup keyed on a
source id alone, a deferred allocation selecting on company alone, a pivot row
resolved by id with no ownership check, a holder probe keyed on everything except
the workspace. Each was fixed where it was found — a scoped query plus an
isolation test — and the class kept reappearing on the next surface, because the
schema permitted the invalid row. Nine issues fixed nine instances of one
defect.

Application scoping is still required and still tested. What changed is that it
is no longer the only thing standing between two tenants.

## The invariant

For a tenant-owned child table `C` with a column naming a tenant-owned parent
`P`:

```
unique (workspace_id, id) on P
foreign key (workspace_id, C.parent_id) references P (workspace_id, id)
```

`id` is already `P`'s primary key. The unique index adds no uniqueness; it exists
because InnoDB will only accept a foreign key whose referenced columns are the
leftmost prefix of some index on the parent, and `(workspace_id, id)` is not a
prefix of anything the schema already had.

**That index is load-bearing, not redundant.** Dropping one because a primary key
already covers `id` is accepted silently by SQLite and refused by InnoDB with
errno 1553 the moment a foreign key depends on it. The same goes for the
single-column foreign keys these sit beside: none of them was dropped, and
dropping one is a separate change with the MariaDB job as its judge.

### The child side needs an index too, and InnoDB will make one if you don't

InnoDB will not accept a foreign key it has no index to serve, so where nothing
on the child has `(workspace_id, column)` as its leftmost prefix it **creates one
itself, named after the constraint** — and dropping the constraint does not drop
that index. A `down()` that only drops keys therefore leaves them behind and the
schema does not return to what it was.

Ten of the twenty-five needed one, so `2026_08_31_000200` creates those
explicitly before adding the keys and drops them after removing the keys. Doing
it that way rather than hunting the implicit names afterwards means InnoDB
creates nothing, `up()` and `down()` name the same objects, and the index is a
reviewable part of the schema instead of a side effect. The other fifteen are
already covered by an existing index and get nothing new.

SQLite creates no such index, so this whole class of drift is invisible on that
lane — a structural diff there looks perfect either way.
`CompositeForeignKeyRollbackTest` therefore runs a real migrate, rollback and
re-migrate against whichever engine the suite is pointed at, in a throwaway
database of its own.

## Adding a tenant-owned table

1. Give it `workspace_id`, NOT NULL, with its own key to `workspaces`.
2. Add `unique (workspace_id, id)` to any parent it will point at, if the parent
   does not have one.
3. Add the composite key, with the same `ON DELETE` rule as the single-column key
   on the same column.
4. Add the reference to `App\Support\Tenancy\TenantReferenceInventory`.
5. Have its model use `App\Models\Concerns\BelongsToWorkspace`.

`TenantForeignKeyInventoryTest` walks the live schema for tenant-owned columns
that name a tenant-owned parent, so a table added without step 4 fails there
rather than becoming a defect later.

Step 5 is what the keys cannot do. A composite key refuses a *reference* across
tenants; it says nothing about a statement that names no tenant at all, and
Eloquent keys a save by primary key alone - `update ... where id = ?` on a row
this workspace may not own. The trait overrides `setKeysForSaveQuery()` so the
workspace predicate is added to the update `save()` issues, both delete paths,
`restore()` and `increment()`. `WorkspaceScopedWriteTest` reads the schema the
same way the inventory test does and fails on a model whose table has a
`workspace_id` and whose writes are not scoped by it.

The predicate is the workspace as stored, not as the model currently holds it,
so a model that merely claims a workspace - one keyed at a row in a different
one - matches nothing rather than rewriting a stranger's row. A model hydrated
without the column at all - a partial `select()` - is refused outright rather
than being written with `workspace_id is null`, which would match nothing while
`save()` still returned true.

A tenant-owned *pivot* needs one thing more. `detach()` on a relation declaring
`using()` never loads the row: it synthesises a pivot from the two relationship
keys, and `AsPivot::delete()` builds its own statement from those rather than
going through the save-query hook. `ScopesPivotDeletesToWorkspace` adds the
workspace to that statement, taking it from the pivot's own attributes or from
the parent the relation was reached through, and refusing when neither has one -
`$user->clientCompanies()` reaches a tenant-owned pivot from a parent that
belongs to no workspace. The three membership pivots use it.

Neither hook covers a *builder* write - `$invoice->lines()->delete()`, a relation
`update()`, a `detach()`, or any `Model::query()->...->update()`. Those never
touch a model instance, so the workspace has to be named in the call, with
`where('workspace_id', ...)` or `wherePivot('workspace_id', ...)`.

This list is not the guarantee, and the version of it that read "every such
write does" was worse than no list: #230 fixed the four writes its own tests
reached and left seventeen it did not, so the document claimed the property
repository-wide while #231 enumerated the counterexamples. The claim is what
a later reader would have believed. What is true is narrower and testable:

- The **model and custom-pivot paths are enforced** by the two hooks above, so
  a write that goes through a model instance cannot omit the workspace.
- Every **builder** write against a tenant-owned table names it as of #231, and
  the enumeration was produced by searching `app/` for `::query()` and
  `DB::table(...)` chains ending in a write, across lines rather than on one.
- A **statement-level test** is what keeps that true, because a list cannot:
  the next write added would be missing from the list and from any test that
  checks call sites.

`Tests\Concerns\CapturesTenantOwnedWrites` is that test. It runs a flow, reads
every statement the flow issued, and refuses *any* update or delete against a
table that has a `workspace_id` and whose predicate does not mention it, with
the tables read from the schema rather than from a list — so a write added
tomorrow is covered the day it appears. **Extend the flow coverage there when
you add a flow**, not by writing a new capture:

| Flow | Test |
| --- | --- |
| Draft rewrite and issue | `AgentInvoiceLifecycleIntegrityTest::test_every_tenant_owned_write_in_the_lifecycle_names_the_workspace` |
| Task mutation, time-entry edit and delete, invoice void, milestone claim, portal access, replay, Stripe state transition | `TenantScopedWriteStatementsTest` |

Each of those carries a vacuity guard naming the tables the flow must actually
have written to, because an assertion over an empty statement list passes. Two
ways that happened while this was in review: a quoting style the pattern did
not know (MariaDB writes `` `table` ``, SQLite writes `"table"`), and a flow
that turned out not to write to the table the test was about.

What remains is a static rule, so the next unscoped write is refused at
analysis time rather than caught by whichever flow happens to have a test.

One write is deliberately different. `StripePaymentMethodService::updateState()`
predicates on the workspace the state row *currently* carries, which is null
while the webhook receiver has inserted the row and nothing has yet resolved
the tenant. Naming the destination workspace there would match nothing on the
very transition that stamps it, so the statement names the origin instead -
`whereNull('workspace_id')` while unresolved - rather than naming no tenant.

A model may also declare its ownership fixed, by overriding
`workspaceOwnershipIsImmutable()` to return true. A save that then changes
`workspace_id` is refused before the predicate is chosen, because neither
resolution is acceptable: the stored value would match the row and move it into
another tenant, carrying its children with it, and the new value would match
nothing while `save()` reported success. `ClientExpense` declares it (#229).

It is opt-in rather than the default, because ownership is not fixed everywhere.
`client_stripe_events` is inserted by the webhook receiver before anything knows
which tenant the event belongs to, and the handler stamps the workspace once it
resolves one; and the tests that prove the application refuses a legacy
cross-tenant row have to produce one first, which
`WritesLegacyCrossTenantRows` does by moving a row on purpose. Declaring
immutability everywhere would have been a claim this codebase contradicts.

## Why the delete rule has to match

Two keys from the same column to the same parent are both evaluated when the
parent row is deleted, so they have to agree. CASCADE beside CASCADE deletes the
same child row twice, which is a no-op. RESTRICT beside RESTRICT refuses twice.
A RESTRICT beside a CASCADE blocks a delete the schema allows today.

## Exemptions, and the engine rule behind them

Every exemption here has the same root cause, so it is worth stating once.

A composite key pairs the parent column with `workspace_id`, and `workspace_id`
is NOT NULL on every tenant-owned child table. **InnoDB refuses
`ON DELETE SET NULL` on a foreign key containing a NOT NULL column (errno
1830).** So a nullable column whose existing rule is SET NULL cannot be given a
matching composite key, and the alternatives — RESTRICT or CASCADE — each
contradict the rule already governing that column.

The exempt columns fall in two groups:

**Nullable references with an existing SET NULL rule.** Deleting the parent
detaches the child today; a composite key would either block the delete or take
the child with it.

| Child | Column | Parent |
| --- | --- | --- |
| `client_proposals` | `client_project_id` | `client_projects` |
| `client_agreements` | `client_project_id` | `client_projects` |
| `client_agreements` | `source_proposal_id` | `client_proposals` |
| `client_invoice_lines` | `client_project_id` | `client_projects` |
| `client_expenses` | `client_project_id` | `client_projects` |
| `client_tasks` | `client_invoice_line_id` | `client_invoice_lines` |
| `client_time_entries` | `client_task_id` | `client_tasks` |
| `client_time_entries` | `split_from_time_entry_id` | `client_time_entries` |
| `external_import_attachment_copies` | `client_attachment_id` | `client_attachments` |
| `stripe_payment_method_states` | `client_company_id` | `client_companies` |
| `stripe_payment_method_states` | `client_stripe_customer_id` | `client_stripe_customers` |

`stripe_payment_method_states` is doubly exempt: it is a webhook-ordering cache
whose own `workspace_id` is nullable, because an event can arrive before anything
here knows which tenant it belongs to.

**Nullable attribution columns with no referential constraint at all.** These
name the agreement, schedule, or recurring item a charge came from. An invoice is
the financial record and outlives whatever explains it, so the schema has always
allowed the named row to disappear. A composite key would newly refuse that
deletion, and the SET NULL that preserves today's behaviour is barred by the same
errno 1830.

| Child | Column | Parent |
| --- | --- | --- |
| `client_invoices` | `client_agreement_id` | `client_agreements` |
| `client_invoices` | `client_billing_schedule_id` | `client_billing_schedules` |
| `client_invoice_lines` | `client_agreement_id` | `client_agreements` |
| `client_invoice_lines` | `client_agreement_recurring_item_id` | `client_agreement_recurring_items` |

**An exemption is not an unmeasured gap.** `svc:schema:audit-tenant-fks` counts
violations on the exempt columns exactly as it does on the enforced ones, and
exits non-zero either way. What an exemption buys is that the drift is reported
rather than refused at write time — not that it goes unnoticed.

## `client_company_memberships` had no workspace at all

It was the one table in the tenant graph reachable only through its parent: a
membership named a company and nothing else, so every question about which
workspace it belonged to was answered by a join a caller could forget. It grants
a portal user access to a client's records, which makes it the worst place in the
schema for that.

`workspace_id` was added, backfilled from the owning company, and made NOT NULL
in one migration. The backfill is total and derivable: `client_company_id` is NOT
NULL under a cascade key, so every row has exactly one company and a company has
exactly one workspace. Nothing is invented. If any row still lacked a workspace,
the migration aborts with a count rather than deleting the row.

The column is derived by the model's `creating` hook and deliberately absent from
its fillable list: a caller that could set it could set it wrongly, and the
composite key would then refuse the write anyway.

**Watch for ambiguity when adding `workspace_id` to a pivot.** `client_companies`
and `client_company_memberships` now both have the column, so
`$user->clientCompanies()->where('workspace_id', ...)` became ambiguous — MariaDB
raises errno 1052 and SQLite raises its own error. Four call sites in
`AgentAccess` and `InvoiceController` were qualified to
`client_companies.workspace_id`.

**A table becoming tenant-owned makes its existing reads a gap.** Every read of
`client_company_memberships` matched on company and user alone, which was
reasonable while the table had no workspace of its own and is a hole once it
does: a row migrated in before the composite key is honoured on its company link
while its stated owner is another tenant. `PortalAccess::visibleProjectIds()`,
both raw membership subqueries in `PortalAccess::constrainProjectQuery()`, and
`PortalProjectAccessCommand::handle()` now carry the workspace predicate, with an
isolation case each in `PortalProjectScopingTest`. When a table gains
`workspace_id`, grep for every query against it in the same change.

**And the pivot's workspace is not the company's.** The workspace-level
authorization reads had the same gap from the other side: they filtered on
`client_companies.workspace_id`, which a membership claiming another tenant
satisfies as long as the company it names is here. Both halves are now one
definition — `AgentAccess::portalCompanyIdsIn()` — which the Agent API, the
invoice list and the invoice authorization all route through. It returns ids
rather than a relation so a caller cannot widen the query it was handed and
quietly answer a different question, which is how three call sites came to hold
half the condition each.

## Running the audit before migrating

```bash
php artisan svc:schema:audit-tenant-fks            # counts, exits non-zero on any
php artisan svc:schema:audit-tenant-fks --format=json
php artisan svc:schema:audit-tenant-fks --allow-pending   # pre-migration look only
```

It prints counts and schema identifiers only — never a row, an id, a name, or a
workspace — so it is safe to run against a database of client and billing records
and to paste the output into an issue. A non-zero result is a migration that will
abort partway through, not a report to read later.

**The same count runs inside `2026_08_31_000200` before it touches anything.** A
gate that lives only in a deployment script is a gate somebody can deploy around,
and the cost of being wrong is specific: MariaDB commits each DDL statement on
its own, so a violating row discovered at the twentieth key leaves the first
nineteen applied and no transaction to roll back. The migration counts first and
refuses, reporting counts only because the message ends up in a deployment log,
and it reads its own literal key list rather than the inventory so what it checks
cannot drift from what it then does. Running the command first is still the right
habit — it tells you before the deploy window rather than during it.

**A reference the schema cannot answer yet reports `pending` and fails the run.**
Run before `2026_08_31_000000`, `client_company_memberships` has no
`workspace_id`, so two references cannot be inspected — and a clean exit there
would tell a deployment that a schema nobody finished checking is safe to
migrate. `--allow-pending` exists for the one legitimate case, looking at a
pre-migration database to see what the rest of the schema holds; it is never
right in a deployment gate, and it still fails on a real violation.

### What counts as a violation

Three shapes, and the third is easy to miss.

1. **The parent is in a different workspace.**
2. **The parent is absent** — except on a lineage column, where the named row is
   allowed to be deleted. Counting that would leave the audit permanently red
   after a deletion this page explicitly permits, and a gate that cannot be
   cleared is a gate that gets waved through. For those four columns the audit
   asks whether an *existing* parent is in the wrong workspace instead.
3. **The parent is populated while the child's own `workspace_id` is null.**
   `stripe_payment_method_states` may legitimately hold an unresolved event with
   every tenant column null. It may not name a company while claiming no
   workspace: that is a row whose ownership nothing can decide, and since these
   references carry no composite key, the audit is their only detector.

## Testing against a row that can no longer be written

A good number of tests exist to prove the *application* refuses a cross-tenant
row, and they can only prove it by producing one. Their subject did not go away:
a database migrated from before these keys can still hold rows the keys would now
refuse, and the scoped query that ignores them is the second line of defence.

`Tests\Concerns\WritesLegacyCrossTenantRows` writes such a fixture with
enforcement suspended. MariaDB takes `SET FOREIGN_KEY_CHECKS = 0` inside a
transaction. SQLite ignores `PRAGMA foreign_keys` inside one — silently, which is
why `ProjectAccessLegacyOrphanTest` runs in its own process without a transaction
— but honours `PRAGMA defer_foreign_keys`, which postpones every check to a
COMMIT a `RefreshDatabase` transaction never reaches.

**The helper asserts on the way out that enforcement is back**, probing the
engine rather than trusting its own `finally`. If a suspension leaked past the
fixture, the assertion phase of a test whose whole point is that the application
refuses the row would run unconstrained, and the test would go on passing while
proving less than it claims. That is the shape this codebase has already paid for
twice — a check that measures its own interference, and a check that reports
success for a case it never examined — so restoration is a property of every call
site rather than of the one test that thought to check.

Reaching for that helper anywhere else means the schema is being argued with
rather than tested.

## What SQLite can and cannot see here

Unusually for this repo, SQLite does enforce composite foreign keys when
`PRAGMA foreign_keys` is on, so `CompositeTenantForeignKeyTest` asserts the
refusal on both lanes rather than skipping one — and it asserts the pragma is on
rather than assuming it, because a test that passes by not running is worse than
no test.

What SQLite cannot see is everything around them: the errno 1553 index
dependency, the errno 1830 SET NULL bar, the 64-character identifier limit that
forced explicit names on every key here, and the errno 1052 ambiguity above. The
MariaDB job is the one that has to be true. See
[schema-drift.md](schema-drift.md).

The append-only `accounting_invoice_entries.client_invoice_id` uses
`accounting_invoice_ws_invoice_fk` on `(workspace_id, client_invoice_id)` to
reference `client_invoices(workspace_id, id)` with delete restricted. Its document
snapshot cannot be moved to another tenant or orphaned by deleting the invoice.

## Shared projects belong to two workspaces

`client_project_participation_invitations` and `client_project_participations`
(UX overhaul slice 9) are not tenant-owned in the sense this document means, so
neither has a `workspace_id`, and `TenantForeignKeyInventoryTest` does not list
them. They name `host_workspace_id` and `participant_workspace_id`, and are read
only through `SharedProjectAccess`. What the schema does enforce is that the
project lives in the host: `(host_workspace_id, client_project_id)` is a
composite key onto `client_projects(workspace_id, id)` in both tables
(`cppinv_host_project_fk`, `cppart_host_project_fk`).

These columns on tenant tables point at a *workspace* rather than at a tenant-owned
row, so they are single-column keys to `workspaces`:
`client_comments.author_workspace_id` and `client_task_assignments.assignee_workspace_id`
name the participant workspace that wrote or was assigned, and
`client_projects.shared_participation_id` points at the participation a
participant's own project works against. Client requests opened to a subcontractor add three of
the same kind: `client_request_comments.author_workspace_id`,
`client_request_files.uploader_workspace_id`, and
`client_request_participants.participation_id`, a single-column key to the
participation the grant was given under (its request is an ordinary composite
key, `creqp_ws_request_fk`). None of them can grant access: every read
re-resolves the participation, so a stale value shows nothing.

## Reviewer grants belong to the granting workspace and are read from the other side

`reviewer_grants` (UX overhaul slice 10) is written by one workspace and read by the
person it names, so like the shared-project tables it has no `workspace_id`;
`TenantForeignKeyInventoryTest` does not list it. It names `granter_workspace_id`
and is reached only through `ReviewerGrants`. The schema enforces that the client
and the optional project belong to the granter:
`(granter_workspace_id, client_company_id)` and `(granter_workspace_id, client_project_id)`
are composite keys onto `client_companies(workspace_id, id)` and
`client_projects(workspace_id, id)` (`revgr_granter_company_fk`,
`revgr_granter_project_fk`). `reviewer_workspace_id` points at a workspace, not at a
tenant-owned row, and can grant nothing by itself: every read re-decides from the
live facts.
