<?php

declare(strict_types=1);

namespace MyPHP\Plugins\Mysql;

use Closure;
use Fiber;
use MyPHP\App;
use MyPHP\RunLoop;
use MyPHP\Native\HostLookup;
use MyPHP\Net\Async\Loop;
use MyPHP\Net\Async\Socket;
use Throwable;

/**
 * The MySQL client/server protocol over MyPHP's own async socket — no PDO, no
 * mysqlnd, no libmysqlclient. Speaks the classic 4.1 handshake and COM_QUERY to
 * MySQL, MariaDB, TiDB and to ClickHouse's MySQL interface, authenticating with
 * `mysql_native_password` and `caching_sha2_password` (fast path, plaintext over
 * TLS, and the RSA public-key full-auth path MySQL 8 uses without TLS).
 *
 * Every method that touches the network runs on the loop and suspends the caller
 * like {@see \MyPHP\Net\HttpClient} does: inside a running app the caller's own
 * fiber waits (call from an event handler or `App::go`), and a standalone script
 * drives the loop here. One connection serves one query at a time.
 *
 * @internal the wire protocol behind {@see DB}
 */
final class Connection
{
    // Capability flags this client advertises.
    private const CONNECT_WITH_DB = 0x00000008;
    private const PROTOCOL_41 = 0x00000200;
    private const SSL = 0x00000800;
    private const SECURE_CONNECTION = 0x00008000;
    private const PLUGIN_AUTH = 0x00080000;

    private const MAX_PACKET = 16777216; // 16 MiB, the protocol's per-packet ceiling

