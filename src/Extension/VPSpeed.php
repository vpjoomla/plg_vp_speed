<?php

/**
 * @package     plg_system_vp_speed
 * @author      Volodymyr Pershyn
 * @copyright   Copyright (C) 2024 - 2026 VPJoomla. All rights reserved.
 * @license     GNU GPL v2 or later; see LICENSE.txt
 * @link        https://vpjoomla.com
 */

namespace VPJoomla\Plugin\System\VPSpeed\Extension;

defined('_JEXEC') or die;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use VPJoomla\Plugin\System\VPSpeed\Compiler\BootstrapCompiler;

/**
 * VP Speed — performance suite for Joomla.
 *
 * Blocks:
 *  - Bootstrap Optimizer: compiles a slim Bootstrap CSS bundle with only
 *    the selected modules/components. Compilation happens ONLY when the
 *    plugin settings are saved (or lazily, once, if the cached file for
 *    the current configuration hash is missing) — never on every request.
 *  - JavaScript: defer external scripts (Free), move to footer and
 *    delay-until-interaction (Pro).
 *  - Preload Manager (Pro): user-defined <link rel="preload"> resources.
 */
final class VPSpeed extends CMSPlugin implements SubscriberInterface
{
    /**
     * Autoload plugin language files.
     *
     * @var bool
     */
    protected $autoloadLanguage = true;

    /**
     * Script src patterns that are never deferred by default.
     *
     * @var string[]
     */
    private const DEFAULT_DEFER_EXCLUDES = [
        'jquery',
    ];

