# Repair missing client descriptions

`svc:engagement:backfill-time-descriptions` is an operator-only, explicit
disclosure of internal time descriptions for one project. Review those notes
before applying. This command publishes previously hidden entries. Normal time
logging leaves new entries private unless shared; [visible entries inherit their
work description](time-descriptions.md) when no client override is supplied.

Preview with workspace and project public UUIDs, `--actor` naming a workspace
owner/admin public UUID, and a required `--reason`. Add `--format=json` for the
plan hash and affected public entry UUIDs. Re-run with `--apply` and
`--expected-plan=<hash>` to apply that exact plan. A changed selection, entry
version, actor or reason requires another preview. The command caps each project
at 2000 hidden approved/invoiced billable entries and makes the selected changes
and their audit events in one transaction.

Only hidden entries with empty client wording and nonblank internal wording are
changed. Existing client wording, including privately staged summaries, is
preserved. Draft, nonbillable and deleted time is excluded. Each changed entry
becomes visible and receives a verbatim copy of its internal description.
Approval, disputes, rates, duration, allocation and eligibility remain intact.
The client activity audit records the operator, reason, entry UUID, visibility
change and description hashes; it does not duplicate the internal note.

Invoice snapshots stay frozen, including snapshots on issued invoices. After
backfilling, regenerate an affected draft using the normal invoice operation and
review its selection and totals before issuing. An accidentally unapproved entry
still needs the normal client/reviewer approval workflow; this command cannot
approve work or manufacture a prior approval.
