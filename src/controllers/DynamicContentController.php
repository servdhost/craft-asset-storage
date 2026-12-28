<?php

namespace servd\AssetStorage\controllers;

use Craft;
use craft\web\Controller;
use craft\web\Request;
use craft\helpers\App;
use servd\AssetStorage\Plugin;
use servd\AssetStorage\StaticCache\EdgeCache;
use yii\web\NotFoundHttpException;

class DynamicContentController extends Controller
{
    protected array|bool|int $allowAnonymous = true;
    public $enableCsrfValidation = false;

    public function actionGetContent()
    {
        $settings = Plugin::$plugin->getSettings();
        $isLocal = in_array(App::env('ENVIRONMENT') ?? App::env('CRAFT_ENVIRONMENT'), ['local', 'dev'], true);

        if (!$isLocal && ((!App::env('SERVD_CACHE_ENABLED') && !EdgeCache::isEnabled() && !$settings->forceEnableStaticCachingControllers) || $settings->disableDynamic)) {
            throw new NotFoundHttpException();
        }

        /** @var Request $req */
        $req = Craft::$app->getRequest();
        if ($req->getIsCpRequest()) {
            return $this->asFailure('Not to be used with control panel requests');
        }

        if (EdgeCache::isEnabled()) {
            Craft::$app->getResponse()->getHeaders()->set('Cache-Control', 'no-store, private');
        }

        $seomatic = Craft::$app->plugins->getPlugin('seomatic');
        if (!empty($seomatic)) {
            $seomatic::$plugin->settings->renderEnabled = false;
        }

        if ($req->isPost) {
            //Ajax requests arrive via POST and contain multiple blocks
            $blocks = json_decode($req->getRawBody(), true);

            $response = ['blocks' => []];

            foreach ($blocks as $block) {
                if (!isset($block['id']) || !isset($block['siteId']) || !isset($block['template']) || !isset($block['args'])) {
                    Craft::warning('Invalid dynamic block request - required parameter missing', 'servd-asset-storage');
                    continue;
                }
                $id = $block['id'];
                $siteId = $block['siteId'];
                $template = base64_decode($block['template']);
                $template = Craft::$app->getSecurity()->validateData($template);
                if (empty($template)) {
                    Craft::warning('Invalid dynamic block request - supplied template failed security check: ' . $block['template'] , 'servd-asset-storage');
                    continue;
                }
                $args = unserialize(gzuncompress(base64_decode($block['args'])), ['allowed_classes' => false]);
                $args = $this->rehydrateArgs($args);

                Craft::$app->getSites()->setCurrentSite($siteId);
                $output = Craft::$app->getView()->renderPageTemplate($template, $args);
                $response['blocks'][] = [
                    'id' => $id,
                    'html' => $output
                ];
            }

            return $this->asJson($response);
        } else {
            //ESI can only use get requests and only contain a single block

            if (App::env('SERVD_ESI_ENABLED') !== 'true') {
                throw new NotFoundHttpException();
            }

            //Make sure the request has a blocks query param
            $blocks = $req->getQueryParam('blocks');
            if (empty($blocks)) {
                return $this->asFailure('No blocks specified');
            }

            $blocks = unserialize(gzuncompress(base64_decode($blocks)), ['allowed_classes' => false]);

            $response = ['blocks' => []];
            foreach ($blocks as $block) {
                if (!isset($block['id']) || !isset($block['siteId']) || !isset($block['template']) || !isset($block['args'])) {
                    Craft::warning('Invalid dynamic block request - required parameter missing', 'servd-asset-storage');
                    continue;
                }
                $id = $block['id'];
                $siteId = $block['siteId'];
                $template = Craft::$app->getSecurity()->validateData($block['template']);
                if (empty($template)) {
                    Craft::warning('Invalid dynamic block request - supplied template failed security check: ' . $block['template'], 'servd-asset-storage');
                    continue;
                }
                $args = $block['args'];
                $args = $this->rehydrateArgs($args);

                Craft::$app->getSites()->setCurrentSite($siteId);
                $output = Craft::$app->getView()->renderPageTemplate($template, $args);
                $response['blocks'][] = [
                    'id' => $id,
                    'html' => $output
                ];
            }

            $resp = $this->asJson($response);
            $resp->formatters[\yii\web\Response::FORMAT_JSON] = [
                'class' => 'yii\web\JsonResponseFormatter',
                'encodeOptions' => JSON_UNESCAPED_UNICODE
            ];
            return $resp;
        }
    }

    private function rehydrateArgs($a)
    {
        $hydrated = [];
        $elements = \Craft::$app->getElements();
        foreach ($a as $key => $el) {
            if (is_scalar($el) || is_bool($el) || is_null($el)) {
                $hydrated[$key] = $el;
                continue;
            }
            if (is_array($el)) {
                if (isset($el['servdShouldHydrate']) && isset($el['type']) && isset($el['id'])) {
                    $hydrated[$key] = $elements->getElementById($el['id'], $el['type']);
                } else {
                    $hydrated[$key] = $this->rehydrateArgs($el);
                }
                continue;
            }
        }
        return $hydrated;
    }
}
