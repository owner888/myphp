<?php

declare(strict_types=1);

namespace MyPHP\Platform\iOS;

use MyPHP\Platform;
use MyPHP\Platform\{DataStore, DataStoreOptions, Menu};

final class AppController implements Platform\AppController
{
    private string $badge = '';

    public function setActivationPolicy(\MyPHP\ActivationPolicy $policy): void {}

    public function activate(): void {}

    public function hide(): void {}

    public function unhide(): void {}

    public function isHidden(): bool
    {
        return false;
    }

    public function isActive(): bool
    {
        return \MyPHP\Native\iOS::ffi()->myphp_ios_is_app_active() > 0;
    }

    public function setBadge(string $label): void
    {
        throw new Platform\Unsupported('Dock is not supported on iOS');
    }

    public function badge(): string
    {
        throw new Platform\Unsupported('Dock is not supported on iOS');
    }

    public function bounce(bool $critical): int
    {
        throw new Platform\Unsupported('Dock is not supported on iOS');
    }

    public function cancelBounce(int $id): void
    {
        throw new Platform\Unsupported('Dock is not supported on iOS');
    }

    public function setDockIcon(string $png): void
    {
        throw new Platform\Unsupported('Dock is not supported on iOS');
    }

    public function setDockMenu(?Menu $menu): void
    {
        throw new Platform\Unsupported('Dock is not supported on iOS');
    }

    public function newDataStore(DataStoreOptions $opts): DataStore
    {
        return $opts->ephemeral ? new EphemeralStore() : new NamedStore($opts->id);
    }

    public function clearBrowsingData(?DataStore $store, int $types): void
    {
        if ($store instanceof NamedStore && $types === \MyPHP\SiteData::ALL) {
            $store->clear();
            return;
        }
        $this->rejectStoreAccess($store);
    }

    private function rejectStoreAccess(?DataStore $store): void
    {
        if ($store !== null) {
            throw new Platform\Unsupported('Direct website data access is unavailable on iOS');
        }
    }

    public function listCookies(?DataStore $store): array
    {
        $this->rejectStoreAccess($store);
        return [];
    }

    public function setCookie(?DataStore $store, \MyPHP\Cookie $cookie): void
    {
        $this->rejectStoreAccess($store);
    }

    public function deleteCookie(?DataStore $store, string $name, string $domain, string $path): void
    {
        $this->rejectStoreAccess($store);
    }

    public function clearCookies(?DataStore $store): void
    {
        $this->rejectStoreAccess($store);
    }

    public function compileContentRules(string $id, string $identifier, string $rules): ContentRuleList
    {
        return ContentRuleList::compile($id, $identifier, $rules);
    }

    public function showAboutPanel(\MyPHP\AboutPanelOptions $opts): void
    {
        throw new Platform\Unsupported('showAboutPanel is not supported on iOS');
    }

    public function preferredLanguages(): array
    {
        return \MyPHP\Native\SystemLocale::preferredLanguages();
    }

    public function savedLocale(): ?string
    {
        return \MyPHP\Native\SystemLocale::savedLocale();
    }

    public function saveLocale(string $tag): bool
    {
        \MyPHP\Native\SystemLocale::saveLocale($tag);
        return true;
    }

    public function region(): \MyPHP\Region
    {
        return \MyPHP\Native\SystemLocale::region();
    }

    public function addRecentDocument(string $path): void {}

    public function clearRecentDocuments(): void {}
}
