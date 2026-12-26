# FileHost.net PHP client

Official client for the [FileHost.net](https://filehost.net) API: upload videos (large files resumably), import from URLs, manage files and folders, read views and earnings, and create browser upload tokens. One file, PHP 7.4+, needs only cURL.

```bash
composer require filehost/client
```

Or copy `FileHost.php` into your project and `require` it.

```php
require 'vendor/autoload.php';

$fh = new FileHost\Client(getenv('FILEHOST_API_KEY')); // keys are in Settings > API Access

$video = $fh->upload('movie.mp4', ['title' => 'My movie']);
echo $video['file_code'], ' ', $video['download_url'], PHP_EOL;

$transfer = $fh->remoteUpload('https://example.com/video.mp4');
print_r($fh->remoteStatus($transfer['filecode']));

foreach ($fh->iterFiles() as $file) {
    echo $file['file_code'], ' ', $file['title'], ' ', $file['views'], PHP_EOL;
}

// A token for the upload widget: the key stays on your server.
$token = $fh->uploadToken(null, 3600);
```

Errors throw `FileHost\FileHostException` with the HTTP status as the code. Rate limits (429) and busy servers (503) are retried after the `Retry-After` time. Files above 64 MB are sent in resumable parts.

`upload()` takes `progress` (sent, total), `queue_timeout` (seconds to wait while your encoding queue is full, default 3600, 0 = not at all) and `on_start` (gets the id of a resumable upload, for `cancelUpload()`). Files that are not videos: `'type' => 'file'` in `fileList`, `iterFiles` and `search`, the third argument of `folderList` and `folderCreate`.

Options: `new FileHost\Client($key, ['base_url' => 'https://api.filehost.net', 'timeout' => 60, 'max_retries' => 3])`. The key and address can also come from `FILEHOST_API_KEY` and `FILEHOST_BASE_URL`.

Reference: https://filehost.net/api-docs · OpenAPI: https://filehost.net/openapi.json

## License

MIT. See [LICENSE](LICENSE).
