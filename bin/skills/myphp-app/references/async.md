# Network, disk and other slow work

PHP runs the app on one thread: the view, input and every callback share
it. Anything that waits must wait in a fiber, so the window keeps drawing.

## Networking with URLSession (SwiftUI / Foundation first)

Always write networking in SwiftUI / Foundation style using `URLSession::shared()`,
`URLRequest`, and `HTTPURLResponse` (globally aliased in declarative apps, or
`use MyPHP\{URLSession, URLRequest, HTTPURLResponse};`). Reach for the low-level
`MyPHP\Http` transport only when a low-level custom protocol option is needed.
The fetch plugin itself is for web pages. The default PHP transport reuses
eligible HTTP/1.1 connections for up to 90 idle seconds without a server
hint. This is not a request deadline; servers can close connections earlier.

```php
use MyPHP\{App, URLRequest, URLSession};

// 1. Simple GET / JSON / typed model decoding:
[$body, $resp] = URLSession::shared()->data(from: 'https://api.example.com/items');
$items = URLSession::shared()->json(from: 'https://api.example.com/items');
$user = URLSession::shared()->decode(
    User::class,
    for: (new URLRequest('https://api.example.com/me'))->setBearerToken($token),
);

// 2. POST JSON with URLRequest:
$req = (new URLRequest('https://api.example.com/login', 'POST'))
    ->setBearerToken($apiKey)
    ->setJSONBody(['account' => $account, 'password' => $password]);
[$body, $resp] = URLSession::shared()->data(for: $req);

// 3. Multipart file / photo upload (streams file from path, never base64-encode in JSON):
$uploadReq = (new URLRequest('https://api.example.com/uploads', 'POST'))
    ->setBearerToken($apiKey)
    ->setValue($teacherToken, 'X-Teacher-Token');
[$body, $resp] = URLSession::shared()->upload(
    for: $uploadReq,
    from: ['kind' => 'schedule', 'file' => $localFilePath],
);

// 3b. Upload or download progress, as Foundation's `delegate:` (URLSessionTaskDelegate): the delegate's methods run on the
// main thread (not in the fiber that waits), at most 30 times a second, so they may change state; `$task->cancel()` ends the
// transfer and the call throws URLError (cancelled). A progress bar is `ProgressView('Uploading', value: $this->sent, total: $this->total)`.
final class TransferProgress extends \MyPHP\URLSessionTaskDelegate
{
    /** @param object $state the app's state object, whose sent/total the view reads */
    public function __construct(private object $state) {}

    public function didSendBodyData(\MyPHP\URLSession $session, \MyPHP\URLSessionTask $task, int $bytesSent, int $totalBytesSent, int $totalBytesExpectedToSend): void
    {
        $this->state->sent = $totalBytesSent;
        $this->state->total = $totalBytesExpectedToSend;
    }

    public function didWriteData(\MyPHP\URLSession $session, \MyPHP\URLSessionTask $downloadTask, int $bytesWritten, int $totalBytesWritten, int $totalBytesExpectedToWrite): void
    {
        $this->state->sent = $totalBytesWritten;
        $this->state->total = $totalBytesExpectedToWrite;
    }
}
try {
    [$body, $resp] = URLSession::shared()->upload(for: $uploadReq, fromFile: $localFilePath, delegate: new TransferProgress($this));
} catch (\MyPHP\URLError $e) {
    // $e->isCancelled(): the app cancelled it ($task->cancel() in the delegate)
}
// A download is written to its file as it comes (no copy in memory), `didWriteData` is its progress:
[$file, $resp] = URLSession::shared()->download(from: $url, delegate: new TransferProgress($this));

// 4. Inside App::go() fiber with automatic state observation:
App::go(function () use ($app, $query, $seq) {
    try {
        $req = new URLRequest(
            'https://api.github.com/search/repositories?q=' . rawurlencode($query),
            headers: ['Accept' => 'application/vnd.github+json'],
        );
        [$body, $resp] = URLSession::shared()->data(for: $req);
        $data = $resp->ok() ? json_decode($body, true) : null;
        $error = $resp->ok() ? null : "HTTP {$resp->statusCode}";
    } catch (\RuntimeException $e) { // no connection, DNS, timeout
        [$data, $error] = [null, $e->getMessage()];
    }
    if ($seq !== $app->seq) { return; } // a newer query was sent: drop this answer
    [$app->results, $app->error, $app->loading] = [$data['items'] ?? [], $error, false]; // ordinary observed properties automatically schedule a frame
});
```

