<?php

namespace servd\AssetStorage\StaticCache;

use Craft;
use craft\base\Component;
use craft\base\NestedElementInterface;
use servd\AssetStorage\Plugin;
use yii\base\Event;
use craft\base\Element;
use craft\elements\db\ElementQuery;
use craft\elements\Entry;
use craft\events\DefineHtmlEvent;
use craft\events\ElementEvent;
use craft\events\ElementStructureEvent;
use craft\events\MoveElementEvent;
use craft\events\PopulateElementEvent;
use craft\events\RegisterCacheOptionsEvent;
use craft\events\SectionEvent;
use craft\events\TemplateEvent;
use craft\helpers\App;
use craft\helpers\ElementHelper;
use craft\helpers\UrlHelper;
use craft\helpers\Queue;
use craft\services\Elements;
use craft\services\Entries;
use craft\services\Structures;
use craft\utilities\ClearCaches;
use craft\web\Application;
use craft\web\View;
use craft\queue\BaseJob;
use servd\AssetStorage\StaticCache\Jobs\PurgeTagsJob;
use servd\AssetStorage\StaticCache\Jobs\PurgeEnvironmentJob;
use servd\AssetStorage\StaticCache\Twig\Extension;
use yii\base\InvalidConfigException;
use yii\web\Response;
use yii\web\View as WebView;

class StaticCache extends Component
{

    public static $esiBlocks = [];
    public static $dynamicBlocksAdded = false;

    private bool $originEnabled;
    private bool $edgeEnabled;

    public static function purgePriority(): int
    {
        return is_numeric(App::env('SERVD_PURGE_PRIORITY'))
            ? intval(App::env('SERVD_PURGE_PRIORITY'))
            : 1025;
    }

    public function init(): void
    {
        $this->registerTwigExtension();

        $this->edgeEnabled = EdgeCache::isEnabled();
        $this->originEnabled = Purge::originEnabled();

        if (!$this->edgeEnabled && !$this->originEnabled) {
            return;
        }

        $this->registerLoggedInHandlers();
        $this->registerEventHandlers();
        $this->registerFrontendEventHandlers();
        $this->registerElementUpdateHandlers();
        $this->hookCPSidebarTemplate();
    }

