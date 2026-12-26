<?php

/**
 * Official PHP client for the FileHost.net API.
 *
 * One file, PHP 7.4+ with the cURL extension, no Composer needed:
 *
 *   curl -o FileHost.php https://filehost.net/sdk/php
 *
 *   require 'FileHost.php';
 *   $fh = new FileHost\Client('YOUR_API_KEY');          // or set FILEHOST_API_KEY
 *   $video = $fh->upload('movie.mp4', ['title' => 'My movie']);
 *   print_r($fh->fileInfo($video['file_code']));
 *
 * Reference: https://filehost.net/api-docs (Markdown: /api-docs.md, OpenAPI: /openapi.json)
 * License: MIT
 */

namespace FileHost;

class FileHostException extends \RuntimeException
{
    /** @var int HTTP status, 0 for network errors */
    public $status;
    /** @var mixed decoded answer */
    public $body;
    /** @var int|null seconds from Retry-After */
    public $retryAfter;

    public function __construct(string $message, int $status = 0, $body = null, ?int $retryAfter = null)
    {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->body = $body;
        $this->retryAfter = $retryAfter;
    }
}

class Client
{
    const VERSION = '1.0.4';
    /** Files above this size go through the resumable (chunked) upload. */
    const CHUNKED_THRESHOLD = 67108864;
    /** Parts of a resumable upload sent at once: at least, and at most on a fast line. */
    const CHUNK_PARALLEL = 3;
    const CHUNK_PARALLEL_MAX = 8;
    /** Longest Retry-After waited for; a longer one is thrown, with retryAfter, for the caller to decide. */
    const MAX_RETRY_WAIT = 300;
    /** A finished upload is asked for this long while the server works on it or cannot be reached. */
    const FINISH_WAIT = 900;

    /** @var string */
    private $apiKey;
    /** @var string */
    private $baseUrl;
    /** @var int */
    private $timeout;
    /** @var int */
    private $maxRetries;
    /** @var float seconds, the unit of the pauses between retries */
    private $retryDelay;
    /** @var array<string, string> rate limit headers of the last answer */
    public $rateLimit = [];

    /**
     * @param array{base_url?: string, timeout?: int, max_retries?: int, retry_delay?: float} $options
     */
    public function __construct(?string $apiKey = null, array $options = [])
    {
        $this->apiKey = (string) ($apiKey ?: getenv('FILEHOST_API_KEY'));

        if ($this->apiKey === '') {
            throw new \InvalidArgumentException('An API key is required (Settings > API on filehost.net, or FILEHOST_API_KEY).');
        }

        $this->baseUrl = rtrim((string) ($options['base_url'] ?? (getenv('FILEHOST_BASE_URL') ?: 'https://api.filehost.net')), '/');
        $this->timeout = (int) ($options['timeout'] ?? 60);
        $this->maxRetries = (int) ($options['max_retries'] ?? 3);
        $this->retryDelay = (float) ($options['retry_delay'] ?? 1);
    }

    public function url(string $path, array $params = []): string
    {
        // On the API host (api.filehost.net) the paths have no /api prefix.
        if (!preg_match('~^https?://~', $path) && preg_match('~^https?://api\.~i', $this->baseUrl)) {
            $path = (string) preg_replace('~^/api(?=/)~', '', $path);
        }

        $url = preg_match('~^https?://~', $path) ? $path : $this->baseUrl . $path;
        $params = self::clean($params);

        return $params ? $url . (strpos($url, '?') === false ? '?' : '&') . http_build_query($params) : $url;
    }

    /**
     * One HTTP request. Retries on 429/503 and, unless $repeat is false (a call that must not run
     * twice), on network errors, timeouts and gateway errors. Returns the decoded JSON.
     *
     * @param mixed $body string, or an array for multipart fields (values may be \CURLFile)
     */
    public function send(string $url, string $method = 'GET', $body = null, array $headers = [], bool $envelope = true, bool $repeat = true): array
    {
        return $this->call($url, $method, $body, $headers, $envelope, $repeat, $this->maxRetries);
    }

