<?php

declare(strict_types=1);

namespace MyPHP\Platform;

/** Application level native features. */
interface AppController
{
    public function setActivationPolicy(\MyPHP\ActivationPolicy $policy): void;

    /** Brings the app to the front. */
    public function activate(): void;

    public function hide(): void;

    public function unhide(): void;

    public function isHidden(): bool;

    /** Whether the app is the active one: in front on macOS, with a window that has the keyboard elsewhere. */
    public function isActive(): bool;

    public function setBadge(string $label): void;

    public function badge(): string;

    /** Requests the user's attention; returns an id for cancelBounce. */
    public function bounce(bool $critical): int;

    public function cancelBounce(int $id): void;

    /** Another icon of the app, a PNG; '' restores the app's. Throws for what is no image. */
    public function setDockIcon(string $png): void;

    /** The menu of the Dock icon (macOS); null removes it. */
    public function setDockMenu(?Menu $menu): void;

    /**
     * A website data store other than the default one (the reference implementation's
     * NewDataStore), for a session (\MyPHP\Session), which newPage and the
     * calls below take; the core closes it with DataStore::close.
     */
    public function newDataStore(DataStoreOptions $opts): DataStore;

    /**
     * Deletes the data of $types (\MyPHP\SiteData bits) pages stored in
     * $store, null for the default one. The
     * calls of the stores return once the engine is done, the run loop
     * turning meanwhile, where the reference implementation's take a function they call then.
     */
    public function clearBrowsingData(?DataStore $store, int $types): void;

    /** Every cookie of $store, null for the default one. @return list<\MyPHP\Cookie> */
    public function listCookies(?DataStore $store): array;

    /** Adds the cookie, normalized, or replaces the one of its name, domain and path. */
    public function setCookie(?DataStore $store, \MyPHP\Cookie $cookie): void;

    /** Deletes the cookie of the name, domain and path, which none is no error. */
    public function deleteCookie(?DataStore $store, string $name, string $domain, string $path): void;

    /** Deletes the cookies of $store, its other data kept. */
    public function clearCookies(?DataStore $store): void;

    /**
     * A content rule list of $rules, in WebKit's content blocker format
     *: the list kept as $identifier
     * (\MyPHP\ContentRules::identifier) where the engine keeps compiled
     * lists, else $rules compiled, kept as $identifier, and the lists kept
     * for $id under other identifiers removed (ContentRules::stale). A
     * handle Page::setContentRules takes; throws with what is wrong.
     */
    public function compileContentRules(string $id, string $identifier, string $rules): mixed;

    public function showAboutPanel(\MyPHP\AboutPanelOptions $opts): void;

    /** The languages the user reads, most preferred first. @return list<string> */
    public function preferredLanguages(): array;

    /** The language the app chose in an earlier run where the system keeps it, '' for none; null where the system keeps none, which the core's file then does. */
    public function savedLocale(): ?string;

    /** Keeps the language the app chose where the system keeps it ('' forgets it); false where the system keeps none. */
    public function saveLocale(string $tag): bool;

    /** The user's regional formats: their locale, first weekday (-1 unknown) and hour cycle (0 unknown). */
    public function region(): \MyPHP\Region;

    /** Tells the system $path (absolute) is a document the app opened: AppKit's recent documents, GTK's recent files. */
    public function addRecentDocument(string $path): void;

    /** Removes the app's recent documents the system keeps, those of earlier runs too. */
    public function clearRecentDocuments(): void;
}