    private function registerTwigExtension()
    {

        // Add in our Twig extension
        $extension = new Extension();
        Craft::$app->view->registerTwigExtension($extension);

        //Don't add JS to CP requests or CLI commands
        if (!Craft::$app->request->getIsSiteRequest()) {
            return;
        }

        Event::on(WebView::class, WebView::EVENT_END_BODY, function () {
            $view = Craft::$app->getView();

            if (!static::$dynamicBlocksAdded) {
                return;
            }

            $view = Craft::$app->getView();
            $ajaxUrl = UrlHelper::actionUrl('servd-asset-storage/dynamic-content/get-content');

            $view->registerJs('
                function insertBlocks(blocks)
                {
                    var allChildrenOnPage = [];
                    for(var i = 0; i < blocks.length; i++){
                        var rBlock = blocks[i];
                        var dBlock = document.getElementById(rBlock.id);
                        var placeholder = document.createElement("div");
                        placeholder.insertAdjacentHTML("afterbegin", rBlock.html);
                        var allChildren = [];
                        for (var j = 0; j < placeholder.childNodes.length; j++) {
                            allChildren.push(placeholder.childNodes[j]);
                            allChildrenOnPage.push(placeholder.childNodes[j]);
                        }
                        for(var node of allChildren){
                            dBlock.parentNode.insertBefore(node, dBlock);
                        }
                        dBlock.parentNode.removeChild(dBlock);
                    }

                    return allChildrenOnPage;
                }
                function pullDynamic() {
                    var injectedContent = document.getElementById("SERVD_DYNAMIC_BLOCKS");
                    if(injectedContent){
                        var parsedContent = JSON.parse(injectedContent.innerHTML);
                        let insertedBlocks = insertBlocks(parsedContent.blocks);
                        window.dispatchEvent( new CustomEvent("servd.dynamicloaded", {detail: {blocks: insertedBlocks}}) );
                        return;
                    }

                    var dynamicBlocks = document.getElementsByClassName("dynamic-block");
                    var len = dynamicBlocks.length;
                    var allBlocks = [];
                    for (var i=0; i<len; i++) {
                        var block = dynamicBlocks[i];
                        var blockId = block.id;
                        var template = block.getAttribute("data-template");
                        var args = block.getAttribute("data-args");
                        var siteId = block.getAttribute("data-site");
                        allBlocks.push({
                            id: blockId,
                            template: template,
                            args: args,
                            siteId: siteId
                        });
                    }

                    if(allBlocks.length > 0){
                        var xhr = new XMLHttpRequest();
                        xhr.onload = function () {
                            if (xhr.status >= 200 && xhr.status <= 299) {
                                var responseContent = JSON.parse(xhr.response);
                                let insertedBlocks = insertBlocks(responseContent.blocks);
                                window.dispatchEvent( new CustomEvent("servd.dynamicloaded", {detail: {blocks: insertedBlocks}}) );
                            }
                        }
                        xhr.open("POST", "' . $ajaxUrl . '", );
                        xhr.setRequestHeader("Content-Type", "application/json;charset=UTF-8");
                        xhr.send(JSON.stringify(allBlocks));
                    } else {
                        window.dispatchEvent( new CustomEvent("servd.dynamicloaded", {detail: {blocks: []}}) );
                    }
                }

                setTimeout(function(){
                    if (!window.SERVD_MANUAL_DYNAMIC_LOAD) {
                        pullDynamic();
                    }
                }, 50);

            ', View::POS_END);

            if (sizeof(static::$esiBlocks) == 0) {
                return;
            }

            $allBlocks = serialize(static::$esiBlocks);
            $compressedData = urlencode(base64_encode(gzcompress($allBlocks)));

            $esiUrl = UrlHelper::actionUrl('servd-asset-storage/dynamic-content/get-content');
            $esiUrl .= '?blocks=' . $compressedData;

            $headers = \Craft::$app->getResponse()->getHeaders();
            if (!$headers->has('Surrogate-Control')) {
                $headers->add('Surrogate-Control', 'content="ESI/1.0"');
            }
            // The origin static cache fills ESI blocks in for each visitor, so the page can't be cached after it
            if (EdgeCache::isEnabled()) {
                EdgeCache::preventEdgeCaching();
            }
            if (version_compare(Craft::$app->getVersion(), '3.5', '>=')) { //registerHtml only available in 3.5+
                $view->registerHtml('<script id="SERVD_DYNAMIC_BLOCKS" type="application/json"><esi:include src="' . $esiUrl . '" /></script>');
            } else {
                // ???
            }
        });
    }

    private function registerEventHandlers()
    {
        Event::on(
            ClearCaches::class,
            ClearCaches::EVENT_REGISTER_CACHE_OPTIONS,
            function (RegisterCacheOptionsEvent $event) {
                if ($this->originEnabled) {
                    $event->options[] = [
                        'key' => 'servd-static-cache',
                        'label' => Craft::t('servd-asset-storage', 'Servd Origin Static Cache'),
                        'action' => function () {
                            static::runOrQueue(new PurgeEnvironmentJob(['origin' => true, 'edge' => null]));
                        },
                    ];
                }

                // Everything served from the environment's hostnames, as well as its asset CDN
                $event->options[] = [
                    'key' => 'servd-edge-caches',
                    'label' => Craft::t('servd-asset-storage', 'Servd Edge Caches'),
                    'action' => function () {
                        static::runOrQueue(new PurgeEnvironmentJob(['origin' => false, 'edge' => EdgeCache::SCOPE_ALL]));
                    },
                ];
            }
        );
    }

    /**
     * Runs a purge straight away from the console (e.g. ./craft clear-caches/servd-static-cache, which Servd
     * runs to clear the cache), or queues it otherwise
     */
    private static function runOrQueue(BaseJob $job): void
    {
        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $job->execute(Craft::$app->getQueue());
            return;
        }
        Queue::push($job, static::purgePriority());
    }

