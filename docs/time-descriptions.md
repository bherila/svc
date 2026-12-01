# Time descriptions

Each time entry has a **work description**, an optional **client-facing description**
override, and a separate **Visible to client** setting. When an entry is visible,
leaving the override empty makes the client wording inherit the work description.
Whitespace-only overrides also count as empty. An explicit override replaces the
work description for the client. Clear it to resume inheritance, including future
changes to the work description.

Visibility is the publication control. Private entries do not expose either field
in client time views or search. The normal project, membership, approval and billing
eligibility checks still apply. New entries in the editor and quick logger start
private; sharing inherited wording requires turning on **Visible to client**.
Review the client preview before sharing a work description that contains private
notes.

## Where wording appears

| Surface | Wording and controls |
| --- | --- |
| Time editor | Work description plus optional override; visible entries show a live client preview. |
| My work quick logger | Separate visibility switch, optional override, and client preview. |
| Staff time table and invoice selection | Work description plus an inheritance/visibility label; a different explicit override appears underneath. |
| Client home and portal time list | Effective client wording for visible, approved time within the viewer's project access. |
| Client approval queue | Effective client wording for eligible visible time; private entries stay excluded. |
| Submission readiness and approved timesheets/exports | The same resolver; visible inherited wording meets the description requirement. |
| Client command palette | Searches and labels effective client wording. An explicit override prevents the work description from producing a hidden-text match. |
| Operator invoice appendix | Work description. |
| Client invoice appendix and time-derived lines | Effective client wording; private or empty entries use `Professional services` so the billed hours still reconcile. |
| Deferred/disputed work snapshot | Captures effective wording for visible entries at invoice generation; private descriptions are null. |

`ClientTimeEntry::clientDescription()` delegates to `TimeEntryDescription` for the
shared rendering rule. Client search implements the equivalent blank-override
fallback in SQL. Staff views continue to receive work descriptions and raw optional
overrides; client presenters select the effective text on the server.

## API and command line

`client_visible_description` remains the raw nullable override in staff API
responses. A null value means inheritance, not that a visible entry has no client
wording. Creates and updates normalize blank overrides to null. A request with
`is_visible_to_client: true` may omit the override when the work description is
nonblank.

The existing API creation shortcut remains: supplying a nonblank override without
an explicit visibility flag makes the entry visible. Send `is_visible_to_client:
false` to stage that override privately. Omitting both leaves a new entry private.

The CLI accepts `--client-visible` to share inherited wording, or
`--client-description="Client summary"` to supply an override. `--internal` keeps
the entry private and cannot be combined with `--client-visible`.

## Existing invoices and rollout

Inheritance resolves live entry wording; it does not copy the work description
into the override column. Existing visible entries with blank overrides therefore
gain inherited wording in live views when this change is deployed. Explicit
overrides and private entries retain their publication behavior.

Stored invoice line descriptions and deferred-work snapshots retain their stored
wording. Reading a snapshot does not rewrite it. A normal eligible draft rebuild
captures current wording; issued snapshots remain unchanged. The billed-work
appendix reads the linked entries live, so text-only edits can change its wording
without changing stored invoice lines, approval, minutes, rates or totals.

No data backfill or automatic invoice regeneration accompanies this behavior
change. Any repair of historical descriptions must use the audited maintenance
workflow and be verified separately from product development.
