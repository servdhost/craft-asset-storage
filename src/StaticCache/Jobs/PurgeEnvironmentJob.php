<?php

namespace servd\AssetStorage\StaticCache\Jobs;

use craft\queue\BaseJob;
use servd\AssetStorage\StaticCache\Purge;

class PurgeEnvironmentJob extends BaseJob
{
    // Whether to clear the origin static cache, if it's enabled
    public $origin = true;
    // Which edge caches to purge afterwards: EdgeCache::SCOPE_PAGES, EdgeCache::SCOPE_ALL or none
    public $edge = null;

    public function execute($queue): void
    {
        Purge::environment((bool)$this->origin, $this->edge);
    }

    protected function defaultDescription(): ?string
    {
        if (!$this->origin) {
            return 'Purge Servd edge static caches';
        }
        return $this->edge === null ? 'Purge Servd static origin cache' : 'Purge Servd static caches';
    }
}
