<?php

namespace servd\AssetStorage\StaticCache\Jobs;

use craft\queue\BaseJob;
use servd\AssetStorage\StaticCache\Purge;

class PurgeTagsJob extends BaseJob
{
    public $tags;

    public function execute($queue): void
    {
        Purge::tags($this->tags, function ($progress) use ($queue) {
            $this->setProgress($queue, $progress);
        });
    }

    protected function defaultDescription(): ?string
    {
        return 'Purge Servd static caches for tags';
    }
}