    /**
     * Script src patterns that are never delayed by default.
     * core.min.js stays: inline scripts of third-party extensions may call
     * Joomla.getOptions() immediately and would fail without the core API.
     *
     * @var string[]
     */
    private const DEFAULT_DELAY_EXCLUDES = [
        'jquery',
        '/media/system/js/core.min.js',
        'plg_system_webauthn',
    ];

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return [
            'onExtensionAfterSave'  => 'onExtensionAfterSave',
            'onBeforeCompileHead'   => 'onBeforeCompileHead',
            'onAfterRender'         => 'onAfterRender',
        ];
    }

    /**
     * Recompile the Bootstrap bundle when THIS plugin's settings are saved.
     */
    public function onExtensionAfterSave(Event $event): void
    {
        if (!$this->getApplication()->isClient('administrator')) {
            return;
        }

        [$context, $table] = array_values($event->getArguments());

        if ($context !== 'com_plugins.plugin' || empty($table->element) || $table->element !== 'vp_speed') {
            return;
        }

        // Params on $table are fresher than $this->params at this point.
        $params = new \Joomla\Registry\Registry($table->params ?? '{}');


        if ((int) $params->get('bs_enabled', 1) !== 1) {
            return;
        }

        $compiler = new BootstrapCompiler($params, 'vp_speed');
        $result   = $compiler->compile();

        if ($result === true) {
            $this->getApplication()->enqueueMessage(
                \Joomla\CMS\Language\Text::sprintf(
                    'PLG_SYSTEM_VP_SPEED_COMPILED_OK',
                    $compiler->getRelativeCssPath()
                ),
                'success'
            );
        } else {
            $this->getApplication()->enqueueMessage(
                \Joomla\CMS\Language\Text::sprintf('PLG_SYSTEM_VP_SPEED_COMPILED_FAIL', (string) $result),
                'error'
            );
        }
    }

    /**
     * Attach the compiled Bootstrap CSS (and Pro preloads) to the document.
     */
    public function onBeforeCompileHead(): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site')) {
            return;
        }

        $doc = $app->getDocument();

        if (!$doc instanceof \Joomla\CMS\Document\HtmlDocument) {
            return;
        }


        if ((int) $this->params->get('bs_enabled', 1) === 1) {
            $this->attachBootstrapCss($doc);
        }
    }

    /**
     * Buffer post-processing: defer / footer / delay for scripts.
     */
    public function onAfterRender(): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site')) {
            return;
        }


        $buffer = $app->getBody();

        if (!is_string($buffer) || $buffer === '') {
            return;
        }

        $changed = false;

        // Catch-all for Bootstrap CSS hardcoded in template markup (invisible
        // to WAM / addStyleSheet APIs) — strip it from the final HTML.
        if ((int) $this->params->get('bs_enabled', 1) === 1
            && (int) $this->params->get('bs_replace_template_css', 0) === 1
        ) {
            $stripped = $this->stripForeignBootstrapLinks($buffer);

            if ($stripped !== $buffer) {
                $buffer  = $stripped;
                $changed = true;
            }
        }


        if ((int) $this->params->get('js_defer', 0) === 1) {
            $buffer  = $this->applyDefer($buffer);
            $changed = true;
        }


        if ((int) $this->params->get('auto_preconnect', 0) === 1) {
            $injected = $this->injectPreconnects($buffer);

            if ($injected !== $buffer) {
                $buffer  = $injected;
                $changed = true;
            }
        }

        if ($changed) {
            $app->setBody($buffer);
        }
    }

    /* ====================================================================
     *  Bootstrap CSS
     * ==================================================================== */

    private function attachBootstrapCss(\Joomla\CMS\Document\HtmlDocument $doc): void
    {
        $compiler = new BootstrapCompiler($this->params, 'vp_speed');

        // Lazy compile (first request after install / cache wipe).
        if (!$compiler->cssExists()) {
            if ($compiler->compile() !== true) {
                return; // Fail silently on the frontend; error is logged.
            }
        }

        $wa  = $doc->getWebAssetManager();
        $uri = $compiler->getRelativeCssPath();

        if ((int) $this->params->get('bs_replace_template_css', 0) === 1) {
            // Override the CORE 'bootstrap.css' registration with the slim
            // bundle. Assets depending on 'bootstrap.css' (a very common
            // pattern) keep their dependency satisfied — WAM simply resolves
            // the name to our file. Disabling would not work: WAM re-enables
            // dependencies of active assets.
            try {
                $wa->registerStyle('bootstrap.css', $uri, [], []);
                $wa->useStyle('bootstrap.css');
            } catch (\Throwable $e) {
                // Registry differences — fall back to our own asset name.
                $wa->registerAndUseStyle('vp_speed.bootstrap', $uri, [], []);
            }

            // Catch Bootstrap registered under other names / legacy API.
            $this->removeOtherBootstrapCss($doc, $wa);
        } else {
            $wa->registerAndUseStyle('vp_speed.bootstrap', $uri, [], []);
        }
    }

    /**
     * Best-effort removal of full Bootstrap CSS shipped by template/core,
     * so the slim bundle is the only one loaded. Scans ALL active styles
     * by URI (templates register Bootstrap under arbitrary asset names).
     * bootstrap-icons is never touched.
     */
    private function removeOtherBootstrapCss(\Joomla\CMS\Document\HtmlDocument $doc, $wa): void
    {
        // 1) All active WebAssetManager style assets, matched by URI.
        try {
            foreach ($wa->getAssets('style', true) as $asset) {
                $name = $asset->getName();

                if ($name === 'vp_speed.bootstrap') {
                    continue;
                }

                try {
                    if ($this->isForeignBootstrapCss((string) $asset->getUri())) {
                        $wa->disableStyle($name);
                    }
                } catch (\Throwable $e) {
                    // Locked/dependent asset — skip it rather than break the page.
                }
            }
        } catch (\Throwable $e) {
            // WAM API differences between versions — ignore.
        }

        // 2) Legacy stylesheets added via addStyleSheet().
        foreach (array_keys($doc->_styleSheets ?? []) as $url) {
            if ($this->isForeignBootstrapCss((string) $url)) {
                unset($doc->_styleSheets[$url]);
            }
        }
    }

    /**
     * Removes <link rel="stylesheet"> tags pointing to a foreign Bootstrap
     * CSS from the rendered HTML. Last line of defence for stylesheets
     * hardcoded directly in template markup.
     */
    private function stripForeignBootstrapLinks(string $buffer): string
    {
        return (string) preg_replace_callback(
            '#<link\b[^>]*>#i',
            function (array $m): string {
                $tag = $m[0];

                if (!preg_match('#\brel\s*=\s*("|\')?stylesheet("|\')?#i', $tag)) {
                    return $tag;
                }

                if (!preg_match('#\bhref\s*=\s*("|\')(.*?)\1#i', $tag, $href)) {
                    return $tag;
                }

                return $this->isForeignBootstrapCss($href[2]) ? '' : $tag;
            },
            $buffer
        );
    }

    /**
     * True for any bootstrap*.css that is NOT ours and NOT bootstrap-icons.
     */
    private function isForeignBootstrapCss(string $uri): bool
    {
        if ($uri === '') {
            return false;
        }

        // Our own slim bundle lives under media/plg_system_vp_speed/.
        if (stripos($uri, 'plg_system_vp_speed') !== false) {
            return false;
        }

        $base = strtolower(basename((string) (parse_url($uri, PHP_URL_PATH) ?? $uri)));

        // Icon font CSS must never be removed.
        if (strpos($base, 'bootstrap-icons') !== false) {
            return false;
        }

        return strpos($base, 'bootstrap') !== false && str_ends_with(strtok($base, '?'), '.css');
    }

    /* ====================================================================
     *  JavaScript: defer
     * ==================================================================== */

    private function applyDefer(string $buffer): string
    {
        $excludes = $this->buildExcludeList((string) $this->params->get('js_defer_exclude', ''), self::DEFAULT_DEFER_EXCLUDES);

        return (string) preg_replace_callback(
            '#<script\b([^>]*)>#i',
            function (array $m) use ($excludes): string {
                $attrs = $m[1];

                // Only external scripts.
                if (!preg_match('#\bsrc\s*=\s*("|\')(.*?)\1#i', $attrs, $src)) {
                    return $m[0];
                }

                // Already deferred / async / module / opted out / non-JS type.
                if (preg_match('#\b(defer|async|data-no-defer)\b#i', $attrs)
                    || preg_match('#\btype\s*=\s*("|\')(module|application/json|application/ld\+json)\1#i', $attrs)
                ) {
                    return $m[0];
                }

                foreach ($excludes as $needle) {
                    if ($needle !== '' && stripos($src[2], $needle) !== false) {
                        return $m[0];
                    }
                }

                return '<script defer' . $attrs . '>';
            },
            $buffer
        );
    }



    /* ====================================================================
     *  Auto preconnect
     * ==================================================================== */

    /**
     * Adds <link rel="preconnect"> for up to four external origins that
     * serve render-relevant resources (stylesheets and non-delayed scripts).
     */
    private function injectPreconnects(string $buffer): string
    {
        if (stripos($buffer, '<head') === false) {
            return $buffer;
        }

        $ownHost = (string) parse_url(\Joomla\CMS\Uri\Uri::root(), PHP_URL_HOST);
        $origins = [];

        if (preg_match_all(
            '#<(?:script\b[^>]*?(?<![-\w])src|link\b[^>]*?(?<![-\w])href)\s*=\s*("|\')(https?://[^"\']+)\1#i',
            $buffer,
            $m
        )) {
            foreach ($m[2] as $url) {
                $parts = parse_url($url);

                if (empty($parts['host']) || strcasecmp($parts['host'], $ownHost) === 0) {
                    continue;
                }

                $origin = ($parts['scheme'] ?? 'https') . '://' . $parts['host'];

                // Skip origins that already have a preconnect/dns-prefetch hint.
                if (preg_match(
                    '#<link\b[^>]*\brel\s*=\s*("|\')?(?:preconnect|dns-prefetch)\b[^>]*' . preg_quote($origin, '#') . '#i',
                    $buffer
                )) {
                    continue;
                }

                $origins[$origin] = true;
            }
        }

        if (!$origins) {
            return $buffer;
        }

        $links = '';

        foreach (\array_slice(array_keys($origins), 0, 4) as $origin) {
            $links .= '<link rel="preconnect" href="'
                . htmlspecialchars($origin, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        }

        return (string) preg_replace('#<head([^>]*)>#i', '<head$1>' . "\n" . $links, $buffer, 1);
    }

    /* ==================================================================== */

    /**
     * @return string[]
     */
    private function buildExcludeList(string $raw, array $defaults): array
    {
        $user = array_filter(array_map('trim', preg_split('/[\r\n,]+/', $raw) ?: []));

        return array_unique(array_merge($defaults, $user));
    }
}
