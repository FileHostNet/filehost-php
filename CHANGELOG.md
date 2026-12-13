# Changelog

## 1.0.1 (2026-12-13)

- Faster resumable uploads: parts go up in parallel (3, up to 8 on a fast connection) instead of one at a time, all to one address per upload (index in `X-Chunk-Index`).

## 1.0.0 (2026-12-06)

- First public release.
