# Changelog

## 1.0.3 (2026-12-26)

- Upload tokens take videos only unless you ask for every kind of file (`uploadToken(null, null, true)`).

## 1.0.2 (2026-12-19)

- The default address is the API host, `https://api.filehost.net` (was `https://filehost.net`). A `base_url` set to the site still works.

## 1.0.1 (2026-12-13)

- Faster resumable uploads: parts go up in parallel (3, up to 8 on a fast connection) instead of one at a time, all to one address per upload (index in `X-Chunk-Index`).

## 1.0.0 (2026-12-06)

- First public release.
