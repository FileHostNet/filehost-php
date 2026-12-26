# Changelog

## 1.0.4 (2026-12-26)

- `embedUrl()` points to the site. With the default address it pointed to the API host, where there is no player.
- `upload()` returns the file's row (`download_url`, `protected_embed`, `type` and so on) for every size. For resumable uploads `status` is now 200, as for small ones.
- Finishing a large upload is asked for up to 15 minutes while the server is still working on it or cannot be reached.
- Sending a file has no limit on the whole time any more, only on standing still.
- Calls that must not run twice (direct upload, copy, new folder, remote upload) are no longer repeated after a network error or timeout.
- A full encoding queue is waited for (`queue_timeout`, up to 1 hour by default) instead of failing. Longer `Retry-After` times are kept: nothing is tried earlier than the server asks.
- The API key is no longer sent to the upload hosts that take parts with their own token, and parts go to the fallback address when the first cannot be reached.
- New: `cancelUpload()` with the `on_start` option, and `type` 'file' for listing, searching and folders of files that are not videos.
- `remoteSlots()` returns `total_slots` and `used_slots` and the remote actions return the server's message (they returned nothing).
- `waitUntilReady()` returns at once for a file that is not a video and throws at once when processing failed.
- Works without the fileinfo extension. A missing or unreadable file is named before any request. Small uploads report progress 0 and 100%.

## 1.0.3 (2026-12-26)

- Upload tokens take videos only unless you ask for every kind of file (`uploadToken(null, null, true)`).

## 1.0.2 (2026-12-19)

- The default address is the API host, `https://api.filehost.net` (was `https://filehost.net`). A `base_url` set to the site still works.

## 1.0.1 (2026-12-13)

- Faster resumable uploads: parts go up in parallel (3, up to 8 on a fast connection) instead of one at a time, all to one address per upload (index in `X-Chunk-Index`).

## 1.0.0 (2026-12-06)

- First public release.
