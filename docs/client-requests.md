# Client requests — design

Status: **design, not built.** Screens: [`ux-mockups/requests/`](ux-mockups/requests/)
(the canvas sources). Every client, person and amount in them is made up.

Clients ask their service business for things: a proposal, a new feature, a
change, an implementation, help with a bug, or advice. Today that arrives by
email and gets lost between the inbox, the proposal and the task list. A
**request** is the one record that carries the ask, the conversation, the
files and the outcome, from "please can you…" through proposal, approval and
delivery.

The same requests are reachable in three ways, with one authorization model:

| Who | Web | Agent (MCP / REST) |
| --- | --- | --- |
| Client (portal contact of the company) | Portal › Requests | Their own requests, through their own agent credential |
| Operator (workspace member) | Workspace › Requests, and Client › Requests | Every request in the workspace their role allows |
| Subcontractor (participant workspace) | Requests assigned to them, under the shared project | The same assigned requests only |

The motivating agent flow: a developer says to Claude Code "get svc request
REQ-0147 and download its files"; the agent calls `requests.get`, then
`requests.files.download_urls`, and fetches every file — a 3 GB video and a
214-file folder included — straight from object storage. No file content
passes through an MCP result or PHP, and nothing is base64-encoded.

## Lifecycle

```
             ┌──────── needs_info ◀───────┐
             ▼                            │
submitted ─▶ reviewing ─▶ proposal_sent ─▶ approved ─▶ in_progress ─▶ delivered ─▶ closed
     │           │           │
     │           ├─▶ declined (operator, with a reason the client reads)
     └───────────┴─▶ withdrawn (client, any time before approved)
```

- `RequestStatus` is a backed enum. Every `match` over it is exhaustive with no
  `default` arm, so a new status fails static analysis on every undecided path.
- **Waiting on** is derived, never stored: `needs_info` and `proposal_sent` wait on
  the client; everything else open waits on the workspace. The server sends
  the label (`"You"`, `"Example Studio"`), the browser does not compute it.
- Transitions happen only through `RequestWorkflow` (one class, one method per
  verb), under a row lock with `lock_version`, and each writes a
  `ClientRequestEvent`. Allowed transitions are a table in the enum and a unit
  test walks every pair.
