<?php

namespace servd\AssetStorage\StaticCache\Jobs;

use craft\queue\BaseJob;
use servd\AssetStorage\StaticCache\Purge;

class PurgeUrlsJob extends BaseJob
{
    public $urls;

    public function execute($queue): void
    {
        Purge::urls($this->urls, function ($progress) use ($queue) {
            $this->setProgress($queue, $progress);
        });
    }

    protected function defaultDescription(): ?string
    {
        return 'Purge Servd static caches for URLs';
    }
}