    private ?Socket $sock = null;
    private int $seq = 0;
    private string $salt = '';
    private string $authPlugin = '';
    private string $serverVersion = '';
    private bool $closed = false;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly ConnectOptions $opts,
    ) {}

    public function serverVersion(): string
    {
        return $this->serverVersion;
    }

    public function authPlugin(): string
    {
        return $this->authPlugin;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /** Connects, handshakes and authenticates. */
    public function connect(): void
    {
        if ($this->opts->tls && !extension_loaded('openssl')) {
            throw new Error(0, '', "TLS needs PHP's openssl extension");
        }
        self::drive(function (): void {
            HostLookup::await($this->host, $this->opts->timeout);
            $this->sock = Socket::connect($this->host, $this->port, false, $this->opts->timeout);
            $this->readHandshake();
            if ($this->opts->tls) {
                $this->startTls();
            }
            $this->sendHandshakeResponse();
            $this->readAuthResult();
        });
    }

    /**
     * Runs one statement and returns its rows. A statement that changes nothing
     * (or LOCAL INFILE, which is not supported) yields empty columns and values.
     *
     * @return array{0: list<string>, 1: list<list<string|null>>}
     */
    public function query(string $sql): array
    {
        return self::drive(function () use ($sql): array {
            $this->assertOpen();
            $this->seq = 0;
            $this->writePacket("\x03" . $sql); // COM_QUERY
            $pkt = $this->readPacket();
            $first = $pkt[0] ?? '';
            if ($first === "\xff") {
                throw self::error($pkt);
            }
            if ($first === "\x00" || $first === "\xfb") {
                return [[], []]; // OK (no result set) or LOCAL INFILE (unsupported)
            }
            [$colCount] = self::readLenEnc($pkt, 0);
            $columns = [];
            for ($i = 0; $i < $colCount; $i++) {
                $columns[] = $this->columnName($this->readPacket());
            }
            $this->readPacket(); // the EOF after the column definitions (DEPRECATE_EOF not advertised)
            $rows = [];
            while (true) {
                $row = $this->readPacket();
                $rf = $row[0] ?? '';
                if (($rf === "\xfe" || $rf === "\x00") && strlen($row) < 9) {
                    break; // EOF / OK ends the rows
                }
                if ($rf === "\xff") {
                    throw self::error($row);
                }
                $rows[] = $this->rowValues($row, $colCount);
            }
            return [$columns, $rows];
        });
    }

    /** Runs one statement that returns no result set, and reports what it did. */
    public function execute(string $sql): Result
    {
        return self::drive(function () use ($sql): Result {
            $this->assertOpen();
            $this->seq = 0;
            $this->writePacket("\x03" . $sql); // COM_QUERY
            $pkt = $this->readPacket();
            $first = $pkt[0] ?? '';
            if ($first === "\xff") {
                throw self::error($pkt);
            }
            if ($first !== "\x00") {
                // A result set where none was expected (e.g. SELECT via execute): drain it.
                $this->drainResultSet($pkt);
                return new Result();
            }
            return $this->parseOk($pkt);
        });
    }

    /** Sends COM_QUIT and closes the socket. Repeated calls are harmless. */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->sock === null) {
            return;
        }
        try {
            self::drive(function (): void {
                $this->seq = 0;
                $this->writePacket("\x01"); // COM_QUIT
            });
        } catch (Throwable) {
            // The server may already be gone; closing the socket regardless.
        } finally {
            $this->sock->close();
            $this->sock = null;
        }
    }

    // ── TLS ───────────────────────────────────────────────────────────────────

    /**
     * MySQL's upgrade-to-TLS dance: an SSL request packet carrying only the
     * capabilities, then the crypto handshake, then the real handshake response
     * (sent afterwards by connect()). MySQL ships a self-signed certificate with
     * no subject alternative names, so the certificate is encrypted against but
     * not verified — the same PREFERRED stance the official clients take by default.
     */
    private function startTls(): void
    {
        $caps = self::PROTOCOL_41 | self::SECURE_CONNECTION | self::PLUGIN_AUTH | self::SSL;
        $this->writePacket(pack('V', $caps) . pack('V', self::MAX_PACKET) . chr($this->opts->charset) . str_repeat("\x00", 23));
        $this->sock->enableTls($this->host, $this->opts->timeout, null, [], false);
    }

    // ── handshake ─────────────────────────────────────────────────────────────

    private function readHandshake(): void
    {
        $pkt = $this->readPacket(); // the server's greeting, sequence 0
        $pos = 0;
        if (($pkt[0] ?? '') !== "\x0a") {
            throw new Error(0, '', 'unsupported protocol version ' . ord($pkt[0] ?? "\x00"));
        }
        $end = strpos($pkt, "\x00", 1);
        $this->serverVersion = substr($pkt, 1, $end - 1);
        $pos = $end + 1 + 4; // version string + connection id
        $salt = substr($pkt, $pos, 8);
        $pos += 8 + 1; // first salt part + filler
        $pos += 2 + 1 + 2; // capability lower + charset + status flags
        $capsUpper = unpack('v', substr($pkt, $pos, 2))[1];
        $pos += 2;
        $authDataLen = ord($pkt[$pos]);
        $pos += 1 + 10; // auth-data length + reserved
        $part2 = substr($pkt, $pos, max(13, $authDataLen - 8));
        $salt .= substr($part2, 0, 12); // 8 + 12 = the 20-byte scramble salt
        $this->salt = $salt;
        $pos += strlen($part2);
        $end = strpos($pkt, "\x00", $pos);
        $this->authPlugin = $end === false ? substr($pkt, $pos) : substr($pkt, $pos, $end - $pos);
        if (($capsUpper & 0x0000ff00) === 0 && $this->authPlugin === '') {
            $this->authPlugin = 'mysql_native_password'; // no PLUGIN_AUTH byte: a pre-4.1-era greeting
        }
    }

    private function sendHandshakeResponse(): void
    {
        $caps = self::PROTOCOL_41 | self::SECURE_CONNECTION | self::PLUGIN_AUTH;
        if ($this->opts->database !== '') {
            $caps |= self::CONNECT_WITH_DB;
        }
        $scramble = $this->scramble($this->authPlugin, $this->password, $this->salt);
        $payload = pack('V', $caps)
            . pack('V', self::MAX_PACKET)
            . chr($this->opts->charset)
            . str_repeat("\x00", 23)
            . $this->user . "\x00"
            . chr(strlen($scramble)) . $scramble;
        if (($caps & self::CONNECT_WITH_DB) !== 0) {
            $payload .= $this->opts->database . "\x00";
        }
        $payload .= $this->authPlugin . "\x00";
        $this->writePacket($payload);
    }

    /** Walks the server's auth replies to an OK, handling caching_sha2's extra steps. */
    private function readAuthResult(): void
    {
        $guard = 0;
        while (true) {
            if (++$guard > 12) {
                throw new Error(0, '', 'authentication did not settle');
            }
            $pkt = $this->readPacket();
            $first = $pkt[0] ?? '';
            if ($first === "\x00") {
                return; // OK
            }
            if ($first === "\xff") {
                throw self::error($pkt);
            }
            if ($first === "\xfe") { // auth switch request: plugin name + a fresh salt
                $body = substr($pkt, 1);
                $nul = strpos($body, "\x00");
                if ($nul === false) {
                    throw new Error(0, '', 'malformed auth switch request');
                }
                $plugin = substr($body, 0, $nul);
                $salt = substr($body, $nul + 1);
                if (str_ends_with($salt, "\x00")) {
                    $salt = substr($salt, 0, -1);
                }
                $this->writePacket($this->scramble($plugin, $this->password, $salt));
                continue;
            }
            if ($first === "\x01") { // AuthMoreData (caching_sha2_password): [0x01][result]
                $n = ord($pkt[1] ?? "\x00");
                if ($n === 3) { // fast authentication succeeded; an OK packet follows
                    $ok = $this->readPacket();
                    if (($ok[0] ?? '') === "\xff") {
                        throw self::error($ok);
                    }
                    return;
                }
                if ($n === 4) { // full authentication required
                    $this->fullAuth();
                    $verdict = $this->readPacket();
                    if (($verdict[0] ?? '') === "\x00") {
                        return;
                    }
                    if (($verdict[0] ?? '') === "\xff") {
                        throw self::error($verdict);
                    }
                    continue; // anything else: keep walking the replies
                }
                throw new Error(0, '', 'unknown AuthMoreData result ' . $n);
            }
            throw new Error(0, '', 'unexpected auth packet 0x' . bin2hex(substr($pkt, 0, 2)));
        }
    }

    /** Supplies the password for caching_sha2's full authentication: plaintext over TLS, RSA otherwise. */
    private function fullAuth(): void
    {
        if ($this->opts->tls) {
            $this->writePacket($this->password . "\x00");
            return;
        }
        if (!function_exists('openssl_public_encrypt')) {
            throw new Error(0, '', "caching_sha2_password full authentication needs PHP's openssl extension");
        }
        $this->writePacket("\x02"); // ask for the server's RSA public key
        $keyPkt = $this->readPacket();
        $pem = (($keyPkt[0] ?? '') === "\x01") ? substr($keyPkt, 1) : $keyPkt; // skip the AuthMoreData marker
        $pem = rtrim($pem, "\x00 \n\r\t");
        // PyMySQL's sha2_rsa_encrypt, verified against MySQL 8.4: XOR(password + NUL, salt),
        // the trailing NUL included, salt indexed [i % 20], then RSA-OAEP with SHA-1.
        $message = self::xorPassword($this->password . "\x00", $this->salt);
        $encrypted = '';
        if (!openssl_public_encrypt($message, $encrypted, $pem, OPENSSL_PKCS1_OAEP_PADDING)) {
            throw new Error(0, '', 'RSA encryption failed: ' . (openssl_error_string() ?: 'unknown'));
        }
        $this->writePacket($encrypted);
    }

    // ── auth scrambles ────────────────────────────────────────────────────────

    private function scramble(string $plugin, string $password, string $salt): string
    {
        if ($password === '') {
            return ''; // every plugin wants an empty response for an empty password
        }
        return match ($plugin) {
            'mysql_native_password' => self::nativePassword($password, $salt),
            'caching_sha2_password' => self::cachingSha2($password, $salt),
            default => throw new Error(0, '', "authentication plugin not supported: {$plugin}"),
        };
    }

    /** SHA1(password) XOR SHA1(salt, SHA1(SHA1(password))) — the classic 20-byte scramble. */
    private static function nativePassword(string $password, string $salt): string
    {
        $s1 = hash('sha1', $password, true);
        $s2 = hash('sha1', $s1, true);
        return hash('sha1', $salt . $s2, true) ^ $s1;
    }

    /** XOR(SHA256(password), SHA256(SHA256(SHA256(password)) + salt)) — caching_sha2's 32-byte fast-path scramble. */
    private static function cachingSha2(string $password, string $salt): string
    {
        $p1 = hash('sha256', $password, true);
        $p2 = hash('sha256', $p1, true);
        $p3 = hash('sha256', $p2 . $salt, true);
        $out = '';
        for ($i = 0; $i < 32; $i++) {
            $out .= $p1[$i] ^ $p3[$i];
        }
        return $out;
    }

    /** XORs every byte of $password against the salt (truncated to 20 bytes, indexed [i % 20]). */
    private static function xorPassword(string $password, string $salt): string
    {
        $salt = substr($salt, 0, 20);
        $len = strlen($salt);
        $out = '';
        for ($i = 0, $n = strlen($password); $i < $n; $i++) {
            $out .= $password[$i] ^ $salt[$i % $len];
        }
        return $out;
    }

    // ── result parsing ────────────────────────────────────────────────────────

    /** Reads the column-definition packets and the rows that follow, discarding them. */
    private function drainResultSet(string $firstPkt): void
    {
        [$colCount] = self::readLenEnc($firstPkt, 0);
        for ($i = 0; $i < $colCount; $i++) {
            $this->readPacket();
        }
        $this->readPacket(); // EOF
        while (true) {
            $row = $this->readPacket();
            $rf = $row[0] ?? '';
            if (($rf === "\xfe" || $rf === "\x00") && strlen($row) < 9) {
                return;
            }
        }
    }

    /** An OK packet: [0x00][affected rows][last insert id][status][warnings][info]. */
    private function parseOk(string $pkt): Result
    {
        [$affected, $pos] = self::readLenEnc($pkt, 1);
        [$insertId] = self::readLenEnc($pkt, $pos);
        return new Result($affected, $insertId);
    }

    private function columnName(string $pkt): string
    {
        $pos = 0;
        $name = '';
        for ($i = 0; $i < 6; $i++) { // catalog, schema, table, org_table, name, org_name
            [$len, $pos] = self::readLenEnc($pkt, $pos);
            if ($i === 4) {
                $name = substr($pkt, $pos, $len);
            }
            $pos += $len;
        }
        return $name;
    }

    /** @return list<string|null> */
    private function rowValues(string $pkt, int $colCount): array
    {
        $pos = 0;
        $row = [];
        for ($i = 0; $i < $colCount; $i++) {
            if ($pos >= strlen($pkt)) {
                $row[] = null;
                continue;
            }
            if ($pkt[$pos] === "\xfb") {
                $row[] = null;
                $pos++;
                continue;
            }
            [$len, $pos] = self::readLenEnc($pkt, $pos);
            $row[] = substr($pkt, $pos, $len);
            $pos += $len;
        }
        return $row;
    }

    private static function error(string $pkt): Error
    {
        $body = substr($pkt, 1);
        $code = unpack('v', substr($body, 0, 2))[1];
        $pos = 2;
        $sqlState = '';
        if (($body[$pos] ?? '') === '#') {
            $sqlState = substr($body, $pos + 1, 5);
            $pos += 6; // '#' + the 5-byte SQL state
        }
        return new Error($code, $sqlState, substr($body, $pos));
    }

    // ── packet framing ────────────────────────────────────────────────────────

    private function assertOpen(): void
    {
        if ($this->closed || $this->sock === null) {
            throw new ErrClosed();
        }
    }

    private function readExact(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = $this->sock->read($n - strlen($buf), $this->opts->timeout);
            if ($chunk === null) {
                throw new Error(0, '', 'connection closed by server');
            }
            if ($chunk !== '') {
                $buf .= $chunk;
            }
        }
        return $buf;
    }

    private function readPacket(): string
    {
        $header = $this->readExact(4);
        $len = ord($header[0]) | (ord($header[1]) << 8) | (ord($header[2]) << 16);
        $payload = $this->readExact($len);
        $this->seq = ord($header[3]) + 1;
        return $payload;
    }

    private function writePacket(string $payload): void
    {
        $len = strlen($payload);
        $header = chr($len & 0xff) . chr(($len >> 8) & 0xff) . chr(($len >> 16) & 0xff) . chr($this->seq & 0xff);
        $this->sock->write($header . $payload);
        $this->seq++;
    }

    /** @return array{0: int|float|null, 1: int} the value and the position after it */
    private static function readLenEnc(string $d, int $pos): array
    {
        $b = ord($d[$pos]);
        if ($b < 0xfb) {
            return [$b, $pos + 1];
        }
        if ($b === 0xfc) {
            return [unpack('v', substr($d, $pos + 1, 2))[1], $pos + 3];
        }
        if ($b === 0xfd) {
            return [unpack('V', substr($d, $pos + 1, 3) . "\x00")[1], $pos + 4];
        }
        if ($b === 0xfe) { // 64-bit little-endian, built from two 32-bit halves
            $lo = unpack('V', substr($d, $pos + 1, 4))[1];
            $hi = unpack('V', substr($d, $pos + 5, 4))[1];
            return [$lo + $hi * 4294967296, $pos + 9];
        }
        return [null, $pos + 1]; // 0xfb: SQL NULL
    }

    // ── the loop bridge ───────────────────────────────────────────────────────

    /** Turns of the network loop while only kept connections are open, and while one is in flight. */
    private const TURN = 0.002, IDLE = 0.25;
    private static int $inFlight = 0;
    private static int $timer = 0;

    /**
     * Runs $work, which waits on the network loop, to its end. Inside a running
     * app the caller's own fiber is the one that waits — the app's run loop turns
     * the network loop — so this must be called from a fiber (an event handler or
     * `App::go`), never from the UI thread directly. A standalone script drives the
     * loop here instead.
     */
    private static function drive(Closure $work): mixed
    {
        self::$inFlight++;
        try {
            if (App::running()) {
                RunLoop::task(); // a UI callback cannot block: say so before any network work
                if (Loop::scheduler() instanceof Loop) {
                    self::kick(true); // the native-loop fallback (StreamScheduler not installed)
                }
                return $work();
            }
            $done = false;
            $result = $error = null;
            new Fiber(static function () use ($work, &$done, &$result, &$error): void {
                try {
                    $result = $work();
                } catch (Throwable $e) {
                    $error = $e;
                }
                $done = true;
            })->start();
            while (!$done) {
                Loop::get()->tick();
            }
            return $error === null ? $result : throw $error;
        } finally {
            self::$inFlight--;
        }
    }

    /** Has the app's run loop turn the native network loop while it has work to do. */
    private static function kick(bool $starting = false): void
    {
        $fast = self::$inFlight > 0;
        if (!$starting && self::$timer !== 0) {
            return; // a turn is already scheduled
        }
        if (self::$timer !== 0) {
            RunLoop::cancel(self::$timer);
        }
        $loop = Loop::get();
        $next = $starting ? 0.0 : $loop->nextTimerIn();
        $delay = $fast ? self::TURN : self::IDLE;
        if ($next !== null) {
            $delay = $loop->isWatchingStreams() ? min($delay, $next) : $next;
        }
        self::$timer = RunLoop::timer($delay, static function (): void {
            self::$timer = 0;
            Loop::get()->turn();
            if (!Loop::get()->isIdle()) {
                self::kick();
            }
        });
    }
}