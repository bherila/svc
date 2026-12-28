---
name: configure-svc
description: Set up or change the configuration of an SVC deployment - feature switches, client requests, file storage on R2 or Garage, streaming video, mail, payments and agent access. Use when the user asks to install, configure, turn on, turn off or troubleshoot a setting or feature of SVC on a server or a local copy. Not for changing SVC's code.
---

# Configure an SVC deployment

Paths here are relative to the SVC repository root. The runbooks and guides hold the details; this
skill says which one to use, in what order, and what must not go wrong. Read the one for the
feature before changing anything, and follow it where the two differ.

## Rules

- **Change only what was asked.** Every feature is off until switched on. Report other switches you
  notice; do not flip them.
- **Ask before each change to a live deployment**: name the setting, the old and new value, and how
  to undo it. Editing a local copy needs no such question.
- **Never read a secret into the conversation.** Do not `cat` an env file, and do not run
  `php artisan config:show` on `filesystems`, `services`, `mail`, `database` or `app`: it prints
  keys. Let the user put secrets in the file themselves, or have a command on the host write them
  without showing them.
- Never commit an env file, a bucket name, a host or a key. This repository is public.
- Never copy production data or keys into another environment.

To see which settings a file has, without their values:

```bash
grep -oE '^[A-Z][A-Z0-9_]*=' .env | sort | uniq -d   # set twice: fix these first
grep -oE '^SVC_[A-Z0-9_]*=' .env | sort
```

## Where settings live

`.env.example` lists the settings with a comment on each. `config/svc.php` and
`config/filesystems.php` are what reads them.

- **Local copy:** `.env`. Setup is in `README.md`, "Local development".
- **The cPanel deployment:** `~/.config/svc/deployment.env` is the source, and every deploy installs
  it. The running release has its own `.env`. A change takes effect at the next deploy; to apply it
  now, make the same edit in both files and rebuild the running release's configuration cache with
  the deployment's PHP: `php artisan config:cache`. Changing only the release's `.env` is undone by
  the next deploy. Keep the file's mode at 0600, or the next deploy refuses it. Do not edit while a
  deploy is running: it may already have copied the old file, and its release would then go live with
  the old value. Wait for it, and check the setting on the release that serves the site afterwards.
- `AGENT_API_OAUTH_SERVER_ENABLED` must stay in `deployment.env` exactly once and on, or deploys are
  refused.
- Nothing runs a queue worker, and none is needed. The scheduler (`schedule:run`, every minute) must
  run: video checks, upload repair and reminders depend on it.
- Staging may not exist yet: `docs/runbooks/staging.md` gives its status. Where a runbook says "on
  staging" and there is none, tell the user, and agree where to test before touching the live site.

## Which guide for which feature

| Feature | Main switch or settings | Guide |
| --- | --- | --- |
| Client requests | `SVC_CLIENT_REQUESTS_ENABLED` | `docs/client-requests.md` |
| Files on requests | `SVC_REQUEST_FILES_ENABLED`, `SVC_REQUEST_FILES_*` | `docs/runbooks/request-file-storage.md` |
| Streaming video | `SVC_REQUEST_VIDEO_HLS_ENABLED`, `SVC_REQUEST_VIDEO_*` | `docs/runbooks/request-file-video.md` |
| Service packages | `SVC_SERVICE_PACKAGES_ENABLED` | `docs/service-packages.md` |
| Sign-in and identity | `OAUTH_*` | `docs/provider-identity.md` |
| Agent and MCP access | `AGENT_API_*` | `docs/mcp.md`, `docs/mcp-operations.md` |
| Stripe | keys on each workspace's Payments page | `docs/client-management/stripe-billing.md` |
| Square | `SQUARE_*` | `docs/square-status.md` |
| Mail | `MAIL_*`, `MAILER_DSN`, `BREVO_WEBHOOK_TOKEN` | `README.md`, "Invoice delivery status" |

