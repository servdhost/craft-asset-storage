<?php

namespace servd\AssetStorage\StaticCache;

use Craft;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use servd\AssetStorage\Plugin;

/**
 * Servd's edge static caching: the Cache-Tag header Cloudflare indexes pages by, and the requests asking
 * Servd to purge them. Servd adds the environment's tag prefix to purged tags itself.
 */
class EdgeCache
{
    const CLEAR_URL = 'https://app.servd.host/clear-edge-caches';

    // Servd's ingress reads all of a response's headers into an 8KB buffer, and answers with a 502 if they don't
    // fit, so the Cache-Tag header is kept to about half of that to leave room for the others. Cloudflare's own
    // limit is 16KB
    const CACHE_TAG_MAX_BYTES = 4000;

    // How much one request asks Servd to purge. Servd refuses more than 1000 tags or 500 URLs, or a list of
    // tags over 128KB or URLs over 256KB
    const TAGS_PER_REQUEST = 500;
    const URLS_PER_REQUEST = 100;
    const TAGS_MAX_BYTES = 128000;
    const URLS_MAX_BYTES = 256000;

    // Purges only the pages the environment has served, which all carry its tag prefix as a tag
    const SCOPE_PAGES = 'pages';
    // Purges everything served from the environment's hostnames, as well as its asset CDN
    const SCOPE_ALL = 'all';

    public static function isEnabled(): bool
    {
        return Env::flag('SERVD_EDGE_CACHING');
    }

    public static function tagPrefix(): ?string
    {
        $prefix = Env::string('SERVD_EDGE_CACHE_TAG_PREFIX');
        if ($prefix === null || !preg_match('/^[A-Za-z0-9]{1,64}$/', $prefix)) {
            return null;
        }
        return $prefix;
    }

    /**
     * Sets the Cache-Tag header for a page: the environment's prefix, then each tag under it. Tags in
     * $droppable are left out if the header would otherwise be too long, and if it's still too long, the
     * page isn't edge cached at all, as it couldn't be purged.
     */
    public static function setCacheTagHeader(array $tags, array $droppable = []): void
    {
        $headers = Craft::$app->getResponse()->getHeaders();
        $prefix = static::tagPrefix();

        if ($prefix === null) {
            Craft::warning('SERVD_EDGE_CACHE_TAG_PREFIX is missing, so this page will not be edge cached', __METHOD__);
            static::preventEdgeCaching();
            return;
        }

        // Tags the project set itself are kept
        $existing = $headers->get('Cache-Tag');
        $existing = is_string($existing) && trim($existing) !== '' ? trim($existing) : null;

        $value = static::cacheTagValue($existing, $prefix, $tags);
        if (strlen($value) > static::CACHE_TAG_MAX_BYTES && !empty($droppable)) {
            $droppable = array_flip($droppable);
            $tags = array_filter($tags, function ($tag) use ($droppable) {
                return !isset($droppable[$tag]);
            });
            $value = static::cacheTagValue($existing, $prefix, $tags);
        }

        if (strlen($value) > static::CACHE_TAG_MAX_BYTES) {
            Craft::warning('This page has too many cache tags to be edge cached (' . strlen($value) . ' bytes)', __METHOD__);
            $headers->remove('Cache-Tag');
            static::preventEdgeCaching();
            return;
        }

        $headers->set('Cache-Tag', $value);
    }

    /**
     * Stops Cloudflare caching the current response, without changing what browsers or Servd's origin
     * static cache do with it
     */
    public static function preventEdgeCaching(): void
    {
        Craft::$app->getResponse()->getHeaders()->set('Cloudflare-CDN-Cache-Control', 'no-store');
    }

    public static function purgeTags(array $tags): void
    {
        $tags = array_values(array_unique(array_filter(array_map('trim', $tags))));
        foreach (static::chunk($tags, static::TAGS_PER_REQUEST, static::TAGS_MAX_BYTES) as $chunk) {
            static::send(['tags' => implode(',', $chunk)]);
        }
    }