    private function registerFrontendEventHandlers()
    {
        if (\Craft::$app instanceof \craft\console\Application) {
            return;
        }

        // HTTP request object
        $request = \Craft::$app->getRequest();

        if (
            $request->getIsCpRequest() || $request->getIsLivePreview() ||
            $request->getIsActionRequest() || !($request->getIsGet() || $request->getIsHead())
        ) {
            return;
        }

        // Only track tags if we're using that feature
        $trackTags = Plugin::$plugin->getSettings()->cacheClearMode === 'tags';
        $originRequest = $this->originEnabled && ($request->headers['x-servd-cache'] ?? '0') === '1';

        if ($trackTags && ($originRequest || $this->edgeEnabled)) {
            Event::on(ElementQuery::class, ElementQuery::EVENT_AFTER_POPULATE_ELEMENT, function (PopulateElementEvent $event) {

                if (in_array(get_class($event->element), Tags::IGNORE_TAGS_FROM_CLASSES)) {
                    return;
                }

                $tags = Plugin::$plugin->get('tags');

                if ($event->element instanceof \craft\elements\GlobalSet) {
                    $tags->addTagForCurrentRequest(Tags::GLOBAL_SET_PREFIX . $event->element->handle);
                }

                $elementTags = $this->getTagsFromElementPopulateEvent($event);
                foreach ($elementTags as $tag) {
                    $tags->addTagForCurrentRequest($tag);
                }

                if ($this->isElementTagDroppable($event->row)) {
                    $tags->addDroppableTagForCurrentRequest(Tags::ELEMENT_ID_PREFIX . $event->row['id']);
                }
            });
        }

        if ($trackTags && $originRequest) {
            Event::on(View::class, View::EVENT_AFTER_RENDER_PAGE_TEMPLATE, function (TemplateEvent $event) {
                // Only store tags for pages which return a 200 response
                if (\Craft::$app->getResponse()->statusCode !== 200) {
                    return;
                }

                // Associate collected tags with the url
                Craft::beginProfile('StaticCache::Event::View::EVENT_AFTER_RENDER_PAGE_TEMPLATE', __METHOD__);

                $request = Craft::$app->getRequest();
                $url = $request->getHostInfo() . $request->getUrl();
                if (!App::env('SERVD_CACHE_INCLUDE_GET') || App::env('SERVD_CACHE_INCLUDE_GET') === 'false') {
                    $url = preg_replace('/\?.*/', '', $url);
                }

                $tags = Plugin::$plugin->get('tags')->associateCurrentRequestTagsWithUrl($url);
                Craft::info('Associated the url: ' . $url . ' with tags: ' . implode(', ', $tags), __METHOD__);

                Craft::endProfile('StaticCache::Event::View::EVENT_AFTER_RENDER_PAGE_TEMPLATE', __METHOD__);
            });
        }

        // Every response is tagged with the environment, so purging it reaches pages without element tags too.
        // The header is set once the response is prepared, as Craft renders a page's template then, after
        // EVENT_BEFORE_SEND: tags set any earlier would miss every element the template loads
        if ($this->edgeEnabled) {
            Event::on(Response::class, Response::EVENT_AFTER_PREPARE, function () use ($trackTags) {
                $tags = Plugin::$plugin->get('tags');
                EdgeCache::setCacheTagHeader(
                    $trackTags ? $tags->getAllTagsForCurrentRequest() : [],
                    $trackTags ? $tags->getDroppableTagsForCurrentRequest() : []
                );
            });
        }
    }

    /**
     * Whether an element's own tag can be left off a page's Cache-Tag header when it's too long: entries in a
     * section, as saving one always purges its section's tag too, and nested elements such as Matrix
     * entries, as saving one purges its owners' tags too
     */
    private function isElementTagDroppable($row): bool
    {
        return is_array($row) && !empty($row['id'])
            && (!empty($row['sectionId']) || !empty($row['fieldId']) || !empty($row['primaryOwnerId']));
    }

    private function registerLoggedInHandlers()
    {
        Event::on(Application::class, Application::EVENT_INIT, function () {
            $user = Craft::$app->getUser();
            if ($user->isGuest || Plugin::$plugin->getSettings()->disableLoggedInCookie) {
                if (isset($_COOKIE['SERVD_LOGGED_IN_STATUS'])) {
                    Craft::$app->response->cookies->remove(new \yii\web\Cookie([
                        'name' => 'SERVD_LOGGED_IN_STATUS',
                        'domain' => Craft::$app->getConfig()->getGeneral()->defaultCookieDomain,
                    ]));
                }
                return;
            }
            $cookieValue = $user->checkPermission('accessCp') ? '1' : '2';
            $domain = Craft::$app->getConfig()->getGeneral()->defaultCookieDomain;
            $expire = (int) time() + (3600 * 24 * 300);
            if (PHP_VERSION_ID >= 70300) {
                setcookie('SERVD_LOGGED_IN_STATUS', $cookieValue, [
                    'expires' => $expire,
                    'path' => '/',
                    'domain' => $domain,
                    'samesite' => null,
                    'secure' => true
                ]);
            } else {
                setcookie('SERVD_LOGGED_IN_STATUS', $cookieValue, $expire, '/', $domain, false, false);
            }
            $_COOKIE['SERVD_LOGGED_IN_STATUS'] = $cookieValue;
        });
    }

