# Security Policy

## Reporting a vulnerability

Please report security vulnerabilities through GitHub's private vulnerability
reporting for this repository. Do not open a public issue containing secrets,
personal data, client records, billing records, or exploit details.

## Data safety

This public repository must contain only source code, documentation, and
synthetic test data. Never commit production databases, exports, uploaded
documents, client records, invoices, payment processor records, credentials, or
other personal or financial data.

GitHub secret scanning and push protection are enabled. CI also runs the local
disclosure guard in `scripts/scan-sensitive.mjs`. Install the repository's
pre-commit hook after cloning with:

```sh
pnpm run hooks:install
```

The guard is intentionally conservative. If a legitimate source artifact is
blocked, prefer generating it during tests. Any exception should receive a
security review before the guard is changed.

## Security assumption: the identity provider verifies email changes

SVC has no email verification of its own. Sign-in refreshes the account's address
from the email the identity provider asserts. `App\Auth\OAuthAccounts` stamps
`email_verified_at` only when `email_verified` was the native JSON boolean `true`;
an absent or string claim leaves that local verification timestamp null.
Accounts resolve on the provider subject, never on email, but several grants bind to
whichever account currently holds an address:

- portal invitations applied at sign-in (`PortalInvitations::applyAtSignIn`);
- shared-project invitation acceptance (`SharedProjectParticipations`);
- approval rights of a client's billing contact (`ApprovalPermission::isBillingContact`);
- reviewer grants (`ReviewerGrants`);
- adoption of an existing account when a package request is approved
  (`PackageRequestWorkflow`).

This is safe only because the identity provider confirms mailbox control before an
email change takes effect, as the owner has confirmed it does. A provider (or a second
provider added later) that lets a person set or change an address without proving they
control it would let them claim every grant above for that address.

### When the provider sends `email_verified`

If the provider's identity (userinfo) response carries an `email_verified` claim, SVC
honours it through `App\Auth\OAuthAccounts`:

- Native `true` signs in and establishes local email verification. The string
  `"true"` in any case still signs in but establishes no local verification;
- any other value - `false`, `"false"`, `"0"`, `0`, `""`, `null` or anything unrecognised -
  refuses the sign-in with a 403 that tells the person to verify the address with the
  provider. The refusal happens before any write: no account is created, no subject is
  linked, and an existing account's name, address and `email_verified_at` are left as they
  were. No session is started, and the refusal is logged and audited as a failed sign-in.

If the claim is **absent**, SVC keeps the behaviour above and trusts the provider's
address for sign-in, while leaving local email verification null. The grants listed
above still rely on the provider verifying the asserted address; the local timestamp
alone does not change those grant policies.

Before trusting a provider that does not verify address changes, SVC must go further:
require the claim (refuse or leave unverified any sign-in without it) and bind these
grants only to verified addresses.

## Security assumption: only `main` deploys, because the repository settings say so

`tests.yml` (production, Environment `web1`), `deployment-diagnostic.yml` (`web1`)
and `staging-deploy.yml` (`staging`) each run their credentialed
job only for `refs/heads/main`, and `WorkflowCredentialCensusTest` keeps every credentialed job
that way. But workflow files belong to the branch: anyone who can push a branch can edit that
branch's copy, and no test can see it. The control is a repository setting: each of those
Environments' **Deployment branches** must be restricted to `main`, and pushes to `main` to its
maintainers.

`staging-deploy.yml` may deploy an earlier main commit than the one dispatched. The gate
(`scripts/deploy/staging/gate.mjs`) runs from the dispatched main head, before any secret is
exposed, and accepts the commit only if the GitHub compare API reports it as an ancestor of
`main` and the Actions API reports a successful `ci` job in a main push run of `tests.yml` for
it. Both answers are trusted as GitHub gives them to the job's own read-only token.

## Security assumption: unthrottled routes are bounded elsewhere

`RouteThrottleCensusTest` allows a write route with no application throttle only with a
reason. The ones that rest on something outside SVC:

- **Processor webhooks** (`api/webhooks/stripe*`, `api/webhooks/square*`) are never throttled,
  because the processor retries and a 429 would delay or drop a genuine event. An unsigned
  request costs a connection lookup and a signature check before it is refused, so a flood of
  them is bounded only by the web server and the CDN in front of it.