- Inside `App::go()` (or a view's `->task()`) a request suspends only its
  fiber; the window draws and takes input meanwhile. Outside a fiber it
  turns the run loop until the answer comes; before `App::run()` it blocks.
- `URLSession::shared()->data()` and `upload()` return `[$body, $resp]`
  where `$resp` is an `HTTPURLResponse` (`statusCode`, `allHeaderFields`,
  `value(forHTTPHeaderField:)`, `ok()`); failures to reach the server throw
  `RuntimeException`.
- For remote images (avatars, covers, photos), always use the declarative
  `AsyncImage($url, content: fn($img) => $img->resizable()->scaledToFill(), placeholder: fn() => ...)`
  view rather than manually downloading bytes into `Image::fromBytes()`.
  It keeps them on disk between runs (100 MB at most) as the server's
  `Cache-Control`, `ETag` and `Last-Modified` say, shows the kept one at
  once and replaces it if the server has another.
- Automatic Observation (SwiftUI `@Observable`) detects changes to ordinary view-bound PHP state properties inside `App::go()` fibers or `App::after()` timers, with no hooks or manual refresh. For precise tracking of deeper state, PHP 8.4 Property Hooks (`get => Observer::get($this, 'prop', $this->prop); set => Observer::set($this, 'prop', $this->prop, $value);`) or `State<T>` (`State(initial)`) directly notify subscribed scopes.

## Stale answers, debouncing, states

- Number every request (`$app->seq++` as it is sent) and drop answers
  whose number is not the latest: answers can arrive out of order, and
  the window may have closed (`$win->isDestroyed()`).
- Debounce typing: `TextField('Search', text: $this->query)->onChange(of:
  $this->query, action: fn() => $this->typed())`, where `typed()` numbers
  the query (`$seq = ++$this->seq`) and starts `App::go(function () use
  ($seq) { App::sleep(0.35); if ($seq !== $this->seq) { return; } … })`:
  a newer keystroke makes the waiting one give up.
- Show every state the work can be in: idle, loading, an error with a way
  to retry, empty results, results.

## Testing it

- Put requests behind a small interface of your own (`search($q):
  array`), so a headless test hands the view answers directly, in any
  order, and checks loading, stale answers and errors without a network.
- Test the real client against a local server of saved responses
  (`php -S 127.0.0.1:8765 router.php`), with the base URL read from an
  environment variable, so tests and screenshots never hit the real API.
- In a test without a running app, `App::wait()` turns the loop until a
  condition holds (`docs/ui/testing.md`).

## Child processes

`MyPHP\Process::run($argv, $stdin, fn($out, $err, $code) => ...)` runs a
program without blocking, its callback on the main thread; `kill()`
stops it (`docs/native.md`, Processes).

## Secrets, SQLite and files

- **Runtime credentials**: `Secrets::set($key, $secret)`, `Secrets::get($key)`,
  `Secrets::delete($key)` use macOS/iOS Keychain, Windows Credential Manager,
  Linux Secret Service or Android Keystore (non-exportable AES-256 key, GCM
  ciphertext excluded from backup). `Secrets::service($name)` selects a namespace.
  Repackage Android with the matching launcher; first access migrates legacy data.
  `SecretNotFound` means an absent entry. Handle unavailable storage separately;
  never fall back to files or ship a server key.
- **Models (SwiftData)**: `#[Model]` classes using `PersistentModel` (a
  `?Other` property is a to-one, `#[Relationship(inverse: [Other::class,
  'prop'])] array` a to-many; `#[Attribute(Attribute::unique)]`,
  `#[Unique([...])]`, `#[Index([...])]`; `?Blob` for bytes,
  `#[Attribute(Attribute::externalStorage)]` for large ones, `#[Attribute]
  array` and value objects kept as JSON), a
  `ModelContainer(for: [Note::class])`, its `mainContext` (insert, delete,
  save, autosave on the timer and on leaving the active app, including Home
  on iOS and Android) and a `Query` property on the state class read as
  `$this->notes->results` (`docs/data.md`, `examples/data-notes`). Prefer it
  to hand-written SQL for an app's own records. `myphp build` and the Android
  package ship SQLite for apps that name `MyPHP\Data`, as for the plugin.
- **SQLite and files**: `Sqlite::open($path)` (`docs/plugins/sqlite.md`)
  returns a `DB` whose `execute()` and `query()` run synchronously on the
  main thread: fine for the small queries of a local database, but not for
  scans of large tables in the middle of a frame. Keep data in
  `App::path(PathName::UserData)`, and call `App::setName()` before the
  first `App::path()`: the folder is named after the app.
- **MySQL-family servers**: `Mysql::connect($host, $port, $user, $password)`
  (`docs/plugins/mysql.md`) speaks MySQL, MariaDB, TiDB and ClickHouse's MySQL
  interface over MyPHP's own pure-PHP wire protocol — no PDO, no native library
  (the bundled PHP carries no PDO). It returns a `DB` with `query()`,
  `execute()` and `transaction()`; unlike SQLite's synchronous calls a statement
  waits on the network loop, so in a running app call it from a fiber (an event
  handler or `App::go()`). Values come back as strings, and `ConnectOptions(tls:
  true)` encrypts the connection.