    private function getTagsFromElementPopulateEvent(PopulateElementEvent $event)
    {
        $tags = [];

        $databaseRow = $event->row;
        if (!is_array($databaseRow)) {
            return [];
        }

        $props = [
            'id'          => Tags::ELEMENT_ID_PREFIX,
            'sectionId'   => Tags::SECTION_ID_PREFIX,
            'structureId' => Tags::STRUCTURE_ID_PREFIX
        ];

        foreach (array_keys($props) as $prop) {
            if (isset($databaseRow[$prop]) && !is_null($databaseRow[$prop])) {
                $tags[] = $props[$prop] . $databaseRow[$prop];
            }
        }
        return $tags;
    }


    private function registerElementUpdateHandlers()
    {

        $settings = Plugin::$plugin->getSettings();
        if (
            $settings->clearCachesOnSave == 'never' || //We never clear the cache
            (!Craft::$app->getRequest()->getIsCpRequest() && $settings->clearCachesOnSave == 'control-panel') //Only clear on CP updates and this isn't one of them
        ) {
            return;
        }

        Event::on(Elements::class, Elements::EVENT_AFTER_SAVE_ELEMENT, function ($event) {
            $this->handleUpdateEvent($event);
        });
        // Fired when an element is added to or moved within a structure
        Event::on(Element::class, Element::EVENT_AFTER_MOVE_IN_STRUCTURE, function ($event) {
            $this->handleUpdateEvent($event);
        });
        Event::on(Elements::class, Elements::EVENT_AFTER_DELETE_ELEMENT, function ($event) {
            $this->handleUpdateEvent($event);
        });
        // Craft 5.9 replaced EVENT_AFTER_MOVE_ELEMENT with EVENT_AFTER_UPDATE_ELEMENT, and stopped firing it
        $afterMoveEvent = defined(Structures::class . '::EVENT_AFTER_UPDATE_ELEMENT')
            ? Structures::EVENT_AFTER_UPDATE_ELEMENT
            : Structures::EVENT_AFTER_MOVE_ELEMENT;
        Event::on(Structures::class, $afterMoveEvent, function ($event) {
            $this->handleUpdateEvent($event);
        });
        Event::on(Entries::class, Entries::EVENT_AFTER_SAVE_SECTION, function ($event) {
            $this->handleUpdateEvent($event);
        });
    }

    private function handleUpdateEvent(Event $event)
    {

        $settings = Plugin::$plugin->getSettings();

        //Full cache clear
        if ($settings->cacheClearMode == 'full') {
            if (!isset($event->element)) {
                return;
            }
            $element = $event->element;
            if (
                Element::STATUS_ENABLED == $element->getStatus()
                || Entry::STATUS_LIVE == $element->getStatus()
            ) {
                $this->queueEnvironmentPurge();
            }
            return;
        }

        //Otherwise it's tag based invalidation

        $tags = Plugin::$plugin->get('tags');

        // 1. Collect tags from the element

        $updatedTags = $this->getTagsFromElementUpdateEvent($event);
        if (sizeof($updatedTags) == 0) {
            return;
        }

        Craft::info(
            'Purging static cache for tags: ' .  implode(', ', $updatedTags),
            __METHOD__
        );

        // Purges the origin static cache first, then the edge
        Queue::push(new PurgeTagsJob(['tags' => array_values(array_unique($updatedTags))]), static::purgePriority());
    }

