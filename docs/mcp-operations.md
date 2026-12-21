# MCP operational runbook

This runbook applies to the Streamable HTTP endpoint at `/api/v1/mcp`. It
contains no bearer values, OAuth keys, request bodies, record exports, or
customer data. Preserve those constraints in incident tickets and logs.

## Immediate containment

1. Set `AGENT_API_MCP_ENABLED=false` in both the protected deployment environment
   (`~/.config/svc/deployment.env`) and the selected release's `.env`. Rebuild
   that release's configuration cache with the production PHP binary. Apply
   containment directly; normal deployment requires its authenticated smoke
   checks to pass. Authenticated POST and DELETE requests then
   receive a no-store `503` with `Retry-After: 60`; no server or session is
   constructed. `OPTIONS` remains available for browser preflight. Existing
   sessions cannot recover a capability on a subsequent request.
2. To stop new OAuth metadata discovery, client registration, authorization,
   token exchange, and refresh without invalidating an already-issued bound
   credential, set `AGENT_API_OAUTH_SERVER_ENABLED=false` in both environment
   files and rebuild the selected release's configuration cache. Those issuance
   routes return non-cacheable 404 responses. Normal deployment refuses paused
   OAuth before maintenance; it never turns this containment flag back on.
   This is not credential revocation and does not replace the MCP kill switch.
3. For a single capability, set its named entry in
   `agent_api.mcp_feature_flags` to `false`. The stable feature-flag name in
   `docs/mcp.md` disables its group; the public capability name disables only
   that capability. Both switches must allow execution: an explicit `true`
   never overrides a `false` on the other switch. Deploy and clear configuration
   cache. Do not remove a route or rename a capability during an incident.
4. Preserve only metadata needed for investigation: request ID, UTC timestamp,
   public workspace ID when already known, OAuth client ID, capability name,
   and safe error category. Never copy authorization headers, MCP arguments,
   results, invoice documents, free text, or user email addresses.

## Credential containment

MCP authentication is Passport OAuth, not a separate MCP password or API-key
store. A connector the affected user still controls can disconnect itself
through the authenticated `DELETE /api/v1/connections/{token}` workflow; it
revokes only the calling connection. Otherwise use the emergency revocation
below. Both go through the same revoker (`CredentialRevoker`): one transaction
that locks the access-token rows and revokes their refresh credentials before
the access tokens themselves, and the MCP principal resolver rereads the
persisted access-token row on every request, so a revoked, expired,
wrong-audience, or wrong-client credential is rejected before discovery and
execution.

Do not rotate the OAuth signing keys as a first response: the deployment
workflow deliberately refuses automatic partial key rotation, and a key
rotation is a separate authorization-server incident.

### Emergency revocation of a person's agent connections

For a compromised connector, a lost device, or a person who must be cut off
now, an operator with shell access on the host runs:

```bash
php artisan svc:auth:revoke-connections USER_PUBLIC_UUID --apply
# or only the credentials issued to one OAuth client:
php artisan svc:auth:revoke-connections USER_PUBLIC_UUID --client=OAUTH_CLIENT_ID --apply
```

