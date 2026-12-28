<?php

namespace servd\AssetStorage\controllers;

use Craft;
use craft\web\Controller;
use craft\helpers\App;
use servd\AssetStorage\Plugin;
use servd\AssetStorage\StaticCache\EdgeCache;
use yii\web\NotFoundHttpException;

class CsrfTokenController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function actionGetToken()
    {
        $settings = Plugin::$plugin->getSettings();
        if ((!App::env('SERVD_CACHE_ENABLED') && !EdgeCache::isEnabled() && !$settings->forceEnableStaticCachingControllers) || !$settings->injectCors) {
            throw new NotFoundHttpException();
        }

        if (EdgeCache::isEnabled()) {
            Craft::$app->getResponse()->getHeaders()->set('Cache-Control', 'no-store, private');
        }

        $req = Craft::$app->getRequest();

        return $this->asJson([
            'token' => $req->getCsrfToken(),
            'name' => $req->csrfParam,
        ]);
    }
}
