# Runbook: streaming video for request files

Videos on client requests can also play as adaptive streams, made by
[s3-hls-transcoder](https://github.com/bherila/s3-hls-transcoder) from the request files bucket. SVC
is off this path until `SVC_REQUEST_VIDEO_HLS_ENABLED` is on. How it works is in
[client requests](../client-requests.md), "Previews and video".

Request files must already be on a bucket ([its runbook](request-file-storage.md)); the transcoder
cannot read SVC's local storage. A video uploaded before the switch keeps playing as it does today,
or stays a download: it gets no stream.

## 1. Make the output bucket

- A second bucket, private: no public access, no public domain. The transcoder refuses to write to
  the bucket it reads.
- A key for SVC that can **read** this bucket and nothing else.
- A key for the transcoder that can list and read the request files bucket, and list, read, write
  and delete in this one.

Its CORS policy, with SVC's own address:

```json
[
    {
        "AllowedOrigins": ["https://svc.example.test"],
        "AllowedMethods": ["GET", "HEAD"],
        "AllowedHeaders": ["range"],
        "MaxAgeSeconds": 3600
    }
]
```

## 2. Run the transcoder

It runs on a host of its own with ffmpeg, on a schedule or as a loop; its README says how. For SVC:

| Setting | Value | Why |
| --- | --- | --- |
| `SOURCE_PREFIX` | `workspaces/` | Where request files live, with the slash |
| `CLEANUP_DELETED_SOURCES` | `true` | Removes a stream after its file is deleted; off by default |
| `ERROR_TOMBSTONES` | `true` (its default) | Lets SVC say a video cannot be played, rather than wait |
| HLS encryption | off | SVC does not serve its keys, so an encrypted stream does not play |

A worker that already serves another application can serve SVC too: add a bucket pair to its
`BUCKETS_CONFIG` with `source.prefix` set to `workspaces/`, and `"hlsEncryption": "off"` if the
worker encrypts by default. The cleanup setting is one for the whole worker, so turning it on for
SVC turns it on for every application there.

How often it runs is how long a new video waits. SVC asks storage when someone opens the video, and
every ten minutes.

## 3. Configure SVC

| Variable | Value |
| --- | --- |
| `SVC_REQUEST_VIDEO_BUCKET` | the output bucket |
| `SVC_REQUEST_VIDEO_KEY`, `SVC_REQUEST_VIDEO_SECRET` | SVC's read-only key |
| `SVC_REQUEST_VIDEO_ENDPOINT`, `_REGION`, `_PATH_STYLE` | only if they differ from the request files bucket's |
| `SVC_REQUEST_VIDEO_HLS_ENABLED` | `true` |

Cache the configuration again afterwards.

Turn it on only after a release with this feature has been deployed with it off, and the one before
that is no longer what a rollback would restore. The cPanel deployment discards the old release once
the new one is proven, so there one finished deploy is enough. Videos uploaded from then on have an
extension on their object key, which an older release refuses: it could not preview, download or
clean them up.

## 4. Check it

On staging, in a browser:

- [ ] upload a `.mov`, open it, and see it say it is being prepared;
- [ ] leave it open while the transcoder runs, and see it start by itself, then seek;
- [ ] open the same video on an iPhone;
- [ ] delete the file and see that it no longer plays;
- [ ] after the transcoder's next run, see its stream gone from the output bucket.

`php artisan svc:requests:check-videos` lists the videos still waiting, without asking storage. One
that waits for hours means the transcoder is not reaching it: check `SOURCE_PREFIX` and its log.

To turn it off, set `SVC_REQUEST_VIDEO_HLS_ENABLED=false`. Files keep playing as they did before, and
nothing in either bucket needs changing.
