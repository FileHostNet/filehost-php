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
    const VERSION = '1.0.3';
    /** Files above this size go through the resumable (chunked) upload. */
    const CHUNKED_THRESHOLD = 67108864;
    /** Parts of a resumable upload sent at once: at least, and at most on a fast line. */
    const CHUNK_PARALLEL = 3;
    const CHUNK_PARALLEL_MAX = 8;

    /** @var string */
    private $apiKey;
    /** @var string */
    private $baseUrl;
    /** @var int */
    private $timeout;
    /** @var int */
    private $maxRetries;
    /** @var array<string, string> rate limit headers of the last answer */
    public $rateLimit = [];

    /**
     * @param array{base_url?: string, timeout?: int, max_retries?: int} $options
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
     * One HTTP request with retries on 429/503 and network errors. Returns the decoded JSON.
     *
     * @param mixed $body string, or an array for multipart fields (values may be \CURLFile)
     */
    public function send(string $url, string $method = 'GET', $body = null, array $headers = [], bool $envelope = true): array
    {
        for ($attempt = 0; ; $attempt++) {
            $responseHeaders = [];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_TIMEOUT => $this->timeout,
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

            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }

            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($raw === false) {
                if ($attempt < $this->maxRetries) {
                    sleep(min(2 ** ($attempt + 1), 30));
                    continue;
                }

                throw new FileHostException('Network error: ' . $error);
            }

            $this->rateLimit = array_filter($responseHeaders, static function (string $k): bool {
                return strpos($k, 'x-ratelimit') === 0 || strpos($k, 'x-upload') === 0;
            }, ARRAY_FILTER_USE_KEY);
            $data = json_decode((string) $raw, true);
            $data = is_array($data) ? $data : ['msg' => substr((string) $raw, 0, 200)];
            $retryAfter = isset($responseHeaders['retry-after']) && ctype_digit($responseHeaders['retry-after']) ? (int) $responseHeaders['retry-after'] : null;

            if (($status === 429 || $status === 503) && $attempt < $this->maxRetries) {
                sleep(min(max($retryAfter ?? 2 ** ($attempt + 1), 1), 60));
                continue;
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

    /** GET any API path ("/api/file/info") and return the `result` of the answer. */
    public function request(string $path, array $params = [])
    {
        return $this->send($this->url($path, $params))['result'] ?? null;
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
     * 'chunked' => true) use the resumable upload.
     *
     * @param array{title?: string, folder_id?: string, chunked?: bool, progress?: callable(int, int): void} $options
     */
    public function upload(string $path, array $options = []): array
    {
        $size = (int) filesize($path);

        if ($options['chunked'] ?? $size > self::CHUNKED_THRESHOLD) {
            return $this->uploadChunked($path, $options);
        }

        $fields = self::clean(['title' => $options['title'] ?? null, 'fld_id' => $options['folder_id'] ?? null]);
        $fields['file'] = new \CURLFile($path, mime_content_type($path) ?: 'application/octet-stream', basename($path));
        $data = $this->send($this->uploadServer(), 'POST', $fields);

        if (isset($options['progress'])) {
            ($options['progress'])($size, $size);
        }

        $result = $data['result'] ?? [];

        return is_array($result) && isset($result[0]) ? $result[0] : (array) $result;
    }

    /** Resumable upload in parts. Starting it again for the same file continues where it stopped. */
    public function uploadChunked(string $path, array $options = []): array
    {
        $size = (int) filesize($path);
        $state = $this->send($this->url('/api/uploads/chunked'), 'POST', http_build_query(self::clean([
            'name' => basename($path), 'size' => $size, 'modified' => (int) filemtime($path),
            'title' => $options['title'] ?? null, 'folder_id' => $options['folder_id'] ?? null,
        ])), ['Content-Type: application/x-www-form-urlencoded'], false);
        $chunk = (int) $state['chunk_bytes'];
        // Parts may go straight to the upload host (chunk_url), authorized by chunk_token; all to one
        // URL, the index in X-Chunk-Index.
        $partUrl = ((string) ($state['chunk_url'] ?? '') ?: $this->url('/api/uploads/chunked/' . $state['upload_id'] . '/')) . 'chunk';
        $partHeaders = ['Content-Type: application/octet-stream'];

        if (!empty($state['chunk_token'])) {
            $partHeaders[] = 'X-Upload-Token: ' . $state['chunk_token'];
        }

        $missing = (array) ($state['missing'] ?? []);
        $sent = $size;

        foreach ($missing as $i) {
            $sent -= min($chunk, $size - $i * $chunk);
        }

        $progress = $options['progress'] ?? null;

        if ($progress) {
            $progress($sent, $size);
        }

        $fh = fopen($path, 'rb');

        try {
            $this->sendParts($fh, array_map('intval', $missing), $chunk, $partUrl, $partHeaders, $sent, $size, $progress);
        } finally {
            fclose($fh);
        }

        $done = $this->send($this->url('/api/uploads/chunked/' . $state['upload_id'] . '/complete'), 'POST', '', [], false);

        return ['file_code' => $done['code'] ?? null] + $done;
    }

    /**
     * Sends the parts of a resumable upload in parallel (curl_multi): CHUNK_PARALLEL at once, more on
     * a fast line (about 3 s of sending queued, at most CHUNK_PARALLEL_MAX). A part is tried again
     * like send() does (network error, 429, 503); any other error stops the upload.
     *
     * @param resource $fh
     * @param int[] $queue
     */
    private function sendParts($fh, array $queue, int $chunk, string $url, array $headers, int &$sent, int $size, ?callable $progress): void
    {
        $multi = curl_multi_init();
        $running = [];
        $waiting = [];
        $before = $sent;
        $started = microtime(true);
        $open = function (int $index, int $attempt) use ($fh, $chunk, $url, $headers, $multi, &$running): void {
            fseek($fh, $index * $chunk);
            $part = (string) fread($fh, $chunk);
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $part,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_USERAGENT => 'filehost-php/' . self::VERSION,
                CURLOPT_HTTPHEADER => array_merge(['X-API-Key: ' . $this->apiKey, 'Accept: application/json', 'Expect:', 'X-Chunk-Index: ' . $index], $headers),
            ]);
            curl_multi_add_handle($multi, $ch);
            $running[(int) $ch] = ['ch' => $ch, 'index' => $index, 'attempt' => $attempt, 'bytes' => strlen($part)];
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
                    $job = $running[(int) $ch];
                    unset($running[(int) $ch]);
                    $raw = curl_multi_getcontent($ch);
                    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    $error = curl_error($ch);
                    curl_multi_remove_handle($multi, $ch);
                    curl_close($ch);
                    $data = json_decode((string) $raw, true);
                    $data = is_array($data) ? $data : ['msg' => substr((string) $raw, 0, 200)];
                    $network = $info['result'] !== CURLE_OK || $status === 0;

                    if (($network || $status === 429 || $status === 503) && $job['attempt'] < $this->maxRetries) {
                        $waiting[] = [microtime(true) + min(2 ** ($job['attempt'] + 1), 30), $job['index'], $job['attempt'] + 1];
                        continue;
                    }

                    if ($network) {
                        throw new FileHostException('Network error: ' . $error);
                    }

                    if ($status >= 400 || ($data['status'] ?? '') === 'fail') {
                        throw new FileHostException((string) ($data['msg'] ?? $data['message'] ?? 'Request failed'), $status, $data);
                    }

                    $sent += $job['bytes'];

                    if ($progress) {
                        $progress($sent, $size);
                    }
                }

                if ($running) {
                    curl_multi_select($multi, 0.2);
                } elseif ($waiting) {
                    usleep(100000);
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
        return $this->request('/api/file/clone', ['file_code' => $fileCode, 'fld_id' => $folderId]);
    }

    // -- remote upload -------------------------------------------------------------------------

    /** Import a file from a public http(s) address. Returns the transfer code to poll. */
    public function remoteUpload(string $url, ?string $folderId = null, ?string $title = null)
    {
        return $this->request('/api/upload/url', ['url' => $url, 'fld_id' => $folderId, 'new_title' => $title]);
    }

    public function remoteList()
    {
        return $this->request('/api/urlupload/list');
    }

    public function remoteStatus(string $code)
    {
        return $this->request('/api/urlupload/status', ['file_code' => $code]);
    }

    public function remoteSlots()
    {
        return $this->request('/api/urlupload/slots');
    }

    public function remoteRestartErrors()
    {
        return $this->request('/api/urlupload/actions', ['restart_errors' => 1]);
    }

    public function remoteClearErrors()
    {
        return $this->request('/api/urlupload/actions', ['clear_errors' => 1]);
    }

    public function remoteClearAll()
    {
        return $this->request('/api/urlupload/actions', ['clear_all' => 1]);
    }

    public function remoteDelete(string $code)
    {
        return $this->request('/api/urlupload/actions', ['delete_code' => $code]);
    }

    // -- folders -------------------------------------------------------------------------------

    public function folderCreate(string $name, ?string $parentId = null)
    {
        return $this->request('/api/folder/create', ['name' => $name, 'parent_id' => $parentId]);
    }

    public function folderRename(string $folderId, string $name)
    {
        return $this->request('/api/folder/rename', ['fld_id' => $folderId, 'name' => $name]);
    }

    public function folderList(?string $folderId = null, ?bool $onlyFolders = null)
    {
        return $this->request('/api/folder/list', ['fld_id' => $folderId, 'only_folders' => $onlyFolders]);
    }

    public function folderDelete(string $folderId)
    {
        return $this->request('/api/folder/delete', ['fld_id' => $folderId]);
    }

    // -- files ---------------------------------------------------------------------------------

    /** @param array{page?: int, per_page?: int, fld_id?: string, created?: string|int} $params */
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

    /** @param array{page?: int, per_page?: int, fld_id?: string} $params */
    public function search(string $searchTerm, array $params = [])
    {
        return $this->request('/api/search/videos', ['search_term' => $searchTerm] + $params);
    }

    // -- helpers -------------------------------------------------------------------------------

    /** Poll file info until the video can be played (canplay = 1). */
    public function waitUntilReady(string $fileCode, int $timeout = 3600, int $interval = 10): array
    {
        $end = time() + $timeout;

        while (true) {
            $info = $this->fileInfo($fileCode);
            $info = is_array($info) && isset($info[0]) ? $info[0] : $info;

            if (is_array($info) && (string) ($info['canplay'] ?? '') === '1') {
                return $info;
            }

            if (time() > $end) {
                throw new FileHostException('The video was not ready within ' . $timeout . ' seconds.');
            }

            sleep($interval);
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

        return $this->url('/e/' . rawurlencode($fileCode), $params);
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
