# Runbook: request files on a bucket

Files on client requests can live on an S3-compatible bucket: Cloudflare R2, or a self-hosted
Garage. Browsers and agents then send and fetch the bytes directly, through signed URLs, and SVC
only signs and records. Which provider it is, is configuration only.

Request files stay off until `SVC_REQUEST_FILES_ENABLED` is on (client requests must be on too),
so a bucket can be set up and checked first. Files do not move between stores: choose the store
before anyone uploads.

## 1. Make the bucket

- A bucket for request files alone, private: no public access, no public domain.
- An access key limited to that bucket, able to list, read, write and delete, and nothing else.
  Without the right to list, S3 answers "forbidden" instead of "not found" for a missing object,
  and SVC reports an error.
- No versioning, or deleted files are kept.
- No encryption with your own or a KMS key. Uploads still work, but an interrupted one sends its
  parts again, because SVC cannot recognise them.
- Always `https`. The page's security policy only lets a browser talk to an `https` bucket.

## 2. Allow the browser (CORS)

Replace the origin with SVC's own address:

```json
[
    {
        "AllowedOrigins": ["https://svc.example.test"],
        "AllowedMethods": ["GET", "HEAD", "PUT"],
        "AllowedHeaders": ["content-type"],
        "ExposeHeaders": ["ETag", "Retry-After"],
        "MaxAgeSeconds": 3600
    }
]
```

`ETag` must be exposed: the browser needs it to finish a large upload. Keep `content-type` in
lowercase: Garage compares header names exactly, browsers send them in lowercase, and it refuses
every upload otherwise. On R2, paste this in the
bucket's CORS policy. On Garage, send the same rules with `aws s3api put-bucket-cors`, wrapped as
`{"CORSRules": [...]}`.

## 3. Clean up unfinished uploads

Add a lifecycle rule that aborts incomplete multipart uploads after 7 days. SVC aborts its own after
48 hours (`svc:requests:repair-uploads`, from the scheduler); the rule is a backstop. Do not make
it shorter than 2 days, or it can cut off an upload that is still going.

## 4. Configure SVC

| Variable | Cloudflare R2 | Garage |
| --- | --- | --- |
| `SVC_REQUEST_FILES_STORE` | `s3` | `s3` |
| `SVC_REQUEST_FILES_ENDPOINT` | `https://ACCOUNT_ID.r2.cloudflarestorage.com` | your S3 endpoint |
| `SVC_REQUEST_FILES_REGION` | `auto` | `garage`, or the `s3_region` you set |
| `SVC_REQUEST_FILES_PATH_STYLE` | `false` | `true` |
| `SVC_REQUEST_FILES_BUCKET` | the bucket | the bucket |
| `SVC_REQUEST_FILES_KEY`, `SVC_REQUEST_FILES_SECRET` | the access key | the access key |

Cache the configuration again afterwards. SVC refuses the store while any of these is missing.

## 5. Check it

First run the test suite against a second, empty bucket on the same provider. Its name must end in
`-test`: the suite writes and deletes objects, and aborts every unfinished upload there.

```bash
SVC_TEST_S3_ENDPOINT=... SVC_TEST_S3_REGION=... SVC_TEST_S3_BUCKET=...-test SVC_TEST_S3_KEY=... SVC_TEST_S3_SECRET=... php artisan test --configuration=phpunit.object-storage.xml
```

It proves signing, uploads in parts, resuming, and that storage serves a file as the type SVC asks
for and not the one it was uploaded with. **Do not switch the store on if that last check fails**:
a client's HTML could then render on the storage address. CI runs this suite against Garage on
every change; R2 has to be checked by hand, because CI reaches no real bucket.

Then switch request files on in staging and, in a browser:

- [ ] upload a small file and one over 100 MB;
- [ ] reload during the large one, resume it, and see only the missing parts sent;
- [ ] preview an image and a video, and seek in the video;
- [ ] download an `.html` file and see it saved, not opened.
