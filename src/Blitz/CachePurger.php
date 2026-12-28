<?php

namespace servd\AssetStorage\Blitz;

use putyourlightson\blitz\drivers\purgers\BaseCachePurger;
use putyourlightson\blitz\events\RefreshCacheEvent;
use putyourlightson\blitz\helpers\SiteUriHelper;
use Craft;
use craft\helpers\Queue;
use servd\AssetStorage\StaticCache\EdgeCache;
use servd\AssetStorage\StaticCache\Jobs\PurgeUrlsJob;
use servd\AssetStorage\StaticCache\Jobs\PurgeEnvironmentJob;
use servd\AssetStorage\StaticCache\Purge;
use servd\AssetStorage\StaticCache\StaticCache;

class CachePurger extends BaseCachePurger
{
    // Static
    // =========================================================================

    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return 'Servd Static Cache Purger';
    }

    // Public Methods
    // =========================================================================

    /**
     * @inheritdoc
     */
    public function purgeUrisWithProgress(array $siteUris, callable $setProgressHandler = null): void
    {
        $count = 0;
        $total = count($siteUris);
        $label = 'Purging {total} pages.';

        if (is_callable($setProgressHandler)) {
            $progressLabel = Craft::t('blitz', $label, ['total' => $total]);
            call_user_func($setProgressHandler, $count, $total, $progressLabel);
        }

        // Purges the origin static cache first, then the edge
        if (Purge::anyEnabled()) {
            $urls = SiteUriHelper::getUrlsFromSiteUris($siteUris);
            Queue::push(new PurgeUrlsJob(['urls' => $urls]), StaticCache::purgePriority());
        }

        $count = $total;

        if (is_callable($setProgressHandler)) {
            $progressLabel = Craft::t('blitz', $label, ['total' => $total]);
            call_user_func($setProgressHandler, $count, $total, $progressLabel);
        }
    }

    /**
     * @inheritdoc
     */
    public function purgeAll(callable $setProgressHandler = null, bool $queue = true): void
    {
        $event = new RefreshCacheEvent();
        $this->trigger(self::EVENT_BEFORE_PURGE_ALL_CACHE, $event);

        if (!$event->isValid) {
            return;
        }

        if (!Purge::anyEnabled()) {
            return;
        }

        // Pages Blitz serves from its own cache carry no cache tags, so the edge is purged by hostname
        Queue::push(new PurgeEnvironmentJob([
            'origin' => true,
            'edge' => EdgeCache::isEnabled() ? EdgeCache::SCOPE_ALL : null,
        ]), StaticCache::purgePriority());

        if ($this->hasEventHandlers(self::EVENT_AFTER_PURGE_ALL_CACHE)) {
            $this->trigger(self::EVENT_AFTER_PURGE_ALL_CACHE, $event);
        }
    }

    /**
     * @inheritdoc
     */
    public function test(): bool
    {
        return true; //TODO
    }

    /**
     * @inheritdoc
     */
    public function getSettingsHtml(): ?string
    {
        return Craft::$app->getView()->renderTemplate('servd-blitz/settings', [
            'purger' => $this,
        ]);
    }
}