Checks that print no secrets: `php artisan svc:stripe:status --format=json`, and the same for
`svc:brevo:status`, `svc:square:status` and `svc:storage:status`. The last one is about SVC's own
attachments, not the request files bucket.

## Streaming video, from nothing

Each step needs the one before it. Stop at a failed check; do not switch on the next step to see
whether it helps.

1. **Client requests.** `SVC_CLIENT_REQUESTS_ENABLED`. Files and video do not exist without it. Tell
   the user that it shows request pages to workspaces and their clients, so it is their decision.
2. **The files bucket.** Follow `docs/runbooks/request-file-storage.md` to its end. Choose the store
   before anyone uploads: files do not move from `local` to `s3` later.
   - Run its test suite from a checkout with development dependencies, not on the server, and only
     against an empty bucket whose name ends in `-test`.
   - If the check that storage serves a file as the type SVC asks for fails, stop. That provider
     must not be used.
3. **The output bucket and the transcoder.** `docs/runbooks/request-file-video.md`, steps 1 and 2.
   Running the worker is covered by the `configure-transcoder` skill in
   [s3-hls-transcoder](https://github.com/bherila/s3-hls-transcoder). If a worker already runs for
   another application, add SVC to it as one more bucket pair rather than starting a second.
4. **SVC's video settings**, with the switch still off, then the runbook's condition for turning it
   on. The release that runs, and the one a failed deploy would go back to, must both include
   streaming video. The cPanel deployment discards the old release once the new one is proven, so
   there this holds as soon as one deploy with the feature has finished.
5. **Switch on**, rebuild the configuration cache, and go through the runbook's checklist in a
   browser. Videos uploaded earlier get no stream, so test with a new upload.

### Checking a bucket without its keys

CORS mistakes look like a failed upload with no useful message. Ask the bucket the browser's own
question, with SVC's exact address as the origin:

```bash
curl -s -o /dev/null -D - -X OPTIONS "$ENDPOINT/$BUCKET/probe" \
  -H 'Origin: https://svc.example.test' \
  -H 'Access-Control-Request-Method: PUT' \
  -H 'Access-Control-Request-Headers: content-type' | grep -iE '^HTTP|^access-control'
```

It must answer 200 or 204 and allow that origin, the method and `content-type`. For the output
bucket ask for `GET` and `range`. With another origin it must be refused.

Then check that both buckets are private. A bucket that refuses to list its files can still hand one
to anybody who has its address, so ask for a real object. Have the user put a disposable file in the
bucket, then ask for it, and for the list, with no credentials:

```bash
curl -s -o /dev/null -w '%{http_code}\n' "$ENDPOINT/$BUCKET/privacy-check.txt"
curl -s -o /dev/null -w '%{http_code}\n' "$ENDPOINT/$BUCKET/"
```

Both must be refused (401 or 403; a 404 proves nothing, because the file may be missing). Also have
the user confirm in the provider's own settings that the bucket has no public address, custom domain
or website: those are separate from `$ENDPOINT` and this request does not see them. Do not switch
files or video on until all of this holds, and have the user delete the file afterwards.

### When something is wrong

| What is seen | Look at |
| --- | --- |
| Every upload fails in the browser | CORS on the files bucket; on Garage, `content-type` in lowercase |
| Large uploads fail at the end | `ETag` in the bucket's exposed headers |
| Missing files reported as an error | The key cannot list the bucket |
| SVC refuses the store | A missing `SVC_REQUEST_FILES_*` setting, or a stale configuration cache |
| A video stays "being prepared" | Is the worker running, is its prefix `workspaces/`, and what is in its log |
| It is prepared but never plays | CORS on the output bucket, and HLS encryption, which must be off for SVC |
| No stream for an old video | Expected: it was uploaded before the switch |

`php artisan svc:requests:check-videos` lists the videos still waiting and changes nothing.
`php artisan config:show svc.request_files` and `svc.request_videos` show what the running
configuration says, and hold no keys.

## When done

Tell the user what was changed and where, which checks passed, which were not run and why, and the
setting that turns it off again. A setting that was written but not checked is not done.
