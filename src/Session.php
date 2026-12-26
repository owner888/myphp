<?php

declare(strict_types=1);

namespace MyPHP;

/**
 * A website data store of pages: their cookies, local and
 * session storage, IndexedDB, caches and service workers, which the pages
 * of a session share and the pages of other sessions don't see, as
 * Electron's partitions. A page shows in the default session unless its
 * PageOptions::$session names another:
 *
 *     $work = Session::newSession('work');          // kept on disk, as the default one
 *     $private = Session::newEphemeralSession();   // in memory only
 *     new Window(new WindowOptions(url: 'https://example.com', page: new PageOptions(session: $work)));
 *     $list = $work->cookies->list();
 *     $work->clearData(SiteData::ALL);
 *
 * Two accounts of a service side by side, a private window, a preview that
 * must not see the user's sign-ins. A window window.open opens keeps its
 * opener's session; web views in native UI take a session too; the
 * schemes Protocol serves serve every session's pages. A session
 * newSession makes keeps its data on disk from macOS 14 on; before, in
 * memory until the app quits, still apart from the other sessions'.
 */
final class Session
{
    /** Reads and changes the session's cookies, as Cookies does those of the default session. */
    public readonly CookiesModule $cookies;
    /** The backend's store, made when a page of the session or a call first needs it; null for the default session's. */
    private ?Platform\DataStore $store = null;
    /** How many pages use it: the last of an ephemeral session's takes its data with it. */
    private int $pages = 0;

    private static ?self $default = null;
    /** @var array<string, self> the sessions newSession made, by name */
    private static array $named = [];

    private function __construct(
        private readonly string $name,
        private readonly bool $ephemeral,
    ) {
        $this->cookies = new CookiesModule($this);
    }

    /** The default session, which pages show in unless their PageOptions::$session names another: its cookies are Cookies', and App::clearBrowsingData clears all of its data. */
    public static function defaultSession(): self
    {
        return self::$default ??= new self('', false);
    }

    /**
     * The persistent session of $name, which keeps its data on disk from
     * one run of the app to the next, as the default one does: every call
     * with the same name returns the same session. The
     * name is any text but "", which the app keeps from run to run to find
     * the session's data again. On iOS 17+, isolated WebKit views have
     * separate named stores for scripted and scriptless pages.
     */
    public static function newSession(string $name): self
    {
        if ($name === '') {
            throw new \InvalidArgumentException(
                'myphp: newSession needs a name; defaultSession() returns the default session',
            );
        }
        return self::$named[$name] ??= new self($name, false);
    }

    /**
     * A new session that keeps its data in memory and writes nothing to
     * disk, as a browser's private window: its data goes when the last page
     * using it closes, and the next page that uses it starts with none.
     * Cookies set before its first page opens go to that page (the reference implementation's
     * NewEphemeralSession).
     */
    public static function newEphemeralSession(): self
    {
        return new self('', true);
    }

    /** The name of a session newSession made, "" for the default session and ephemeral ones. */
    public function name(): string
    {
        return $this->name;
    }

    /** Whether the session keeps its data in memory only (newEphemeralSession). */
    public function isEphemeral(): bool
    {
        return $this->ephemeral;
    }

    /**
     * Deletes the data of $types (SiteData bits) the session's pages
     * stored, as SiteData::COOKIES | SiteData::LOCAL_STORAGE, or
     * SiteData::ALL when the user signs out. Open pages
     * keep what they hold in memory until they reload. It returns once
     * WebKit is done. On iOS close all pages first and call clearData(SiteData::ALL)
     * in an app task to clear both partitions of a named session.
     */
    public function clearData(int $types): void
    {
        if ($types !== 0) {
            $controller = self::controller();
            $store = $this->dataStore();
            if ($store instanceof Platform\iOS\NamedStore && $this->pages !== 0) {
                throw new \LogicException('Close the session’s iOS pages before clearing website data');
            }
            $controller->clearBrowsingData($store, $types);
        }
    }

    /**
     * The UUID of a session's name, the same at every run: the first 16
     * bytes of its SHA-256, as a version 8 UUID (RFC 9562; the reference implementation's
     * sessionID), which names its WKWebsiteDataStore.
     * @internal
     */
    public static function id(string $name): string
    {
        $b = substr(hash('sha256', "myphp session $name", true), 0, 16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x80);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);
        return (
            substr($h, 0, 8)
            . '-'
            . substr($h, 8, 4)
            . '-'
            . substr($h, 12, 4)
            . '-'
            . substr($h, 16, 4)
            . '-'
            . substr($h, 20)
        );
    }

    /**
     * @internal the backend's store of the session, made if needed: null
     * for the default session; a persistent one's identified by its UUID,
     * and on Linux kept in directories of its own
     */
    public function dataStore(): ?Platform\DataStore
    {
        if ($this === self::$default) {
            self::controller();
            return null;
        }
        if ($this->store === null) {
            $dataDir = $cacheDir = '';
            if (!$this->ephemeral && PHP_OS_FAMILY === 'Linux') {
                $dataDir = App::path(PathName::UserData) . '/Sessions/' . self::id($this->name);
                $cacheDir = App::path(PathName::Cache) . '/Sessions/' . self::id($this->name);
            }
            $this->store = self::controller()
                ->newDataStore(
                    new Platform\DataStoreOptions(
                        $this->ephemeral ? '' : self::id($this->name),
                        $this->ephemeral,
                        $dataDir,
                        $cacheDir,
                    ),
                );
        }
        return $this->store;
    }

    /** @internal the backend's controller of the stores, which needs the running app */
    public static function controller(): Platform\AppController
    {
        App::running()
            || throw new \RuntimeException(
                'myphp: sessions and cookies need the running app (call them from App::whenReady)',
            );
        return App::backend()->app();
    }

    /** @internal a page uses the session: the store its web view's configuration names, null for the default session */
    public function attach()
    {
        if ($this === self::$default) {
            return null;
        }
        $store = $this->dataStore();
        $this->pages++;
        return $store;
    }

    /** @internal a page that used the session is gone: with the last page of an ephemeral session its store goes, and its data */
    public function detach(): void
    {
        if ($this === self::$default || $this->pages === 0) {
            return;
        }
        if (--$this->pages === 0 && $this->ephemeral && $this->store !== null) {
            $this->store->close();
            $this->store = null;
        }
    }
}