    public static function purgeUrls(array $urls): void
    {
        $urls = static::normalizeUrls($urls);
        foreach (static::chunk($urls, static::URLS_PER_REQUEST, static::URLS_MAX_BYTES) as $chunk) {
            static::send(['urls' => implode(',', $chunk)]);
        }
    }

    /**
     * Splits values into lists of at most $maxCount whose comma separated length is at most $maxBytes. A value
     * too long to fit in any is left out, as Servd would refuse it
     */
    public static function chunk(array $values, int $maxCount, int $maxBytes): array
    {
        $chunks = [];
        $chunk = [];
        $bytes = 0;
        foreach ($values as $value) {
            $length = strlen($value);
            if ($length > $maxBytes) {
                Craft::warning('Not asking Servd to purge a value of ' . $length . ' bytes, as it would be refused', __METHOD__);
                continue;
            }
            $lengthWithComma = empty($chunk) ? $length : $length + 1;
            if (count($chunk) >= $maxCount || $bytes + $lengthWithComma > $maxBytes) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 0;
                $lengthWithComma = $length;
            }
            $chunk[] = $value;
            $bytes += $lengthWithComma;
        }
        if (!empty($chunk)) {
            $chunks[] = $chunk;
        }
        return $chunks;
    }

    public static function purgeEnvironment(string $scope = self::SCOPE_PAGES): void
    {
        static::send($scope === static::SCOPE_PAGES ? ['scope' => static::SCOPE_PAGES] : []);
    }

    private static function cacheTagValue(?string $existing, string $prefix, array $tags): string
    {
        $cacheTags = $existing === null ? [] : [$existing];
        $cacheTags[] = $prefix;
        foreach (array_unique($tags) as $tag) {
            $cacheTags[] = $prefix . ':' . $tag;
        }
        return implode(',', $cacheTags);
    }

    /**
     * Adds the other trailing slash version of each URL, as either may have been cached
     */
    private static function normalizeUrls(array $urls): array
    {
        $urls = array_values(array_filter($urls, function ($url) {
            return is_string($url) && preg_match('#^https?://[^/]+#i', $url);
        }));
        foreach ($urls as $url) {
            $urlParts = parse_url($url);
            if (empty($urlParts['host']) || empty($urlParts['path']) || $urlParts['path'] == '/') {
                continue;
            }
            $query = isset($urlParts['query']) ? '?' . $urlParts['query'] : '';
            $base = $urlParts['scheme'] . '://' . $urlParts['host'] . (isset($urlParts['port']) ? ':' . $urlParts['port'] : '');
            if (substr($urlParts['path'], -1) == '/') {
                $urls[] = $base . substr($urlParts['path'], 0, -1) . $query;
            } else {
                $urls[] = $base . $urlParts['path'] . '/' . $query;
            }
        }
        return array_values(array_unique($urls));
    }

    private static function send(array $payload): void
    {
        $settings = Plugin::getInstance()->getSettings();

        $environment = Env::string('ENVIRONMENT');
        if (empty($environment)) {
            throw new Exception('No ENVIRONMENT environment variable detected');
        }

        $url = Env::string('SERVD_CLEAR_EDGE_CACHES_URL') ?: static::CLEAR_URL;

        try {
            $client = new Client();
            $response = $client->post($url, [
                'json' => array_merge($payload, [
                    'slug' => $settings->getProjectSlug(),
                    'environment' => $environment,
                    'key' => $settings->getSecurityKey(),
                ]),
                'connect_timeout' => 5,
                'timeout' => 15,
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new Exception("Failed to contact Servd's edge cache clear endpoint: " . $e->getMessage());
        }

        $status = $response->getStatusCode();
        $body = json_decode((string)$response->getBody(), true);
        if ($status < 200 || $status >= 300 || !is_array($body) || ($body['status'] ?? null) !== 'success') {
            $message = is_array($body) && !empty($body['message']) ? $body['message'] : 'HTTP ' . $status;
            throw new Exception("Servd's edge cache clear endpoint refused the request: " . $message);
        }
    }
}
