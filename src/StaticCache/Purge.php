<?php

namespace servd\AssetStorage\StaticCache;

use Craft;
use craft\helpers\App;
use Exception;
use Redis;
use servd\AssetStorage\Plugin;

/**
 * Purges Servd's origin static cache and then its edge caches. The edge is always purged second, as it
 * fetches pages through the origin cache and would otherwise cache the stale copies again.
 */
class Purge
{
    const ORIGIN_URL_BATCH_SIZE = 50;

    public static function originEnabled(): bool
    {
        return extension_loaded('redis')
            && Env::flag('SERVD_CACHE_ENABLED')
            && !empty(App::env('REDIS_STATIC_CACHE_DB'))
            && !empty(App::env('REDIS_HOST'))
            && !empty(App::env('REDIS_PORT'));
    }

    public static function anyEnabled(): bool
    {
        return static::originEnabled() || EdgeCache::isEnabled();
    }

    /**
     * @param callable|null $progress Called with the fraction of the origin purge that's done
     */
    public static function tags(array $tags, ?callable $progress = null): void
    {
        $tags = array_values($tags);

        if (static::originEnabled()) {
            $tagsService = Plugin::getInstance()->get('tags');
            $count = count($tags);
            foreach ($tags as $i => $tag) {
                if ($progress) {
                    $progress($i / $count);
                }
                $tagsService->iterateUrlsForTag($tag, function ($urls) use ($tagsService) {
                    static::purgeOriginUrls($urls, $tagsService);
                });
            }
        }

        if (EdgeCache::isEnabled()) {
            EdgeCache::purgeTags($tags);
        }
    }

    /**
     * @param callable|null $progress Called with the fraction of the origin purge that's done
     */
    public static function urls(array $urls, ?callable $progress = null): void
    {
        $urls = array_values($urls);

        if (static::originEnabled()) {
            $tagsService = Plugin::getInstance()->get('tags');
            $chunks = array_chunk($urls, static::ORIGIN_URL_BATCH_SIZE);
            $count = count($chunks);
            foreach ($chunks as $i => $chunk) {
                if ($progress) {
                    $progress($i / $count);
                }
                static::purgeOriginUrls($chunk, $tagsService);
            }
        }

        if (EdgeCache::isEnabled()) {
            EdgeCache::purgeUrls($urls);
        }
    }

    /**
     * @param bool $origin Whether to clear the origin static cache, if it's enabled
     * @param string|null $edgeScope Which edge caches to purge (EdgeCache::SCOPE_PAGES or SCOPE_ALL), or none
     */
    public static function environment(bool $origin, ?string $edgeScope): void
    {
        if ($origin && static::originEnabled()) {
            static::clearOriginCache();
        }

        if ($edgeScope !== null) {
            EdgeCache::purgeEnvironment($edgeScope);
        }
    }

    private static function purgeOriginUrls(array $urls, Tags $tagsService): void
    {
        try {
            Ledge::purgeUrls($urls);
            foreach ($urls as $url) {
                $tagsService->clearTagsForUrl($url);
            }
        } catch (Exception $e) {
            throw new Exception("Failed to purge all urls: " . $e->getMessage());
        }
    }

    private static function clearOriginCache(): void
    {
        $redisDb = intval(App::env('REDIS_STATIC_CACHE_DB'));
        $redis = new Redis();

        try {
            // Clear out content
            $redis->connect(App::env('REDIS_HOST'), App::env('REDIS_PORT'), 5);
            $redis->select($redisDb);
            $redis->flushDb(true);
            $redis->close();
        } catch (Exception $e) {
            Craft::error($e->getMessage(), __METHOD__);
        }

        try {
            // Clear out metadata - ledge stores cached redirects here
            $qlessHost = str_ireplace('-redis.', '-redis-qless.', App::env('REDIS_HOST'));
            $redis->connect($qlessHost, App::env('REDIS_PORT'), 5);
            $redis->select($redisDb);
            $redis->flushDb(true);
            $redis->close();
        } catch (Exception $e) {
            // Do nothing - this is expected most of the time
        }
    }
}