    private function getTagsFromElementUpdateEvent($event)
    {
        $tags = [];

        if ($event instanceof ElementEvent) {

            //Back out under specific circumstances
            if (in_array(get_class($event->element), Tags::IGNORE_TAGS_FROM_CLASSES)) {
                return [];
            }

            try {
                if (ElementHelper::isDraftOrRevision($event->element)) {
                    return [];
                }
            } catch (InvalidConfigException $e) {
                return []; // Handles when the owner element can't be located in the database
            }

            if (property_exists($event->element, 'resaving') && $event->element->resaving === true) {
                return [];
            }

            if ($event->element instanceof \craft\elements\GlobalSet && is_string($event->element->handle)) {
                $tags[] = Tags::GLOBAL_SET_PREFIX . $event->element->handle;
            } elseif ($event->element instanceof \craft\elements\Asset && $event->isNew) {
                // Required if a new asset is created in case anything has looped over the volume contents
                $tags[] = Tags::VOLUME_ID_PREFIX . (string)$event->element->volumeId;
            } else {
                // Required if an entry is activated added to a section.
                // Needs to refresh any index pages which may have looped the section contents
                if (isset($event->element->sectionId)) {
                    $tags[] = Tags::SECTION_ID_PREFIX . $event->element->sectionId;
                }
                if (!$event->isNew) {
                    $tags[] = Tags::ELEMENT_ID_PREFIX . $event->element->getId();
                }
                // A nested element's own tag, such as a Matrix entry's, can be left off a page's edge cache
                // tags, so the tags of the elements that own it are purged too
                $tags = array_merge($tags, $this->getOwnerTags($event->element));
            }
        }

        if ($event instanceof SectionEvent) {
            $tags[] = Tags::SECTION_ID_PREFIX . $event->section->id;
        }

        if ($event instanceof MoveElementEvent or $event instanceof ElementStructureEvent) {
            $tags[] = Tags::STRUCTURE_ID_PREFIX . $event->structureId;
        }

        return $tags;
    }

    /**
     * The tags of a nested element's owners, up to the top level element
     */
    private function getOwnerTags($element): array
    {
        $tags = [];
        for ($depth = 0; $depth < 5 && $element instanceof NestedElementInterface; $depth++) {
            try {
                $owner = $element->getPrimaryOwner();
            } catch (\Throwable $e) {
                break;
            }
            if (!$owner) {
                break;
            }
            $tags[] = Tags::ELEMENT_ID_PREFIX . $owner->id;
            if (isset($owner->sectionId)) {
                $tags[] = Tags::SECTION_ID_PREFIX . $owner->sectionId;
            }
            $element = $owner;
        }
        return $tags;
    }

    public function clearStaticCache(?Event $event = null)
    {
        $this->queueEnvironmentPurge();
    }

    /**
     * Purges everything served from the environment's hostnames at the edge, as well as its asset CDN
     */
    public function clearEdgeCaches()
    {
        Purge::environment(false, EdgeCache::SCOPE_ALL);
    }

    /**
     * Clears the origin static cache, then the pages cached at the edge
     */
    private function queueEnvironmentPurge(): void
    {
        Queue::push(new PurgeEnvironmentJob([
            'origin' => true,
            'edge' => $this->edgeEnabled ? EdgeCache::SCOPE_PAGES : null,
        ]), static::purgePriority());
    }

    private function hookCPSidebarTemplate()
    {
        $request = Craft::$app->getRequest();
        if ($request->getIsCpRequest() && !$request->getIsConsoleRequest()) {
            Event::on(
                Entry::class,
                Entry::EVENT_DEFINE_SIDEBAR_HTML,
                static function (DefineHtmlEvent $event) {
                    $settings = Plugin::$plugin->getSettings();
                    $entry = $event->sender;
                    $url = $entry->getUrl();
                    if (!empty($url)) {
                        $html = Craft::$app->view->renderTemplate('servd-asset-storage/cp-extensions/static-cache-clear.twig', [
                            'entryId' => $entry->id,
                            'showTagPurge' => $settings->cacheClearMode == 'tags'
                        ]);
                        $event->html .= $html;
                    }
                    return;
                }
            );
            if (class_exists("\\craft\\commerce\\elements\\Product")) {
                Craft::$app->getView()->hook('cp.commerce.product.edit.details', [$this, '_commerceProductHook']);
            }
        }
    }

    public function _commerceProductHook(array $context)
    {
        $settings = Plugin::$plugin->getSettings();
        $product = $context['product'];
        $url = $product->getUrl();
        if (!empty($url)) {
            return Craft::$app->view->renderTemplate('servd-asset-storage/cp-extensions/static-cache-clear.twig', [
                'productId' => $product->id,
                'showTagPurge' => $settings->cacheClearMode == 'tags'
            ]);
        }
        return '';
    }
}