- **Words.** SVC already has Proposals, so requests use that word throughout:
  the request kind is "Proposal" ("get a scoped, priced proposal before
  deciding") and the status is "Proposal sent". No "quote" anywhere.
- **Proposal** = an ordinary `ClientProposal`, linked from the request by
  `client_requests.client_proposal_id` (the current proposal; composite FK
  `creq_ws_proposal_fk`, unique per workspace). Accepting it through the
  existing proposal acceptance (portal signing or `proposals.accept`) moves the
  request to `approved` in the same transaction. A proposal that falls through -
  declined, withdrawn or expired - returns the request to `reviewing`, where
  another can be drafted. No second pricing model.
- **Start on retainer** approves without a proposal when the company has an
  active agreement with capacity; the event records which agreement.
- **Approval → work.** Approval may create tasks in the linked project
  (`ClientTask.client_request_id`, nullable). The request shows "4 of 9 tasks
  done" from a bounded aggregate, not per-row queries. `delivered` is an
  explicit operator act, not inferred from tasks.

## Where the work goes — one choice for the contractor

SVC has three related records, and the contractor should not have to think
about all three:

- **Project** — where the work happens: tasks, time, files.
- **Agreement** — how a project is billed: hourly, fixed fee, or a
  **retainer** (a recurring agreement with monthly hours and a fee). A
  retainer is not a separate thing; it is one kind of agreement.
- **Proposal** — a priced offer. Accepting it creates the agreement
  (`client_agreements.source_proposal_id`).

So triage asks one question, *Where does this work go?*, with two answers:

1. **Add to existing work** — pick one of the client's projects. SVC shows
   the agreement that will bill it, in words ("Support retainer · 6.5 of 10 h
   left this month", "Hourly at $150", "Fixed fee — out of scope"). If that
   agreement covers it, **Approve** (no proposal). If it does not — a fixed fee
   already spent, a retainer without room — the screen says so and offers
   **Send a proposal** for the extra work, which adds an agreement to the same
   project when accepted.
2. **New engagement** — **Send a proposal**. The proposal is prefilled from
   the request (title, description, needed-by, budget band) and the
   contractor picks the billing (fixed fee, hourly, or retainer) inside the
   proposal, as today. Accepting it creates the project and its agreement and
   moves the request to Approved.

### As built (slice 3)

- **The agreement in words.** `RequestWorkDestinations` answers, for each
  project the approve dialog lists, which agreement would bill work added to
  it and whether it would pay. Read-only and bounded: the company's
  agreements in force today are loaded once (at most 100), each project's is
  chosen by `AgreementBillingRateResolver::preferred()` - the rule that prices
  its time - and a retainer's room is the last month of `InvoiceLedgerBuilder`'s
  ledger (unused hours plus rollover, less any negative balance, of the
  month's total available), built once per retainer. `WorkDestination`
  classifies database-free: a recurring agreement with retainer minutes is a
  retainer, then an hourly rate is hourly, anything else is a fixed fee, which
  new work falls outside. "Hourly at $150" is composed in the browser from the
  structured rate, where money is formatted. The page sends this
  (`where_work_goes`) only to a workspace manager, only while the request can
  be approved.
- **Drafting.** `requests.proposal.draft` (`POST /requests/{id}/proposal`)
  starts a draft `ClientProposal` for the request's client: the title is the
  request's, the summary its body plus needed-by, budget band and reference;
  the caller sends the billing (`items`, each with a cadence), and optionally
  the project (for extra work on it), currency and valid-until. The workspace
  side's and a manager's alone. The approve dialog's form takes several items
  (`ProposalItemsEditor`), each with its own description, quantity, price and
  cadence; the most it takes and the cadences it offers come from the server
  (`where_work_goes.proposal_items`, the rule's own `ITEMS_MAX`). The optional
  hourly rate (`hourly_rate_amount`) starts as the client's active retainer's
  (`RetainerRate`): the dialog is sent the one each draft would take
  (`proposal_rate`, for a new engagement and for each project) and always sends
  back what is on screen, null when cleared, while an API or MCP caller who
  leaves it out gets the same default and reads it in the answer, unless its
  token lacks `billing:read`: then the draft states none. A teammate who does
  not hold the proposal's project is not shown the proposal at all, on the
  card, in the API, in the Agreements tab or on the client's page; one that
  names no project is shown to everyone who reaches the client. A teammate held
  to some projects reads the request's history without proposal titles or
  decline reasons, since an event does not say which project its proposal was
  for. The request is locked, then the proposal
  written and linked, and an internal `proposal_drafted` event recorded; the
  status does not move. One proposal is out at a time: a draft or sent one
  refuses another (422 on `proposal`).
- **Sending** is `proposals.send`, from the request's proposal card or the
  Agreements tab. Sending a linked proposal locks the request after the
  proposal and moves `submitted`/`needs_info`/`reviewing` to `proposal_sent`
  (anything later only records `proposal_sent`).
- **Accepting** locks the request after the proposal and before the company
  acceptance reaches, and moves anything before approval to `approved`, on the
  proposal's project when it names one, and otherwise on the engagement's own
  (*Accepting a new engagement*, below). The event's actor is the signer.
- **Falling through.** Three things end a proposal without an agreement, and
  each locks the proposal, then the request, moves a request still at
  `proposal_sent` to `reviewing` and frees it for another draft. A request
  anywhere else, finished ones included, only records the event. The proposal
  stays linked (and on the card) until the next draft replaces it.
  - **Declined** (`proposals.decline`): the client's act, by a contact who could
    accept it, on a `sent` proposal, with an optional reason of up to 1,000
    characters. The proposal keeps the reason in full; the event carries it on
    one line, cut to 255 characters. A workspace manager may record a
    decline given offline, and the event then carries the workspace's side.
  - **Withdrawn** (`proposals.withdraw`): a workspace manager's act on a `sent`
    or a `draft` proposal. The client never saw a draft, so withdrawing one
    records an internal `proposal_discarded` event and moves nothing. A client
    gets 404 for a withdrawn proposal.
  - **Expired**: the workspace's day has passed the proposal's valid-until day.
    No worker or scheduler runs here, so expiry is *read* and then *settled*.
    Reads derive it (`ProposalStatus::asOf`, `RequestStanding` for a request's
    status, filters and counts): the proposal shows as expired and its request
    as Reviewing, and a GET writes nothing. The next write that touches either
    stores it before doing its own work: any `RequestWorkflow` verb, drafting a
    replacement, or accepting, declining or withdrawing. Those last three are
    refused with 422, and the expiry is stored after the refusal's rollback, in
    a transaction of its own. Settling moves the lock version, so a caller who
    read the row before then gets a 409 and re-reads. The `proposal_expired`
    event names the workspace; nobody acted. A draft past its day cannot be
    sent.
- **A proposal's price** is one amount per billing cadence, never their sum:
  `ProposalTotals` works them out, database-free, for every page and operation
  that shows a proposal's money (`totals_by_cadence`). One cadence reads as a
  phrase, "$500.00 per month". The API's older `total_amount` adds the cadences
  together and is described as not a price. No screen says when a one-time
  amount falls due: accepting a proposal creates an agreement and bills nothing.
- **The proposal card** shows status (`statusLabel`), the price and the hourly rate, if any. The team gets its proposal page and, for a manager
  holding a draft, Send; a client contact sees the card only once the proposal
  is sent, visible to the client and within the projects they reach, with the
  portal page they accept it on. URLs arrive finished, or `null`.

Not yet: an editor for a draft's terms beyond what the draft operation takes,
and "Start on retainer".

### Accepting a new engagement

A proposal that names no project and answers a client request is a new
engagement. Accepting it - in the portal, by a manager recording an offline
signature, or by `proposals.accept` - creates a client project, writes the
agreement on it and puts the request on it, all in the acceptance's
transaction: a failure anywhere leaves none of them, and a repeated or
concurrent acceptance finds the proposal accepted and creates nothing. A
proposal no request links, or one that names a project, is accepted as it
always was.

The agreement bills on the shortest cadence its items recur on
(`AcceptedAgreementCadence`), and is one-time only when none recurs. Its drafts
charge each item on its own cadence and a one-time item once, on the first
draft; an operator still issues them.

`AcceptedWorkPlacement` decides, database-free, and `AcceptedWorkProjects`
carries it out:

| When the client accepts | The agreement | The request's project |
| --- | --- | --- |
| The request has no project | on a new project | the new project |
| The request is already on a project that can take the agreement | on that project | unchanged |
| The request is already on a project that cannot | company-wide, as the proposal said | unchanged |
| An agreement is already linked to the proposal | that agreement, untouched | the agreement's project, when the request has none |
| The request is closed, declined or withdrawn | company-wide, as the proposal said | unchanged |

- **Never a second project.** A request put on a project while its proposal was
  out keeps it. The project can take the agreement when it is active, visible
  to the client (who must be able to read what they signed) and billed by no
  agreement in force: a later agreement with the same scope succeeds the
  earlier one and stops its billing
  (`AgreementSelector::successorAgreementForGeneration`). "In force" is active,
  paused, or terminated or expired with an end date today or later.
- **Beside another agreement.** Where the agreement stays company-wide, an
  active company-wide agreement no proposal claims refuses the acceptance, as
  for any proposal. On a project of its own the engagement overlaps nothing, so
  a client's running retainer does not stop it, and each bills its own project's
  work ([cadence billing](client-management/cadence-billing.md)). What is still refused is a
  company-wide agreement written by hand since the proposal was: it may be this
  engagement's, and accepting would bill the work twice. An operator links it
  to the proposal, or ends it.
- **A project that is not this client's** on the request or the linked
  agreement refuses the acceptance rather than quietly dropping the project.
- **Status.** Only a request before approval moves, to `approved`. One already
  approved, in progress or delivered keeps its status, and still gets the
  project when it has none.
- **The project** is named after the proposal (after the request, should the
  proposal's title be blank), numbered "Title (2)" when the client already has
  a project of that name, active, and visible to the client if the proposal
  was. The proposal itself still names no project: it records what was signed.
- **Who holds it.** As with a project created by hand, workspace owners and
  admins hold it without being assigned. A proposal's author who has since
  become a plain member is assigned as project owner, with an access audit
  event; one who has left the workspace is not, and the acceptance goes
  through.
- **The client's access** does not change. Contacts who reach the whole client
  see the project as they see any visible one. A contact limited to certain
  projects does not gain the new one by signing: they still read their request,
  the project's name on it included, but not the project or its agreement until
  someone grants it.

## Data model

All tables carry `workspace_id`, use `BelongsToWorkspace`, `HasPublicId`,
`IncrementsAgentRevision`, and hide internal ids.

**`client_requests`**
`public_id`, `workspace_id`, `client_company_id`, `client_project_id?`,
`number` (per-workspace sequence → `REQ-0147`, allocated like
`WorkspaceInvoiceCounter`), `kind` (`proposal|feature|change|implementation|support|question`),
`status`, `priority` (`low|normal|urgent`), `title`, `body` (markdown,
untrusted), `needed_by?` (date, bounded), `budget_band?` (enum, not free
money), `requested_by_user_id`, `requested_by_name` (snapshot),
`assignee_user_id?`, `client_proposal_id?` (current proposal),
`approved_agreement_id?`, `decline_reason?`, timestamps per state
(`submitted_at`, `approved_at`, `closed_at`, …), `lock_version`.

**`client_request_events`** — append-only: status changes, assignment,
proposal sent/accepted/declined, comment posted, files added. Drives the
conversation timeline and notifications.

**`client_request_comments`** — `body`, author snapshot, `is_internal`
(operator-only notes never reach the portal or a client credential).
Reuses the collaboration comment rules where they already exist.

**`client_request_participants`** — explicit grants for subcontractors:
`client_request_id`, `participation_id` (the exact
`ClientProjectParticipation` it is given under, so a business that leaves and
comes back starts with nothing), `user_id?` (null is everyone there),
granted/revoked by and at. See *Subcontractors*.

**`client_request_files`** — one row per object:
`public_id`, `client_request_id`, `client_request_comment_id?`,
`upload_batch_id` (a folder or a multi-select is one batch),
`relative_path` (encrypted, normalised — see *Folders*), `display_name`
(encrypted), `media_type`, `bytes`, `object_key`, `etag`, `sha256?`,
`state` (`pending|uploading|available|failed|deleted`),
`multipart_upload_id?` (encrypted), `part_size?`, `uploaded_by_user_id`,
`uploader_workspace_id?` (the subcontractor's workspace it was uploaded from),
`completed_at?`, `lock_version`.

**`client_request_upload_batches`** — `root_name` (the folder the client
picked, or null), `file_count`, `total_bytes` declared up front, so the UI and
quota can be checked before a byte moves.

## Authorization

Authorize on the relationship, never a role flag
(`ClientRequestPolicy` + a `ClientRequestVisibility` scope used by every
list, search, MCP and REST read):

- **Workspace member** with a role that reaches the client → all requests of
  that client.
- **Portal contact** (`ClientCompanyMembership`) → requests of their company,
  excluding internal comments and files flagged internal.
- **Subcontractor** → only requests with an active
  `client_request_participants` grant for their workspace (and user, when
  set); never the client's budget band or internal notes. They come through
  their own door, `ClientRequestPolicy::contribute`, not `view`: nothing that
  asks about the host's or the client's side ever answers yes to them.

Every query is workspace-scoped and has an isolation test: a request, comment,
file and signed URL from workspace A is unreachable from B, from another
company's portal contact, and from a subcontractor without a grant.

## Subcontractors

A subcontractor is a business taking part in the request's project as a
**shared project** (`ClientProjectParticipation`). Taking part opens none of
the client's requests; the host opens them one at a time.

**Opening and closing one.** An owner or admin of the host workspace gives a
request to a whole participating business or to one person who works on the
project there, from the request page's *Subcontractors* card or
`requests.participants.grant`. Both writes are recorded in the access audit of
both workspaces. Whoever holds the project on the host's side can see who has
access; the client's side is not told through this door. `RequestParticipants`
decides, and refuses a request on no project, a business that does not take
part, a person who does not work there, and access they already have.

**What ends it**, at once: the host revoking it; the participation ending,
whichever side ends it; the request moving to another project, by an edit or by
an accepted proposal. None of these comes back by itself: a business that
rejoins, or a request moved back, needs a new grant. Reads check the grant, the
participation and the request's current project together
(`ClientRequestVisibility::forSubcontractor()` and `contributes()`), so a grant
left behind by mistake would open nothing. *Concurrency* records the lock order.

**What they see and do.** They work from their own workspace, under the shared
project: `/workspaces/{theirs}/shared-projects/{project}/requests/{request}`.
`SharedRequests` builds that view field by field: reference, title, kind,
status, priority, project, the host's name, who asked, the description, needed
by, the conversation and the files. The budget band, the proposal, the decline
reason, the assignee, internal notes, internal files and the client's own record
are not in the contract at all. They can reply and add files while the request
is open; they cannot edit it, move it along or write an internal note.

**How others read them.** A reply is stored on the workspace side with the
workspace it was written from (`client_request_comments.author_workspace_id`).
The host's team sees the person and their business. The client sees the person's
name among the team's, not the business: whom the host brings in is the host's
to say. The *Give access* dialog tells the host that the client reads what they
write.

**Files** use the one upload and download protocol below. `RequestFileEndpoints`
serves all three audiences, and `RequestFileRoutes` writes every URL in an
answer for the door it came through, so a subcontractor's upload never points at
the host's addresses. An upload records the business it was started from
(`client_request_files.uploader_workspace_id`), and only from there can its
uploader sign, resume, complete, check or abort it, so somebody who works for two
businesses on the project keeps each one's uploads apart. In the same way, files
can be attached to a comment only from the business it was written from.

**Isolation tests** (`SubcontractorRequestsTest`) call every address with no
grant, a colleague's grant, another business's grant, a revoked one and an ended
participation, and expect 404 from each.

## Notifications

`RequestNotifier` words each email and `RequestRecipients` decides who gets it.
`RequestWorkflow` and `RequestParticipants` call it inside the transaction that
makes the change; it sends through `DB::afterCommit`, in the request, because
nothing in production reads a queue. A refused or rolled back write and a
replayed idempotency key send nothing. A failure to send is logged, without the
address, and never undoes the change.

| What happened | Who is emailed |
| --- | --- |
| A request is submitted, by a contact or logged by the team | The team |
| A client contact comments | The team |
| The team comments, asks a question, or adds a message to a move | The client's followers |
| A subcontractor comments | The client's followers and the team |
| The request's proposal is sent | The client's followers who may read that proposal |
| The request is opened to a subcontractor | The person, or the business's owners and admins |

- **The team** is the request's assignee, or the workspace's owners and admins
  while it has none, or has one who no longer reaches the client.
- **The client's followers** are the contact who submitted the request and every
  contact who has commented on it, while they are still a contact who may see
  it. A request the team logged has none until a contact writes in it.
- Whoever did it is not emailed. Each person gets one copy of their own: on a
  subcontractor's reply, somebody on both sides gets the team's. Each side is
  at most `RequestRecipients::MAX` people, counted after those who may not be
  told are left out.
- A subcontractor is emailed only if the request is still open to them, through
  the business it was opened to, when the email is prepared.
- An internal note emails nobody, nor does a move with no message or a decline.
- An email quotes up to 1,000 characters of what was written and links to the
  request in the reader's own part of SVC. It never carries the budget or a
  proposal's price. A subcontractor's does not name the client, and a client's
  does not name the subcontractor's business.

## Files: direct-to-storage uploads and downloads

### Why the change from `file-storage-plan.md`

The current plan streams every byte through an authenticated PHP controller.
That cannot carry a 50 GB file or a 2,000-file folder: PHP's upload limits,
request timeouts and memory make it impossible, and it doubles bandwidth. For
request files only, SVC **signs** and **records** while the browser or agent
moves bytes directly to and from the bucket. The plan's other rules stand:

- object keys stay opaque — `workspaces/{ws}/requests/{request}/{file_uuid}`,
  never a filename or a client path;
- signed URLs are minted per authorized call, expire in minutes, and are
  **never persisted** or written to logs, events, or notifications;
- a scheduled repair reconciles rows with objects.

`file-storage-plan.md` gets a "Direct transfer" section pointing here when
this lands.

### Storage adapter

A dedicated disk, `svc_request_files` (`SVC_REQUEST_FILES_DISK`), configured
in `config/filesystems.php`. It is a local directory unless
`SVC_REQUEST_FILES_STORE=s3`, which makes it a bucket:

```php
'svc_request_files' => [
    'driver' => 's3',
    'key' => env('SVC_REQUEST_FILES_KEY'),
    'secret' => env('SVC_REQUEST_FILES_SECRET'),
    'region' => env('SVC_REQUEST_FILES_REGION', 'auto'),       // R2: auto, Garage: garage
    'bucket' => env('SVC_REQUEST_FILES_BUCKET'),
    'endpoint' => env('SVC_REQUEST_FILES_ENDPOINT'),            // https://<acct>.r2.cloudflarestorage.com or https://s3.garage.example.test
    'use_path_style_endpoint' => (bool) env('SVC_REQUEST_FILES_PATH_STYLE', false), // true for Garage
    // R2 and Garage reject or mishandle the SDK's default flexible checksums
    // on presigned requests; send them only when an operation requires them.
    'request_checksum_calculation' => 'when_required',
    'response_checksum_validation' => 'when_required',
    'http' => ['connect_timeout' => 5, 'timeout' => 120],
    'throw' => true,
    'report' => true,
],
```

`RequestFileStores` refuses the `s3` store while any of the key, secret, region,
bucket or endpoint is missing, so the SDK never falls back to other credentials
it finds on the machine.

The domain talks to an interface, so R2, Garage and tests are adapters
(AGENTS.md: storage is replaceable):

```php
interface DirectTransferStore
{
    public function presignPut(string $key, string $mediaType, int $bytes, CarbonImmutable $expires): SignedTransfer;
    public function startMultipart(string $key, string $mediaType): string;              // upload id
    /** @return list<SignedTransfer> */
    public function presignParts(string $key, string $uploadId, array $partNumbers, CarbonImmutable $expires): array;
    /** @param list<array{part:int,etag:string}> $parts */
    public function completeMultipart(string $key, string $uploadId, array $parts): ObjectFacts;
    public function abortMultipart(string $key, string $uploadId): void;
    public function presignGet(string $key, string $downloadName, CarbonImmutable $expires): SignedTransfer;
    public function head(string $key): ?ObjectFacts;                                       // bytes, etag
    /** @return list<UploadedPart>|null  null: storage no longer holds the upload */
    public function listParts(string $key, string $uploadId): ?array;
    public function partTagDigest(): ?string;                                              // 'md5', or null when a part's tag proves nothing
}
```

`S3DirectTransferStore` takes the disk's own `S3Client` and calls it directly, so
every refusal from storage is read the same way: a missing object or upload is an
answer, a list of parts that cannot be joined is the uploader's to fix, and
anything else (credentials, an outage) stays an error and is reported:

| Operation | Implementation |
| --- | --- |
| Single-part upload (≤ 100 MB) | presigned `PutObject` |
| Download, view | presigned `GetObject` with `ResponseContentType`, `ResponseContentDisposition` and `ResponseCacheControl` |
| Existence / size | `HeadObject` |
| Delete | `DeleteObject` |
| Multipart create / sign part / list / complete / abort | `CreateMultipartUpload`, presigned `UploadPart`, `ListParts` (every page), `CompleteMultipartUpload`, `AbortMultipartUpload` |
| Sweep of stale uploads | `ListMultipartUploads` below `workspaces/`, then an abort for each request file key opened before the cutoff |

Storage accepts a body of any size on a signed `PUT`; completion compares the
size with the declaration, removes a wrong one and fails the file. A completion
whose answer was lost can be asked for again: storage no longer knows the upload,
but the joined object is at its key, and that is the answer.

`LocalDirectTransferStore` (local dev, CI) serves the same contract through
`URL::temporarySignedRoute` to a throttled controller that writes to the
existing local disk, so the browser and agent code paths are identical. Both
stores run the same contract tests (`tests/Concerns/DirectTransferStoreContract.php`):
the local one in the ordinary suite, the S3 one in `tests/ObjectStorage` against a
disposable Garage in CI. No test talks to a real bucket.

Downloads force `attachment` and `application/octet-stream`, so a client's
uploaded HTML or SVG never renders on the bucket's origin.

### Bucket setup

[The runbook](runbooks/request-file-storage.md) sets up a bucket on R2 or Garage
and checks it. In short:

- **CORS** on the bucket for the app origin: `PUT`, `GET`, `HEAD`; allow
  `content-type`, in lowercase; **expose `ETag`** (the browser needs it to
  complete a multipart upload).
- **Abort incomplete multipart uploads** after 7 days with a bucket lifecycle
  rule. SVC's own repair command aborts them either way.
- Credentials scoped to the one bucket, read/write, no admin.
- `SECURITY.md` gains the trust assumption: anyone holding a signed URL can
  use it until it expires; we rely on short expiries and never persisting them.

### Upload protocol

Browser and agent use the same three calls.

1. **Declare.** `POST requests/{request}/uploads` with the batch:
   `root_name?`, and `files: [{relative_path, bytes, media_type, sha256?}]`
   (max 1,000 entries per call; a bigger folder declares in pages). The server
   validates paths, size (≤ `SVC_REQUEST_FILE_MAX_BYTES`, default 50 GiB),
   count and workspace quota, creates `pending` rows, and returns per file
   either one signed `PUT` (small) or `{upload_id, part_size, part_count}`
   (large; part size 64 MiB, raised so parts ≤ 10,000).
2. **Sign parts.** `POST uploads/{file}/parts` with up to 100 part numbers →
   signed `PUT` URLs, 15-minute expiry. The client keeps 4 parts in flight and
   asks for more as it goes, so a dropped connection resumes from the parts it
   already sent (it lists them with `GET uploads/{file}`, which calls
   `ListParts`).
3. **Complete.** `POST uploads/{file}/complete` with `[{part, etag}]` (or
   nothing, for a single `PUT`). The server completes the multipart upload,
   `head()`s the object, checks the byte count against the declaration, and
   marks the row `available` under its lock. A mismatch deletes the object and
   marks the row `failed`.

`abort` (`POST uploads/{file}/abort`, idempotent: a retry answers the same
deleted file) cancels one file. `svc:requests:repair-uploads`, scheduled
hourly with `--apply`, abandons uploads `pending`/`uploading` for over 48 h
(`--hours`): it aborts the multipart upload, deletes whatever reached storage
and fails the row with one conditional update, then sweeps storage's own
staging left from before the cutoff (`DirectTransferStore::abandonStaleTransfers`).
48 h rather than the URL lifetime because a replayed declaration hands out
fresh PUT URLs and a 50 GiB upload re-signs parts for hours. Without `--apply`
it previews. Nothing is dispatched to a queue — the deployment runs no worker.
(Flagging `available` rows whose object went missing is a later slice.)

Batch-friendly additions (slice 2, what the browser uploader uses):

- **Batch completion.** `POST requests/{request}/uploads/complete` with
  `files: [id]` (1–100) finishes single-PUT uploads in one call, each with its
  own outcome (`data.files: [{id, relative_path, bytes, media_type, state,
  error}]`, `data.missing` for ids that are not the caller's open or finished
  uploads). A multipart file is refused per file: it completes on its own with
  its parts. Completing a finished file again answers it as it stands.
- **Status.** `GET requests/{request}/uploads/{file}` (uploader only, `no-store`)
  answers the file's state and, for an open multipart upload, the whole parts
  storage holds (`{part, etag, bytes}`; the local store reads its part tags, the
  S3 store calls `ListParts`). The uploader sends only the parts missing
  or short, then completes with the listed tags. `part_tag_digest` says what a
  tag proves (`md5` of the part's bytes, or null for nothing); `multipart` is
  null for a file still `uploading` when storage no longer holds its upload,
  which can then only be aborted and declared again.
- **Resume.** `POST requests/{request}/uploads/resume` with `files: [id]`
  (1–1,000): see *Resuming after a reload*.
- **Attach to a reply.** `requests.comment` answers `meta.comment.id`; a
  declaration may carry `comment` (that id), accepted only for a comment the
  uploader posted on this request from the same side. Files on an internal
  note stay internal, as files on comments always have.
- **URL refresh.** Replaying a declaration with its idempotency key and the
  same body answers the same files with fresh PUT URLs for those still pending.
- Each declared file now carries `status_url`, and the declaration
  `complete_batch_url`.

### Resuming after a reload

A `File` does not survive a page load; the declaration does, on the server. So
a request's page lists the viewer's **own** uploads still `pending` or
`uploading` (the `interrupted_uploads` prop,
`RequestFilesPanel::interruptedUploads`), and the Files card offers to resume
or discard each. Nobody else's are ever listed, whoever asks, and a file on an
internal note is not listed through the portal. At most 1,000 are listed,
oldest first, with a count of the rest, which follow once those are settled.
An upload is offered for 47 h after its declaration, an hour short of the
repair cutoff; repair itself is unchanged, and still abandons an upload 48 h
after its declaration even while it is being resumed.

To resume, the person picks the file again. A single file, several, or a whole
folder at once: files are paired with uploads by relative path, or by name
when a file is picked on its own. What a picked file must pass, in order:

1. **Name and exact byte size.** Checked before any request is made.
2. **The sha256 it was declared with**, when it was (an agent may declare one;
   the browser uploader does not), over the whole file.
3. **Every whole part storage already holds**, compared by MD5 with the same
   bytes of the picked file.

One difference and the file is refused, nothing of it is sent, and the upload
stays on offer. The files are read 4 MiB at a time, one file at a time, in a
Web Worker (`file-check.worker.ts`; on the page's own thread, still in chunks,
only when a worker cannot be loaded).

**What that guarantees:** the finished file is byte for byte the file picked
last, never a mix of two. **What it does not:** a file of the same name and
size that differs only in bytes that were never sent cannot be told apart, and
is finished as the file picked. A small file is sent in one piece, so it is
sent again whole, and only its name, size and any sha256 are checked.

A store whose tags prove nothing (`partTagDigest()` null) resumes with the
stored parts only when a declared sha256 matched; otherwise every part is sent
again.

`requests.files.upload.resume` then answers each id as a replayed declaration
would: a fresh PUT for a small file, multipart parameters for a large one, the
state alone for one finished or aborted since, and `missing` for one that is
not the caller's or has expired. It exists because the page no longer has the
declaration's idempotency key, a signed URL never goes in a page prop, and
`status` answers one file a call. From there a resumed upload takes the
uploader's ordinary path, with the original part size: `status` for what is
stored, then only the parts missing.

- **An upload that is over** (aborted, expired, or dropped by storage) becomes
  a failed row in the tray; **Retry** declares the file again. One that
  finished meanwhile says so, and the list of files is refreshed.
- **Two tabs.** A Web Lock per upload means one tab of a browser sends it; the
  others show "Uploading in another tab". Another browser, device or agent
  cannot be seen, so the prompt says to leave what may still be going. If two
  do send the same upload, a part counts for a sender only when it sent or
  compared those bytes, it looks at storage once more before finishing, and the
  local store refuses to join a part whose bytes are not its tag's.
- **Still going in this tab.** The uploader outlives Inertia visits, so what it
  is sending is never offered as unfinished.

**Pacing a 1,000-file folder.** Browser API calls share the per-person agent
API throttle (`RateLimits::AGENT_API_THROTTLE`, 60/min); the local store's
signed PUTs share `request-transfers` (600/min per address). The uploader
keeps to half and three quarters of them (`RequestUploadPacing`: 30 API
calls/min, 450 transfers/min, sent with the upload capability). A folder of
1,000 small files costs 1 declaration + 10 batch completions = 11 API calls,
and its 1,000 PUTs take a little over two minutes at the paced rate. A 50 GiB
file is 800 parts of 64 MiB, signed 24 at a time: about 34 signing calls and
one completion over the whole upload. A 429 holds the uploader back for its
`Retry-After` (capped at 5 minutes); failures back off exponentially with
jitter.

### Folders

A folder is a batch of files with relative paths, not an object of its own.
The browser reads `webkitRelativePath` (picker) or walks
`DataTransferItem.webkitGetAsEntry()` (drop). The server normalises every
path: NFC, `/` separators, no leading `/`, no `.` or `..` segments, no control
characters, each segment ≤ 255 bytes, total ≤ 1,024; duplicates in one batch
are refused. Paths are display data only — they never become part of a key —
so a hostile path cannot escape anything.

### Downloads

`POST requests/{request}/files/download-urls` with up to 500 file ids, or
`{"batch": id}` / `{"prefix": "brand-assets/logos/"}` (paged with a cursor),
returns `[{id, relative_path, bytes, sha256?, url, expires_at}]`. Each URL is
a presigned `GET`, 15-minute expiry. The web UI uses the same endpoint for a
single click. No server-side zip: a 2 GB folder is many direct downloads, and
an agent recreates the tree from `relative_path`.

## Previews and video

Anyone who may view a request may view its files in the browser, not only
download them.

**Inline preview, no extra service.** A presigned `GET` with an explicit
`ResponseContentType` and `inline` disposition, chosen by a fixed allowlist
(`RequestFileViewPolicy`): raster images (not SVG), PDF, MP4/WebM video,
audio, and any `text/*` forced to `text/plain`. Everything else is a download.
A browser-playable video plays straight from the bucket with HTTP ranges, so a
3 GB MP4 seeks without SVC carrying a byte.

**Optional: streaming video through s3-hls-transcoder.** With
`SVC_REQUEST_VIDEO_HLS_ENABLED` on, videos also get an HLS rendition, which
plays smoothly on slow connections and covers what browsers cannot play
directly (`.mov` from a phone, `.mkv`, `.avi`). The transcoder reads the
request files bucket and writes its own; the two sides share only object names.
Off by default. [The runbook](runbooks/request-file-video.md) sets it up.

- **Source.** The transcoder takes keys ending in a video extension, so while
  video is on a video's key gets one from a fixed table of media types
  (`RequestVideoSources`: `…/{uuid}.mov`), never from the client's filename.
  `video/mp2t` is not in the table: browsers report it for every `.ts` file. A
  video uploaded before the switch has no extension and stays as it is.
- **State.** `RequestVideos` reads `mappings/<key>.json` (ready), then
  `errors/<key>.json` (failed) from the output bucket; neither means processing.
  A record counts only when its key, size and entity tag are the file's
  (`TranscoderRecord`). The answer is kept on the row (`hls_root`,
  `hls_failed_at`, `hls_checked_at`) without changing its version. There is no
  queue worker: opening the video asks, at most every 15 seconds, and
  `svc:requests:check-videos --apply` asks every ten minutes about videos up to
  seven days old. An outage is reported and leaves the last answer.
- **Playback stays private.** Each door has
  `…/requests/{request}/files/{file}/video/{path?}`: with no path it answers
  `{state, playlist_url}`, a playlist is served as it was written (its entries
  are relative, so they come back through the same route), and a segment is a
  302 to a signed URL, so the bucket carries the bandwidth. Every one is
  authorized from the start, as the request's page is, and draws on the
  `request-video` limiter (600/min per person); a client contact's also counts
  toward the `portal` ceiling every portal route has (300/min), many times what
  playing a video asks for. Only playlists and fragmented
  MP4 are served; the transcoder's `metadata.json` and scenes are not.
- **Until ready**, the original plays if the browser can play it; otherwise the
  viewer says the video is being prepared, asks again every 15 seconds and
  starts it by itself, unless the browser refuses to play without a click. An
  original that will not play after all (a codec the browser lacks) waits the
  same way. If SVC has not answered in a few seconds, the original plays. If it
  failed or will not play, the original or the
  download is what is left.
- **Withdrawal.** Once a file is deleted, SVC refuses every further playlist and
  segment. What a player has buffered, and a segment URL already signed (15
  minutes), still play. The transcoder's cleanup removes the rendition after its
  source is gone.
- **The API does not list it.** `video_url` is on the pages' files only. An
  agent downloads the original.

**Player.** `HlsVideo`, after Vora's `HlsVideoPlayer`: hls.js (its light build,
fetched when a stream opens, with no worker because the content policy refuses
`blob:` scripts), and Safari's own HLS where there is no media source support.
The content policy gains the output bucket's origin and `blob:` media while
video is on, and is unchanged while it is off. A package both apps install is
still open.

## Web UI

See the canvas. Four screens:

- **Portal › Requests** (client tier tab, server-sent URL, `null` when the
  module is off): "Waiting on you" first, then Open / Waiting on you / Closed.
- **New request**: kind, title, description, project, needed by, budget band,
  priority, then files and folders with per-file progress, pause/retry, and
  submit allowed while uploads finish.
- **Request detail**: progress steps, the proposal card when one is out
  (accept/question/decline reuse proposal acceptance), conversation and
  composer with attach, details, files tree, and "Open in an agent" with a
  copyable reference.
- **Workspace › Requests** for operators and subcontractors: counts, filters,
  and a full-width table. Approval happens in a dialog that asks "Where does
  this work go?", opened from the request page (and later from an inbox row).
  The request page's other actions (assign, ask the client, decline) are
  buttons; those that need words open a dialog with a message box.

All pages render in `WorkspaceShell`/`SHELL_CONTAINER`; the title column is
the one wrapping column; statuses print through `statusLabel`; every select
has `items`. Layout verified at 390/820/1440/1920 before shipping.

As built:

- **Inbox filters.** Beside the tabs, the workspace inbox filters by client,
  type, assignee (anyone, unassigned, or a member) and priority; one client's
  list has the same without the client. They are query parameters
  (`client`, `kind`, `assignee`, `priority`) validated by
  `RequestInboxFilters::rules()`, a value that fails its rule is dropped as an
  unknown `tab` is, and each option arrives as the finished URL of the list
  with it chosen (tab kept, cursor dropped); the tabs and the next page keep
  the filters. The counts and tabs narrow with the rows, and a filter that
  matches nothing says so (`none_matching`) rather than "none yet". The
  clients offered are the ones the member reaches and the people offered hold
  a request the member can already see (`RequestInboxFilterOptions`); a value
  outside those is dropped, never matched against.
- **Assign.** An open request's page has an "Assign" button beside "Edit
  details": a dialog with the assignee alone, saved through `requests.update`
  with the version it opened on.
- **Uploads.** The Files card offers "Choose files" / "Choose a folder"
  (and drop) when the server sends `files.upload` (the viewer may upload; null
  otherwise, so nothing is drawn). New-request forms (portal and the
  operator's "Log a request" dialog) take files before submitting, from
  `upload_limits`; once the request is created the files wait for its page to
  announce where they go, then upload while the person reads it. The
  composer's "Attach files" posts the reply, then declares the files against
  the comment it made; finished attachments show under their comment in the
  timeline (`timeline[].attachments`). The uploader lives at module level
  (`resources/js/components/requests/files/upload-store.ts`), so Inertia
  visits do not stop it; a tray on the request pages shows each file
  (queued, uploading %, paused, finishing, uploaded, failed with its reason)
  with pause, resume, retry and cancel, and asks before the tab closes while
  anything is going. A full page reload stops them, since a `File` does not
  survive it; the Files card then offers each unfinished upload to be resumed
  or discarded (*Resuming after a reload*). Files chosen on a new-request form
  and not yet declared are lost, as nothing of them has reached SVC.
- **Open in an agent.** Both request pages show the reference with a copy
  button, what to ask an agent ("Get request REQ-0147 from SVC and download its
  files", the files half only when there are files), and a link to the viewer's
  own MCP setup page; `agent` is null, and the card not drawn, while SVC serves
  no MCP with OAuth.

## REST and MCP

Operations are declared once in `AgentOperationCatalog` and exposed as REST
under `/api/v1/workspaces/{workspace}` and as MCP tools in a new `requests`
toolset (not in the core list; `toolsets.enable` lists it). Scopes:
`requests:read`, `requests:write`, `files:read`, `files:write`.

| MCP tool | REST | Notes |
| --- | --- | --- |
| `requests.list` | `GET /requests` | filters: status, kind, priority, client_id, waiting_on, and on the workspace side assignee (`me`, `unassigned` or a workspace membership id); cursor paged |
| `requests.get` | `GET /requests/{id}` | accepts a public id **or** `REQ-0147`; returns body, status, waiting on, transitions, conversation, `assignee_id` on the workspace side and, with `files:read`, the files manifest (paths, sizes — no URLs) |
| `requests.options` | `GET /requests/{id}/options` | workspace side only; the assignees and projects the edit form offers, with the ids `requests.update` takes |
| `requests.create` | `POST /clients/{client}/requests` | idempotency key required |
| `requests.work_destinations` | `GET /requests/{id}/work-destinations` | workspace managers; scopes `requests:read`, `billing:read`; the approve dialog's billing summary and coverage verdict per project, read-only |
| `requests.update` | `PATCH /requests/{id}` | the details; `expected_version` required, stale → 409; `assignee` and `project` only from `requests.options` |
| `requests.comment` | `POST /requests/{id}/comments` | `internal` only for workspace members |
| `requests.transition` | `POST /requests/{id}/transition` | `transition` plus `expected_version`; each checked against the table and the caller's relationship |
| `requests.proposal.draft` | `POST /requests/{id}/proposal` | workspace managers; scopes `requests:write`, `requests:read`, `proposals:write`; idempotency key and `expected_version` required; creates a linked draft proposal prefilled from the request; sending it is `proposals.send`, accepting one with no project creates it, and `proposals.decline` / `proposals.withdraw` end it and return the request to `reviewing` |
| `requests.participants.list` | `GET /requests/{id}/participants` | workspace side only; the subcontractors with access and, for an owner or admin, who else could be given it |
| `requests.participants.grant` | `POST /requests/{id}/participants` | owners and admins; `participant_workspace_id` and an optional `user_id`, both from the list's `options`; idempotency key required |
| `requests.participants.revoke` | `POST /requests/{id}/participants/{participant}/revoke` | owners and admins; idempotency key required |
| `requests.files.download_urls` | `POST /requests/{id}/files/download-urls` | signed GET URLs, see *Downloads* |
| `requests.files.upload.declare` | `POST /requests/{id}/uploads` | idempotency key required; see *Upload protocol* |
| `requests.files.upload.sign_parts` / `.complete` / `.abort` | `POST /requests/{id}/uploads/{file}/parts` / `/complete` / `/abort` | only the uploader; an agent can attach build output or a log bundle |
| `requests.files.upload.complete_batch` | `POST /requests/{id}/uploads/complete` | up to 100 single-PUT files at once, each with its own outcome; only the uploader's |
| `requests.files.upload.status` | `GET /requests/{id}/uploads/{file}` | state and stored parts of an open upload, to resume; only the uploader |
| `requests.files.upload.resume` | `POST /requests/{id}/uploads/resume` | fresh PUTs or multipart parameters for up to 1,000 unfinished files, without the declaration's idempotency key; only the uploader's |

Slice 1 as built: the operations live in `ClientRequestOperations`, served by
`AgentClientRequestController` over `ClientRequestApi` and the request file
services, and the MCP tools (`AgentMcpRequestTools`) run their REST operation.
`requests:write` implies `requests:read`. A deployment needs
`SVC_CLIENT_REQUESTS_ENABLED` (and `SVC_REQUEST_FILES_ENABLED` for the file
operations); while either is off its operations answer 404. Agent writes also
need `AGENT_API_REQUEST_WRITES_ENABLED`, which the signed-in pages do not.

**The subcontractor's operations** are `shared_projects.requests.*`
(`SharedRequestOperations`), under
`/shared-projects/{project}/requests` in the subcontractor's own workspace:
`list` (newest first, `limit` 1-50, `cursor`), `get`, `comment`, and `files.*`,
one for each file operation above with the same bodies and answers. They are in
the `requests` toolset, take the same scopes and switches, and answer 404
without a live grant.

**Ids an agent can use without guessing.** `requests.options` returns, for a
request the caller works, the same choices the request page's edit form shows
(`RequestPages::editChoices`): as assignees, owners and admins and the members
holding one of the client's projects; as projects, the client's projects the
caller reaches; each by name with the id `requests.update` takes, up to 200 of
each. A request's reads carry `assignee_id`, the workspace membership id, beside
`assignee_name` on the workspace side; the client side never sees a membership
id. `requests.list` takes `assignee=me`, `assignee=unassigned` or a membership
id. An id that holds none of the caller's requests matches nothing rather than
being refused, so the filter is no way to learn who is in a workspace.

**Approving onto a project is two writes.** Approval keeps the request's
project, so an agent (like the approve dialog) first sets `project` with
`requests.update`, then approves with `requests.transition` on the version that
update returned. The version read before the update is stale and refused with
409. A new engagement is a proposal (`requests.proposal.draft`) instead, and
the client accepting it creates the project.

**The approve dialog's billing summary, for agents.** `requests.work_destinations`
returns what the dialog shows a workspace manager, from the same
`RequestPages::workDestinations()`: for each project, the agreement in force
today that would bill the work (chosen by `AgreementBillingRateResolver::preferred()`),
its terms in words, and the verdict, `covered` with the reason in `not_covered`
when it is false (no agreement, a fixed fee, a retainer with no hours left this
month). It also says whether the request is `approvable` now and whether a
proposal `can_draft_proposal` (false while one is a draft or sent). It needs
`billing:read` as well as `requests:read`, as the agreement and ledger reads do,
and only workspace managers are offered it; any other member gets 403, as the
page shows them nothing.

**One route family for both sides.** The caller's side is decided per call
by their relationship to the request: a member whose role operates the
client acts for the workspace, a portal contact of the client acts for the
client, and the optional `?side=workspace|client` narrows that to one (a
caller without that relationship gets 404). The request pages are a client
of the same API: they call these operations on the signed-in session, and
every URL they hold (`create.url`, `comment_url`, `update_url`, each action's
`url`, the files panel's `download_urls_url`) is a finished `/api/v1` URL
with its `side` from the server. Only the local storage adapter's byte
transfers (`request-files.local.put`/`.part`/`.get`) remain web routes.

**No bytes in tool results.** File tools return URLs and metadata only; the
agent fetches with its own HTTP client (`curl -o "$relative_path" "$url"`).
The tool description says so, and says the URLs are secrets that expire.
Responses never carry base64. The MCP `instructions` gain one line: "To fetch
a request's files, call `requests.files.download_urls` and download each URL
directly; recreate folders from `relative_path`."

An MCP prompt, `work-on-request`, walks an agent through get → download
files → read the conversation → reply or log time. As built it needs
`identity:read`, `requests:read` and `files:read` and the request files switch,
and fetching it lists the `requests` toolset (docs/mcp.md, "Client requests").

## Security checklist

- **Throttles** (`RouteThrottleCensusTest`): every request and request-file
  operation, browser or agent, is on the agent API and takes
  `RateLimits::AGENT_API_THROTTLE`; the local adapter's byte transfers keep
  `request-transfers`, and streaming video takes `request-video`. The writes that email people take `request-mail`
  (`RateLimits::COSTLY`, 20/min per person) as well; an MCP tool runs the same
  route, so it draws on the same bucket.
- **Bounds** (`ValidationBoundsCensusTest`): every array has `max:`;
  `needed_by` has `after`/`before`; byte counts have `max`; part numbers
  `between:1,10000`; list windows capped in code.
- **Untrusted input**: title, body, comments and paths are rendered as text.
  If markdown is supported, it goes through a sanitizer, never raw HTML.
- **No ids for the browser to assemble**: every action and module arrives as a
  finished URL or `null`.
- **Notifications** happen in the request (no queue), after commit, to people
  who may open the request at that moment. See *Notifications*.
- **Quota**: per-workspace stored-bytes limit checked at declare time against
  declared plus stored bytes.
- **Erasure**: deleting a request soft-deletes it and its files; the repair
  command deletes objects after the retention window.

## Delivery slices

One PR per slice, stacked commits inside each:

1. Model, workflow, policies and isolation tests; operator and portal list +
   detail + comments (no files, no proposals).
2. Storage adapter, upload/download protocol, browser uploader with folders
   and resume; inline previews; repair command; bucket runbook.
2b. Optional HLS through s3-hls-transcoder, with the shared player package.
3. Where the work goes (existing project or new engagement), proposals,
   retainer approval, tasks on approval, triage panel.
4. REST + MCP `requests` toolset, `work-on-request` prompt, docs in
   `mcp-operations.md`.
5. Subcontractor grants through shared-project participation (*Subcontractors*).