    private function call(string $url, string $method, $body, array $headers, bool $envelope, bool $repeat, int $retries, int $maxWait = self::MAX_RETRY_WAIT): array
    {
        for ($attempt = 0; ; $attempt++) {
            $responseHeaders = [];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_USERAGENT => 'filehost-php/' . self::VERSION,
                CURLOPT_HTTPHEADER => array_merge(['X-API-Key: ' . $this->apiKey, 'Accept: application/json', 'Expect:'], $headers),
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                    $parts = explode(':', $line, 2);

                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }

                    return strlen($line);
                },
            ]);

            if (is_array($body)) {
                $this->stallLimit($ch);
            } else {
                curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
            }

            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }

            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($raw === false) {
                if ($repeat && $attempt < $retries) {
                    $this->pause($this->backoff($attempt));
                    continue;
                }

                throw new FileHostException('Network error: ' . $error . ($repeat ? '' : '. The request may have reached the server: check before sending it again.'));
            }

            $this->rateLimit = array_filter($responseHeaders, static function (string $k): bool {
                return strpos($k, 'x-ratelimit') === 0 || strpos($k, 'x-upload') === 0;
            }, ARRAY_FILTER_USE_KEY);
            $data = json_decode((string) $raw, true);
            $data = is_array($data) ? $data : ['msg' => substr((string) $raw, 0, 200)];
            $retryAfter = isset($responseHeaders['retry-after']) && ctype_digit($responseHeaders['retry-after']) ? (int) $responseHeaders['retry-after'] : null;

            if ($attempt < $retries) {
                // "wait" (a full encoding queue) is for the caller: it has its own longest wait.
                $busy = ($status === 429 && ($data['status'] ?? '') !== 'wait') || $status === 503;
                $asked = $retryAfter ?? (int) ($data['retry_after'] ?? 0);
                $wait = $busy && $asked > 0 ? $asked : $this->backoff($attempt);

                if (($busy && $wait <= $maxWait) || ($repeat && self::isGateway($status))) {
                    $this->pause($wait);
                    continue;
                }
            }

            $failed = $status >= 400
                || ($envelope && is_int($data['status'] ?? null) && $data['status'] >= 400)
                || (!$envelope && ($data['status'] ?? '') === 'fail');

            if ($failed) {
                throw new FileHostException((string) ($data['msg'] ?? $data['message'] ?? 'Request failed'), $status, $data, $retryAfter);
            }

            return $data;
        }
    }

    /** For a request that sends a file: no limit on the whole of it, only on standing still. */
    private function stallLimit($ch): void
    {
        curl_setopt($ch, CURLOPT_TIMEOUT, 0);
        curl_setopt($ch, CURLOPT_LOW_SPEED_LIMIT, 1);
        curl_setopt($ch, CURLOPT_LOW_SPEED_TIME, max(1, $this->timeout));
    }

    private function backoff(int $attempt): float
    {
        return min(2 ** ($attempt + 1), 30) * $this->retryDelay;
    }

    private function pause(float $seconds): void
    {
        usleep((int) ($seconds * 1000000));
    }

    private static function isGateway(int $status): bool
    {
        return in_array($status, [502, 504, 520, 521, 522, 523, 524], true);
    }

    /** GET any API path ("/api/file/info") and return the `result` of the answer. */
    public function request(string $path, array $params = [], bool $repeat = true)
    {
        return $this->send($this->url($path, $params), 'GET', null, [], true, $repeat)['result'] ?? null;
    }

    // -- account -------------------------------------------------------------------------------

    public function accountInfo()
    {
        return $this->request('/api/account/info');
    }

    /** Daily views and earnings: ['last' => 30] (default 7, max 120) or ['from_date' => 'YYYY-MM-DD', 'to_date' => ...]. */
    public function accountStats(array $params = [])
    {
        return $this->request('/api/account/stats', $params);
    }

    // -- upload --------------------------------------------------------------------------------

    /** The URL a file is POSTed to (multipart field `file`). */
    public function uploadServer(): string
    {
        return (string) $this->request('/api/upload/server');
    }

    /** A short-lived token for uploads from a browser (upload widget): {token, expires_at, max_bytes, upload_url, fld_id}. It takes videos only, with $anyFile every kind of file. */
    public function uploadToken(?string $folderId = null, ?int $ttl = null, bool $anyFile = false)
    {
        return $this->request('/api/upload/token', ['fld_id' => $folderId, 'ttl' => $ttl, 'files' => $anyFile ? 1 : null]);
    }

    /**
     * Upload a local file and return its file info (with file_code). Files above 64 MB (or with
     * 'chunked' => true) use the resumable upload. 'queue_timeout': seconds to wait while the
     * account's encoding queue is full, default 3600, 0 = fail at once. 'on_start' is called with the
     * id of a resumable upload, for cancelUpload().
     *
     * @param array{title?: string, folder_id?: string, chunked?: bool, progress?: callable(int, int): void, queue_timeout?: int, on_start?: callable(string): void} $options
     */
    public function upload(string $path, array $options = []): array
    {
        $size = self::fileSize($path);

        if ($options['chunked'] ?? $size > self::CHUNKED_THRESHOLD) {
            return $this->uploadChunked($path, $options);
        }

        $type = function_exists('mime_content_type') ? mime_content_type($path) : false;
        $fields = self::clean(['title' => $options['title'] ?? null, 'fld_id' => $options['folder_id'] ?? null]);
        $fields['file'] = new \CURLFile($path, $type ?: 'application/octet-stream', basename($path));
        $url = $this->uploadServer();

        if (isset($options['progress'])) {
            ($options['progress'])(0, $size);
        }

        // Never sent twice on its own: the first one may have been stored.
        $data = $this->send($url, 'POST', $fields, [], true, false);

        if (isset($options['progress'])) {
            ($options['progress'])($size, $size);
        }

        $result = $data['result'] ?? [];

        return is_array($result) && isset($result[0]) ? $result[0] : (array) $result;
    }

    /** Resumable upload in parts. Starting it again for the same file continues where it stopped. */
    public function uploadChunked(string $path, array $options = []): array
    {
        $size = self::fileSize($path);
        $state = $this->startUpload(http_build_query(self::clean([
            'name' => basename($path), 'size' => $size, 'modified' => (int) filemtime($path),
            'title' => $options['title'] ?? null, 'folder_id' => $options['folder_id'] ?? null,
        ])), (int) ($options['queue_timeout'] ?? 3600));

        if (isset($options['on_start'])) {
            ($options['on_start'])((string) $state['upload_id']);
        }

        $chunk = (int) $state['chunk_bytes'];
        $own = $this->url('/api/uploads/chunked/' . $state['upload_id'] . '/');
        // Parts may go straight to the upload host (chunk_url), authorized by chunk_token alone; all to
        // one URL, the index in X-Chunk-Index.
        $token = !empty($state['chunk_url']) ? (string) ($state['chunk_token'] ?? '') : '';
        $route = [
            'url' => ((string) ($state['chunk_url'] ?? '') ?: $own) . 'chunk',
            'fallback' => !empty($state['chunk_url_fallback']) ? $state['chunk_url_fallback'] . 'chunk' : '',
            'failures' => 0,
        ];
        $headers = ['Content-Type: application/octet-stream', $token !== '' ? 'X-Upload-Token: ' . $token : 'X-API-Key: ' . $this->apiKey];
        $progress = $options['progress'] ?? null;
        $fh = fopen($path, 'rb');

        try {
            $send = function (array $missing) use ($fh, $chunk, &$route, $headers, $size, $progress): void {
                $missing = array_map('intval', $missing);
                $sent = $size;

                foreach ($missing as $i) {
                    $sent -= min($chunk, $size - $i * $chunk);
                }

                if ($progress) {
                    $progress($sent, $size);
                }

                $this->sendParts($fh, $missing, $chunk, $route, $headers, $sent, $size, $progress);
            };
            $send((array) ($state['missing'] ?? []));
            $done = $this->finishUpload($own . 'complete', $send);
        } finally {
            fclose($fh);
        }

        return $this->uploadedRow($done);
    }

    /** Ends an open resumable upload and drops what was sent of it. */
    public function cancelUpload(string $uploadId): void
    {
        $this->send($this->url('/api/uploads/chunked/' . rawurlencode($uploadId) . '/cancel'), 'POST', '', [], false);
    }

    /** Starts (or resumes) a chunked upload, waiting while the encoding queue is full. */
    private function startUpload(string $form, int $queueTimeout): array
    {
        $until = time() + $queueTimeout;

        while (true) {
            try {
                return $this->send($this->url('/api/uploads/chunked'), 'POST', $form, ['Content-Type: application/x-www-form-urlencoded'], false);
            } catch (FileHostException $e) {
                if ($e->status !== 429 || ($e->body['status'] ?? '') !== 'wait') {
                    throw $e;
                }

                $wait = max(1, (int) ($e->body['retry_after'] ?? $e->retryAfter ?? 60));

                if (time() + $wait > $until) {
                    throw $e;
                }

                sleep($wait);
            }
        }
    }

    /**
     * Asks the server to finish the upload until it answers. Asking again is always safe: once done it
     * answers the stored result again.
     *
     * @param callable(array): void $resend sends the parts the server says are missing
     */
    private function finishUpload(string $url, callable $resend): array
    {
        $until = time() + self::FINISH_WAIT;

        for ($rounds = 0; ;) {
            try {
                return $this->call($url, 'POST', '', [], false, false, 0);
            } catch (FileHostException $e) {
                $body = (array) $e->body;

                if ($e->status === 409 && !empty($body['missing']) && $rounds++ < 5) {
                    $resend((array) $body['missing']);
                    continue;
                }

                $again = in_array($e->status, [0, 429, 503], true) || self::isGateway($e->status)
                    || ($e->status === 409 && ($body['state'] ?? '') === 'finishing');
                $wait = (float) ($body['retry_after'] ?? $e->retryAfter ?? 0) ?: 5 * $this->retryDelay;

                if (!$again || time() + $wait > $until) {
                    throw $e;
                }

                $this->pause($wait);
            }
        }
    }

    /** The answer of a finished upload as the same row a small upload returns. Never fails: the file is stored. */
    private function uploadedRow(array $done): array
    {
        $code = (string) ($done['code'] ?? '');
        $row = null;

        try {
            $data = $this->call($this->url('/api/file/info', ['file_code' => $code]), 'GET', null, [], true, true, min(1, $this->maxRetries), 10);

            foreach ((array) ($data['result'] ?? []) as $found) {
                if (($found['file_code'] ?? '') === $code) {
                    $row = $found;
                }
            }
        } catch (FileHostException $e) {
            // The links of the upload's own answer below.
        }

        if ($row === null) {
            $file = ($done['kind'] ?? '') === 'file' ? (array) ($done['file'] ?? []) : null;
            $video = (array) ($done['video'] ?? []);
            $page = (string) (($file !== null ? ($file['url'] ?? '') : ($video['watch_url'] ?? '')));
            $row = [
                'file_code' => $code, 'filecode' => $code, 'type' => $file !== null ? 'file' : 'video',
                'title' => (string) ($file !== null ? ($file['name'] ?? '') : ($video['title'] ?? '')),
                'download_url' => $page, 'protected_dl' => $page, 'protected_embed' => (string) ($video['embed_url'] ?? ''), 'status' => 200,
            ];
        }

        return ['file_code' => $code] + $row + $done;
    }

    /**
     * Sends the parts of a resumable upload in parallel (curl_multi): CHUNK_PARALLEL at once, more on
     * a fast line (about 3 s of sending queued, at most CHUNK_PARALLEL_MAX). A part is tried again when
     * the line or the server fails, to the fallback host when the first cannot be reached; any other
     * error stops the upload.
     *
     * @param resource $fh
     * @param int[] $queue
     * @param array{url: string, fallback: string, failures: int} $route
     */
    private function sendParts($fh, array $queue, int $chunk, array &$route, array $headers, int &$sent, int $size, ?callable $progress): void
    {
        $multi = curl_multi_init();
        $running = [];
        $waiting = [];
        $before = $sent;
        $started = microtime(true);
        $retryAfter = [];
        $open = function (int $index, int $attempt) use ($fh, $chunk, &$route, $headers, $multi, &$running, &$retryAfter): void {
            fseek($fh, $index * $chunk);
            $part = (string) fread($fh, $chunk);
            $ch = curl_init($route['url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $part,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_USERAGENT => 'filehost-php/' . self::VERSION,
                CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Expect:', 'X-Chunk-Index: ' . $index], $headers),
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                    if (stripos($line, 'retry-after:') === 0) {
                        $retryAfter[(int) $ch] = (int) trim(substr($line, 12));
                    }

                    return strlen($line);
                },
            ]);
            $this->stallLimit($ch);
            curl_multi_add_handle($multi, $ch);
            $running[(int) $ch] = ['ch' => $ch, 'url' => $route['url'], 'index' => $index, 'attempt' => $attempt, 'bytes' => strlen($part)];
        };

        try {
            while ($queue || $running || $waiting) {
                $rate = ($sent - $before) / max(0.5, microtime(true) - $started);
                $target = max(self::CHUNK_PARALLEL, min(self::CHUNK_PARALLEL_MAX, (int) ceil($rate * 3 / $chunk) + 2));
                $now = microtime(true);

                foreach ($waiting as $key => [$at, $index, $attempt]) {
                    if ($at <= $now && count($running) < $target) {
                        unset($waiting[$key]);
                        $open($index, $attempt);
                    }
                }

                while ($queue && count($running) + count($waiting) < $target) {
                    $open(array_shift($queue), 0);
                }

                curl_multi_exec($multi, $active);

                while ($info = curl_multi_info_read($multi)) {
                    $ch = $info['handle'];
                    $id = (int) $ch;
                    $job = $running[$id];
                    unset($running[$id]);
                    $raw = curl_multi_getcontent($ch);
                    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    $error = curl_error($ch);
                    curl_multi_remove_handle($multi, $ch);
                    curl_close($ch);
                    $asked = $retryAfter[$id] ?? 0;
                    unset($retryAfter[$id]);
                    $data = json_decode((string) $raw, true);
                    $data = is_array($data) ? $data : ['msg' => substr((string) $raw, 0, 200)];
                    $network = $info['result'] !== CURLE_OK || $status === 0;
                    $again = $network || in_array($status, [400, 408, 429], true) || ($status >= 500 && $status !== 507);

                    if ($again && ($network || ($status >= 502 && $status !== 507)) && $job['url'] === $route['url']
                        && $route['fallback'] !== '' && $route['url'] !== $route['fallback'] && ++$route['failures'] >= 2) {
                        $route['url'] = $route['fallback'];
                    }

                    if ($again && $job['attempt'] < $this->maxRetries) {
                        $wait = $asked > 0 ? min($asked, self::MAX_RETRY_WAIT) : $this->backoff($job['attempt']);
                        $waiting[] = [microtime(true) + $wait, $job['index'], $job['attempt'] + 1];
                        continue;
                    }

                    if ($network) {
                        throw new FileHostException('Network error: ' . $error);
                    }

                    if ($status >= 400 || ($data['status'] ?? '') === 'fail') {
                        throw new FileHostException((string) ($data['msg'] ?? $data['message'] ?? 'Request failed'), $status, $data, $asked ?: null);
                    }

                    if ($job['url'] === $route['url']) {
                        $route['failures'] = 0;
                    }

                    $sent += $job['bytes'];

                    if ($progress) {
                        $progress($sent, $size);
                    }
                }

                if ($running) {
                    curl_multi_select($multi, 0.2);
                } elseif ($waiting) {
                    usleep(20000);
                }
            }
        } finally {
            foreach ($running as $job) {
                curl_multi_remove_handle($multi, $job['ch']);
                curl_close($job['ch']);
            }

            curl_multi_close($multi);
        }
    }

    /** Copy your own file, or another user's public file when the owner allows copies. */
    public function cloneFile(string $fileCode, ?string $folderId = null)
    {
        return $this->request('/api/file/clone', ['file_code' => $fileCode, 'fld_id' => $folderId], false);
    }

    // -- remote upload -------------------------------------------------------------------------

    /** Import a file from a public http(s) address. Returns the transfer code to poll. */
    public function remoteUpload(string $url, ?string $folderId = null, ?string $title = null)
    {
        return $this->request('/api/upload/url', ['url' => $url, 'fld_id' => $folderId, 'new_title' => $title], false);
    }

    public function remoteList()
    {
        return $this->request('/api/urlupload/list');
    }

    public function remoteStatus(string $code)
    {
        return $this->request('/api/urlupload/status', ['file_code' => $code]);
    }

    /** {total_slots, used_slots} */
    public function remoteSlots(): array
    {
        $data = $this->send($this->url('/api/urlupload/slots'));

        return ['total_slots' => $data['total_slots'] ?? null, 'used_slots' => $data['used_slots'] ?? null];
    }

    /** This and the actions below return the server's message. */
    public function remoteRestartErrors()
    {
        return $this->remoteAction(['restart_errors' => 1]);
    }

    public function remoteClearErrors()
    {
        return $this->remoteAction(['clear_errors' => 1]);
    }

    public function remoteClearAll()
    {
        return $this->remoteAction(['clear_all' => 1]);
    }

    public function remoteDelete(string $code)
    {
        return $this->remoteAction(['delete_code' => $code]);
    }

    private function remoteAction(array $params): string
    {
        return (string) ($this->send($this->url('/api/urlupload/actions', $params))['msg'] ?? '');
    }

    // -- folders -------------------------------------------------------------------------------

    /** $type 'file' here and below: the folders of files that are not videos, and those files. */
    public function folderCreate(string $name, ?string $parentId = null, ?string $type = null)
    {
        return $this->request('/api/folder/create', ['name' => $name, 'parent_id' => $parentId, 'type' => $type], false);
    }

    public function folderRename(string $folderId, string $name)
    {
        return $this->request('/api/folder/rename', ['fld_id' => $folderId, 'name' => $name]);
    }

    public function folderList(?string $folderId = null, ?bool $onlyFolders = null, ?string $type = null)
    {
        return $this->request('/api/folder/list', ['fld_id' => $folderId, 'only_folders' => $onlyFolders, 'type' => $type]);
    }

    public function folderDelete(string $folderId)
    {
        return $this->request('/api/folder/delete', ['fld_id' => $folderId]);
    }

    // -- files ---------------------------------------------------------------------------------

    /** @param array{page?: int, per_page?: int, fld_id?: string, created?: string|int, type?: string} $params */
    public function fileList(array $params = [])
    {
        return $this->request('/api/file/list', $params);
    }

    /** Every file, page by page. */
    public function iterFiles(array $params = []): \Generator
    {
        $params += ['per_page' => 200];

        for ($page = 1; ; $page++) {
            $result = (array) $this->fileList(['page' => $page] + $params);

            foreach ((array) ($result['files'] ?? []) as $file) {
                yield $file;
            }

            if ($page >= (int) ($result['total_pages'] ?? 1)) {
                return;
            }
        }
    }

    /** @param string|string[] $fileCodes */
    public function fileCheck($fileCodes)
    {
        return $this->request('/api/file/check', ['file_code' => self::codes($fileCodes)]);
    }

    /** @param string|string[] $fileCodes */
    public function fileInfo($fileCodes)
    {
        return $this->request('/api/file/info', ['file_code' => self::codes($fileCodes)]);
    }

    /** @param string|string[] $fileCodes */
    public function fileImage($fileCodes)
    {
        return $this->request('/api/file/image', ['file_code' => self::codes($fileCodes)]);
    }

    public function fileRename(string $fileCode, string $title)
    {
        return $this->request('/api/file/rename', ['file_code' => $fileCode, 'title' => $title]);
    }

    public function fileMove(string $fileCode, string $folderId)
    {
        return $this->request('/api/file/move', ['file_code' => $fileCode, 'fld_id' => $folderId]);
    }

    /** @param string|string[] $fileCodes */
    public function fileDelete($fileCodes)
    {
        return $this->request('/api/file/delete', ['file_code' => self::codes($fileCodes)]);
    }

    /** @param array{page?: int, per_page?: int, fld_id?: string, type?: string} $params */
    public function search(string $searchTerm, array $params = [])
    {
        return $this->request('/api/search/videos', ['search_term' => $searchTerm] + $params);
    }

    // -- helpers -------------------------------------------------------------------------------

    /**
     * Poll until the video can be played (canplay = 1); a file that is not a video is ready at once,
     * a video that failed throws. The pause grows from $interval to a minute to spare the call limit.
     */
    public function waitUntilReady(string $fileCode, int $timeout = 3600, int $interval = 10): array
    {
        $end = time() + $timeout;
        $pause = $interval;

        while (true) {
            try {
                $info = $this->fileInfo($fileCode);
                $info = is_array($info) && isset($info[0]) ? $info[0] : $info;

                if (is_array($info) && (($info['type'] ?? '') === 'file' || (string) ($info['canplay'] ?? '') === '1')) {
                    return $info;
                }

                $check = $this->fileCheck($fileCode);

                if (($check[0]['status'] ?? '') === 'Error') {
                    throw new FileHostException('The video could not be processed.', 0, $info);
                }
            } catch (FileHostException $e) {
                if ($e->status !== 429) {
                    throw $e;
                }

                $pause = max($pause, (int) $e->retryAfter);
            }

            if (time() > $end) {
                throw new FileHostException('The video was not ready within ' . $timeout . ' seconds.');
            }

            $this->pause($pause);
            $pause = min($pause * 1.5, max($interval, 60));
        }
    }

    /** Embed player address with an optional remote poster and subtitles [['url' => ..., 'label' => ...]]. */
    public function embedUrl(string $fileCode, ?string $poster = null, array $subtitles = [], ?string $subtitleJson = null): string
    {
        $params = ['c_poster' => $poster, 'subtitle_json' => $subtitleJson];

        foreach (array_values($subtitles) as $i => $sub) {
            $params['c' . ($i + 1) . '_file'] = $sub['url'];
            $params['c' . ($i + 1) . '_label'] = $sub['label'];
        }

        // The player is on the site, not on the API host.
        $site = (string) preg_replace('~^(https?://)api\.~i', '$1', $this->baseUrl);

        return $this->url($site . '/e/' . rawurlencode($fileCode), $params);
    }

    /**
     * Check the X-FileHost-Signature header of a webhook and return the decoded event.
     *
     *   $event = FileHost\Client::verifyWebhook(file_get_contents('php://input'), $_SERVER['HTTP_X_FILEHOST_SIGNATURE'] ?? '', 'whsec_...');
     */
    public static function verifyWebhook(string $body, string $signatureHeader, string $secret, int $tolerance = 300): array
    {
        parse_str(str_replace(',', '&', $signatureHeader), $sig);
        $t = (string) ($sig['t'] ?? '');
        $expected = hash_hmac('sha256', $t . '.' . $body, $secret);

        if (!ctype_digit($t) || !hash_equals($expected, (string) ($sig['v1'] ?? '')) || abs(time() - (int) $t) > $tolerance) {
            throw new FileHostException('Invalid webhook signature.', 400);
        }

        return (array) json_decode($body, true);
    }

    /** The size of a file about to be uploaded: a clear error before any request. */
    private static function fileSize(string $path): int
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new FileHostException('File not found or not readable: ' . $path);
        }

        return (int) filesize($path);
    }

    private static function clean(array $params): array
    {
        $out = [];

        foreach ($params as $k => $v) {
            if ($v === null) {
                continue;
            }

            $out[$k] = is_bool($v) ? ($v ? 1 : 0) : $v;
        }

        return $out;
    }

    /** @param string|string[] $codes */
    private static function codes($codes): string
    {
        return is_array($codes) ? implode(',', $codes) : (string) $codes;
    }
}