1. For a suspected client-wide or deployment-wide compromise, first globally
   disable MCP (`AGENT_API_MCP_ENABLED=false`) and stop new issuance and
   refresh (`AGENT_API_OAUTH_SERVER_ENABLED=false`), as under
   [Immediate containment](#immediate-containment). With issuance off, no
   connection can refresh between the revocation and the next request.
2. Name the person by exact public UUID; an internal id, email address or
   partial match is refused (exit 2), and an unknown UUID or client id fails
   (exit 1) without revoking anything. `--client` takes the OAuth client id
   recorded in the audit metadata.
3. The command revokes, in one transaction, every pending authorization code,
   every refresh token (including one whose expired access token Passport has
   already purged) and then every access token the person holds - OAuth and
   MCP connections, operator-issued agent tokens and personal API tokens alike -
   or only those issued to `--client` (in any letter case). A refresh token of
   the person's that records no client and whose access token is gone cannot be
   told apart by client, so a `--client` run revokes it too rather than miss
   it. Rows are revoked, never deleted, so they
   remain for the investigation. Another person's credentials are never
   selected, even for the same client.
4. The auth package's durable lineage guard serializes revocation with
   authorization-code, access-token and refresh-token persistence on Passport's
   connection. A grant already validated before revocation cannot persist a live
   replacement, even after an arbitrarily long pause. OAuth refuses it with
   `invalid_grant`; it does not return a new dead credential. A fresh
   authorization after revocation is allowed immediately, although issuance
   stays off during containment until the operator deliberately enables it.
   Self-disconnect through `connections.revoke` ends only that connection's
   lineage and every tracked rotation; same-client sibling connections survive.
   The guard is stored in database tables, so cache outages/flushes do not lift
   it. Database failure fails the revocation rather than claiming success.
5. It prints one JSON line, for example
   `{"access_tokens":2,"refresh_tokens":1,"authorization_codes":0,"unattributed_refresh_tokens":0}`,
   and logs `agent_token.revoked` with `actor: console`, the person's public
   UUID, `selection: connections`, the client id when given, the counts and
   SHA-256 fingerprints of the revoked access-token ids. It prints and logs no
   bearer value, token id or email address.
6. `unattributed_refresh_tokens` counts live refresh tokens, anyone's, that no
   revocation by person can reach: issued before refresh tokens recorded their
   owner, with their access token since purged. The
   `2026_10_18_120000_backfill_oauth_refresh_token_owners` migration records
   the owner of every such token whose access token still exists, so this is
   normally zero. If it is not and the compromise could involve one of them,
   turn OAuth issuance off (step 1; the command refuses `--unattributed`
   otherwise, since old unattributed rows cannot name an owner safely) and rerun with `--unattributed`.
   Issuance must be off on the serving tier, deployed and with its
   configuration cache cleared, not only in the shell running the command:
   the command can check only its own process's configuration, so an
   `AGENT_API_OAUTH_SERVER_ENABLED=false` set just for the CLI passes the
   check while the web servers keep refreshing. Confirm that
   `/.well-known/oauth-authorization-server` answers 404 first. It
   revokes every one of them, for whoever holds it, reports `unattributed_refresh_tokens_revoked`, and logs
   `agent_token.unattributed_refresh_tokens_revoked`. Their connectors must
   authorize again.
7. Run it again. It is idempotent, and a second run reporting zeros confirms
   nothing was minted in between. Then re-enable issuance and MCP as described
   under [Recovery and rollback](#recovery-and-rollback); the person reconnects
   through a fresh consent.

The finance integration's Sanctum tokens are a separate credential store and
are not touched; revoke those by name with `svc:auth:revoke-token` (see
`docs/finance-api.md`).

## Recovery and rollback

Production deploys use a dedicated cPanel account and an account-specific SSH key.
The stable application directory is `~/svc-laravel`; `~/public_html` points to its
`public` directory. That primary webroot is provisioned once outside the release
action; stable-directory activation preserves its target without replacing it.
Account-specific configuration is stored under `~/.config/svc`.
Absolute runtime paths and database ownership must be verified when moving accounts;
preserve application and OAuth keys rather than regenerating them.

`retain-releases: '0'` keeps prior code during the deployment and any recovery,
then removes inactive code once finalization proves the selected application is
serving. Incomplete transactions and persistent storage are preserved. To roll back
after a completed deployment, redeploy a previously verified source commit.

1. Confirm the affected capability's feature flag remains false while the
   incident is investigated.
2. Reproduce only with synthetic `.test` data and a short-lived test OAuth
   credential. Run `scripts/mcp-smoke-ci.sh`; it creates its own ephemeral
   Passport keys and synthetic workspace.
3. Ship a fix as a stacked commit on the MCP PR. Run focused tests and static
   analysis, then rely on the concurrent hosted CI gates for the exact pushed
   head. Do not merge or deploy a head whose MCP smoke, MariaDB, CI,
   data-safety, or security gates are incomplete.
4. Re-enable the capability first for its reviewed cohort/feature flag, verify
   discovery and direct-call denial behavior, then remove the containment flag.
   Global MCP enablement is last.

The v0.11 adoption adds nullable `oauth_clients.scopes` and
`oauth_refresh_tokens.resource_uri` columns through an idempotent, no-op-on-
rollback migration. Roll back application code/configuration using the normal
deployment mechanism; leaving those nullable columns in place is safe. Do not
delete OAuth rows merely to recover the endpoint.

## v0.11 deployment and legacy-client cutover

1. Deploy the code and run the normal migration step before accepting OAuth
   traffic. Confirm `oauth_clients.scopes`, `oauth_auth_codes.resource_uri`,
   `oauth_access_tokens.resource_uri`, and `oauth_refresh_tokens.resource_uri`
   exist. The migration preserves SVC's pre-existing columns.
2. Confirm `AGENT_API_OAUTH_SERVER_ENABLED=true` and clear the configuration
   cache. Verify authorization-server and protected-resource metadata before
   attempting registration.
3. Existing dynamic clients with a null `oauth_clients.scopes` value are
   deliberately unusable for new authorization. Do not backfill a guessed or
   catalog-wide ceiling. Re-register the client and obtain fresh user consent.
4. Treat connections issued before v0.11 as requiring re-authorization.
   Legacy refresh tokens have no independent resource binding, and legacy
   access tokens generally lack the signed issuer/audience/resource claims;
   both fail closed. An access token continues only when its database binding
   and signed claims pass the route-specific expected-resource check.
5. Run `scripts/mcp-smoke-ci.sh`, then the authenticated deployment smoke. The
   smoke credential issuer establishes the resource before Passport signs the
   JWT; never patch `resource_uri` after token issuance.

A manual `passport:purge` with Passport's defaults can delete an expired or
revoked access-token row while its longer-lived refresh credential remains
valid; the scheduled purge never does (see [Token retention](#token-retention)).
Because a legacy refresh row may record neither owner nor client, dynamic-client
pruning conservatively defers all deletions while any such active, unattributed
refresh credential exists. This favors connection continuity over cleanup;
pruning resumes after the credential expires or is revoked.

## Token retention

The scheduler runs `passport:purge --expired --hours=744` daily
(`routes/console.php`; the deployment's one `schedule:run` cron line runs it, no
queue worker is involved). It deletes access tokens, refresh tokens and
authorization codes 31 days after their own expiry, revoked or not, which
removes the rows each deployment smoke mints and revokes.

It is deliberately not Passport's default (revoked rows at any age, expired rows
after a week):

- An access token, revoked or merely expired, can be the only record of who
  holds a live refresh token issued with it. Revocation by person
  (`svc:auth:revoke-connections`) and the owner backfill find a legacy refresh
  token through that row; deleting it turns the token into one of the
  `unattributed_refresh_tokens`, and any such token defers every dynamic-client
  prune. Refresh tokens live 30 days, so 744 hours (30 days and one spare) past
  an access token's expiry every refresh token issued with it has expired too.
  A test fails if the refresh lifetime grows past the retention.
- Revoked rows are evidence: a revocation keeps them for the investigation, and
  the purge leaves them for 31 days past expiry.

The durable guard tables (`oauth_credential_revocations`,
`oauth_credential_lineages`, `oauth_credential_members`) are independent of
Passport's purgeable rows. Do not purge these tables or remove their completion
marker. They retain credential IDs and owner/client associations, never bearer
secrets. Their migration deliberately preserves them on rollback. Keep
`passport:purge --expired --hours=744` and dynamic-client pruning unchanged.

### Durable revocation rollout (#474)

SVC uses the released `bherila/auth-laravel` v0.27.0 (`^0.27.0`, exact
reference committed in `composer.lock`). Normal deployments pause new HTTP
issuance through the action's maintenance step and drain Artisan before
migration, then resume HTTP when the selected release is served. A coordinated web-grant
drain is not required: late old-process credentials stay unregistered and
require fresh authorization. The migration registers existing identifiable
code/access/refresh rows in bounded batches, including attributable refreshes
whose access rows were already purged, at sequence zero. It records completion
once and never enrolls later rows on replay. New package repositories register
all subsequent credentials atomically with persistence. SVC enables the guard
in `bherila-auth.oauth_server.revocation.enabled`.

Do not set the OAuth flag to false as a normal deployment step. Read-only
preflight requires the incoming `deployment.env` to contain exactly one explicit,
literal enabled OAuth setting (`true`, `(true)` or `1`, case-insensitive) and
requires live OAuth metadata to return 200 JSON before maintenance or cron pause.
Missing, duplicate, interpolated, disabled or ambiguous settings are refused;
configuration contents and parser errors are never printed. An operator's
deliberate shutdown stays unchanged. Resolve the incident and restore the
intended configuration before retrying a normal deploy.

Once the new release is serving, live verification checks OAuth immediately,
then issues the smoke credentials, runs all authenticated MCP checks and revokes
them. There is no wait for a person to edit configuration during deployment.
Late unregistered old-process grants require fresh authorization. Check the
website integration and any affected clients after a guard upgrade.

An older process's late, unregistered writes are refused by the new guard,
rather than adopted as a new connection. Unknown legacy owners/clients also
require fresh authorization. Rotations completed before registration cannot be
reconstructed; each existing access/refresh family is registered independently.
Serve the new repositories/revoker through the selected release before resuming HTTP.
Containment continues to start by turning issuance off; no cache fence or
application refresh-token decoder remains.

### Deployment failures and recovery

A failed deploy reports the selected release, commit and state, and probes `/`
in its Actions summary. `/up` is exempt from Laravel maintenance and can return
200 while the site returns 503; it does not prove restored service. Monitoring
must also probe a normal route (the external monitor uses `/__status-probe`,
which returns 404 when serving and 503 in maintenance).

Before database risk, the action restores the prior serving and cron state.
After database risk, the workflow's `failure-policy: rollback` restores the
retained prior code and scheduler entries and verifies that prior release is
serving. Database changes are not rolled back: migrations must preserve prior-code
compatibility. If rollback cannot prove safe restoration, maintenance and recovery
evidence remain for the operator. A retry refuses an app already in maintenance;
it does not silently run `artisan up`.

1. Read the failed run and identify its exact selected release/commit and the
   migration outcome. Resolve a failed or partially applied migration before
   serving any code; do not assume the prior release is schema-compatible.
2. Confirm the finalizer's exact selected release and serving state. If rollback
   succeeded, leave the restored prior release serving, correct the failure and
   redeploy the reviewed candidate. If restoring OAuth after containment, update
   both environment files and rebuild the selected release's configuration cache
   with the production PHP binary. Deployment never changes an operator's
   containment flag automatically.
3. If automatic restoration failed and maintenance remains, verify schema
   compatibility and the exact selected code before any explicit restoration.
   `recovery-release-id` resumes an interrupted transaction/lock through the
   reviewed recovery path; it is not permission to bypass maintenance or serve
   an unverified release. Require an operator decision before manual `artisan up`.
4. Require `Committed healthy release` for the exact retry, authenticated MCP
   smoke success, exactly one canonical scheduler cron line, `/` 200, `/login`
   302 and OAuth discovery 200 JSON. Check affected clients for reauthorization.

## Per-endpoint resources and provider identity cutover

1. Run the normal migration step. It adds nullable `provider_subject` and
   `provider_generation` columns to the Passport code, access-token and
   refresh-token tables (plus an indexed `oauth_refresh_tokens.provider_user_id`)
   and to `personal_access_tokens`, all on their own tables' connections.
2. MCP is now its own resource, `APP_URL/api/v1/mcp`. Connectors holding tokens
   bound to `APP_URL/api/v1` are refused by the MCP endpoint and authorize again
   once; tell connector users before deploying. REST tokens are unaffected. The
   deployment smoke issues MCP-bound credentials and expects the MCP endpoint as
   the discovered resource.
3. Provider identity enforcement stays off until
   `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=true`. Before enabling it: confirm the
   identity provider's status endpoint answers for this application's client
   credential, keep a lock-capable cache store shared by every web worker (the
   database store qualifies; `BHERILA_AUTH_PROVIDER_IDENTITY_CACHE_STORE` overrides
   the default store), and reissue the finance integration's Sanctum tokens for
   provider-bound users. Sign-ins after this deploy record their login generation
   even while enforcement is off; sessions and credentials from before it are asked
   to sign in or authorize again once enforcement is on.
4. Clear the configuration cache after changing the switch. With it on, an
   unavailable provider answers `503` with `Retry-After` and keeps sessions and
   tokens. Until the cutover is recorded (step 5), turning the switch off again
   restores the previous behaviour without any data change.
5. Once enforcement is verified in production, record the cutover once on the
   host: `php artisan bherila-auth:provider-identity-cutover record`. From then on
   enforcement stays on even if the switch is false, so a rollback or a stale
   `deployment.env` cannot quietly turn it off. Every deploy runs
   `bherila-auth:provider-identity-cutover check` in `scripts/deploy/post-deploy.sh`
   and stops a candidate whose switch is off or whose provider client is
   incomplete. `status` shows the state; `withdraw` is the only way back, for
   leaving the provider on purpose, never for an outage. After restoring the
   database from a backup taken before the cutover, record it again. See
   auth-laravel's `docs/provider-identity-cutover.md`. Every credential path and how
   enforcement treats it is in [provider identity enforcement](provider-identity.md).

## Security release checks

Before publishing an MCP head, run `composer audit --no-interaction` and
`pnpm audit --prod --audit-level=high` against the checked-in locks. Treat a
new advisory as a release blocker until it is upgraded, removed, or has a
documented, reviewed exception. Run the disclosure scan as part of the same
candidate checks; do not paste its findings into an issue because matched
values are intentionally redacted.

## Monitoring and alerts

The deployment dashboard is named **SVC MCP Safety**. Its application telemetry
is the metadata-only `mcp.capability.executed` audit event and matching
`McpCapabilityInvoked` event. Its HTTP-status panel uses aggregate deployment
request metrics for the MCP route, never bodies or headers. Permitted event
dimensions are `capability`, `rate_limit_bucket`, `audit_classification`,
`outcome`, `duration_ms`, and request ID. Do not index or display arguments,
results, headers, account IDs, user email addresses, raw credential IDs, or
token values. Credential and client fingerprints are for investigated,
access-controlled correlation only; they are not dashboard dimensions.

The dashboard has these panels, grouped by capability and five-minute window:

| Panel                            | Signal                                                                               | Initial alert                                                                                                                                  |
| -------------------------------- | ------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| Invocations                      | Count of `mcp.capability.executed`                                                   | No alert; use as the denominator for rate alerts.                                                                                              |
| Authentication and authorization | Requests rejected by the MCP route, plus `outcome=error`                             | Page the on-call owner when the error rate exceeds 5% and at least 20 MCP requests occur in five minutes.                                      |
| Availability guards              | `rate_limit_unavailable`, `concurrency_unavailable`, and `result_too_large` outcomes | Page immediately for any limiter/concurrency backend unavailability; create a ticket for repeated result-size rejections (five in 15 minutes). |
| Saturation                       | `rate_limited` and `concurrency_limited` outcomes                                    | Alert the service owner when either exceeds 2% of calls and there are at least 20 calls in five minutes.                                       |
| Latency                          | p50/p95 `duration_ms`                                                                | Alert the service owner when p95 exceeds 5 seconds for 10 minutes, with at least 20 calls in the window.                                       |
| Audit/metrics delivery           | `mcp.capability.metrics_unavailable` log events                                      | Page immediately: visibility is degraded even though capability requests remain safely available.                                              |
| Configuration                    | Global MCP and per-capability feature-flag state                                     | Alert on every change; link the change to its deployment, request ID if applicable, and the containment runbook.                               |

The thresholds are initial deployment defaults. Tune them only from aggregate,
payload-free production observations and retain the previous threshold and
rationale in the deployment change record. Audit and metrics sink failures are
deliberately non-fatal to MCP callers and contain no payload fallback; monitor
those sinks through the deployment platform.

Proposal writes are nested behind `AGENT_API_PROPOSAL_WRITES_ENABLED=false` and
`AGENT_API_WRITES_ENABLED`. Switching either off removes
create/send/accept/decline/withdraw from MCP discovery and REST, and from
advertised write/accept capabilities. Reads remain available with
`proposals:read`. As with other shared actions, the authenticated website
continues to operate through its established routes. Enable only after proposal
revision migrations and the required validation gates pass.

Service package writes are nested behind `AGENT_API_PACKAGE_WRITES_ENABLED=false`
and `AGENT_API_WRITES_ENABLED`, and the package operations exist at all only while
`SVC_SERVICE_PACKAGES_ENABLED` is on: switched off, their routes and tools are not
registered and the served OpenAPI document leaves them out. Switching a write
switch off removes create/update/publish/retire, the sign-up request decisions
(approve/decline/erase), `enrollments.activate` and scheduling or cancelling a
move to a new version (`package_migrations.schedule`, `package_migrations.cancel`)
from MCP discovery and REST while `packages.list`, `packages.get`,
`package_requests.list`, `package_requests.get`, `enrollments.list`,
`enrollments.get`, `package_migrations.preview`, `package_migrations.list`,
`package_migrations.get` and the client side's `client_services.list` and
`client_services.get` remain for `packages:read`.
The cancellation decisions (`cancellation_requests.approve`,
`cancellation_requests.decline`, `agreements.schedule_end` and
`agreements.undo_scheduled_end`) sit behind `AGENT_API_CLIENT_WRITES_ENABLED`
instead, beside `agreements.terminate`, and also exist only while
`SVC_SERVICE_PACKAGES_ENABLED` is on; `cancellation_requests.list` and
`cancellation_requests.get` remain for `billing:read`.