- **Passport's** `oauth/token` (a bare `throttle`, 60 a minute per address),
  `oauth/token/refresh` and `oauth/authorize` approve and deny, and **bherila/auth-laravel's**
  credential and delegated-access routes, keep the middleware their packages give them. SVC adds
  `throttle:credentials` to the package's credential group through
  `bherila-auth.oauth_server.credentials.middleware`.

Guest buckets (`sign-in`, `public-packages`, `oauth-register`, Passport's token endpoint) key on
the client address that `bherila-auth.trusted_proxies` resolves: `X-Forwarded-For` is honoured
only from the configured proxies (Cloudflare's published ranges by default, checked by
`cloudflare-ranges.yml`). A proxy in front of SVC that is not in that list makes every guest
behind it one bucket.

## Accepted risk: a public package's request ceiling is shared by its visitors

The public request form (docs/service-packages.md, PUB-5) takes at most 30 submissions an hour
for one package, whoever sends them, because each accepted one mails the workspace's owners and
admins. One client address may use at most 10 of the 30. Visitors on several addresses can still
reach the ceiling together, and the form then refuses everyone until the hour is over. SVC accepts
that over unbounded mail. A stricter control, such as a challenge or a limit at the CDN, belongs
in front of SVC.

## Security assumption: signed URLs are bearer tokens and `APP_KEY` stays secret

`signed:relative` routes, such as an expense receipt's content, accept any URL signed with
`APP_KEY` until it expires; nothing else checks who presents it. The `local` disk's root
(`storage/app/private`) holds the OAuth signing keys, so it is not served (`serve => false`):
nothing issues temporary URLs for it, and serving it would register signed `GET` and `PUT
storage/{path}` routes over that root.

## Trust assumption: whoever holds a request file's signed URL may use it until it expires

Request files (docs/client-requests.md, "Files") move straight between the browser or agent and
storage. A signed URL is checked by storage alone: it names one object and one method, lasts 15
minutes (`svc.request_files.url_minutes`), and is never stored or logged by SVC. SVC relies on:

- the bucket being private, with no public access or public domain, and its credentials reaching
  that bucket only;
- storage honouring the response type and disposition a signed `GET` carries. They are what keeps
  a client's HTML or SVG from rendering on the storage origin, and the runbook
  (docs/runbooks/request-file-storage.md) checks it before the store is switched on;
- the uploader. An S3-compatible store does not enforce the declared size: completion refuses a
  wrong one. Until an upload's signed `PUT` expires, its holder can also write that object again,
  after completion included.

While streaming video is on (docs/runbooks/request-file-video.md), the same holds for the signed URL
of each segment, in the transcoder's bucket. SVC also trusts what s3-hls-transcoder writes there: it
checks that a record names the file's own key, size and entity tag, and cannot check that the
rendition it points to was made from that file. The transcoder shares one rendition between files
only when their bytes are identical, and nothing else may be able to write to that bucket.

## Trust assumption: every stored instant is UTC, in the app and in the database session

The app writes UTC (`config/app.php` sets `timezone` to `UTC`, and `WorkspaceClock::instant()`
is UTC). MariaDB converts each `TIMESTAMP` through the session's `time_zone`, so the MySQL and
MariaDB connections pin the session to `+00:00` (`config/database.php`) instead of taking the
server's default, which on web1 is `SYSTEM`, the OS clock in Europe/London.

Nothing checks this at runtime. A new connection must set the same `timezone`, and SQL must not
mix `NOW()` or `CURRENT_TIMESTAMP` with workspace-local times. Values stored before the pin were
deliberately not converted; docs/client-management/timestamps.md lists which read off and by how
much.


Billing eligibility ordering uses explicit domain writers, not arbitrary model
or SQL updates. The commit coordinator is the only application/installed-package
`TransactionCommitting` listener and its counter fence is the final lock phase.
Pending event positions are connection/savepoint local; final events and counters
have composite tenant foreign keys. Nullable business pointers publish before
their event parent and therefore cannot carry an immediate FK: `LateWork` refuses
a non-null missing or foreign event. Existing null pointers keep conservative
legacy timestamp semantics. See [the writer and lock inventory](docs/client-management/eligibility-ordering.md).
