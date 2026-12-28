<?php

namespace servd\AssetStorage\StaticCache\Jobs;

use craft\queue\BaseJob;
use servd\AssetStorage\StaticCache\Purge;

class PurgeTagJob extends BaseJob
{
    public $tag;
    // Set on jobs queued by older versions of the plugin
    public $triggers;

    public function execute($queue): void
    {
        Purge::tags([$this->tag]);
    }

    protected function defaultDescription(): ?string
    {
        return 'Purge Servd static caches for tag';
    }
}
