<?php

/**
 * @package     plg_system_vp_speed
 * @author      Volodymyr Pershyn
 * @copyright   Copyright (C) 2024 - 2026 VPJoomla. All rights reserved.
 * @license     GNU GPL v2 or later; see LICENSE.txt
 * @link        https://vpjoomla.com
 */

namespace VPJoomla\Plugin\System\VPSpeed\Compiler;

defined('_JEXEC') or die;

use Joomla\CMS\Log\Log;
use Joomla\Registry\Registry;

/**
 * Compiles a slim Bootstrap bundle from Joomla's own Bootstrap SCSS
 * sources (media/vendor/bootstrap/scss) using scssphp.
 *
 * Design rules:
 *  - SCSS entry is built IN MEMORY from a canonical, dependency-safe
 *    import order. No file is ever rewritten with regexes.
 *  - Output goes to media/plg_system_{element}/css/bootstrap.{hash}.min.css
 *    so it survives plugin updates and is cache-busted automatically
 *    whenever the configuration (or the Bootstrap sources) change.
 *  - compile() returns true on success, or an error string. It never
 *    throws into the calling request.
 */
final class BootstrapCompiler
{
    /**
     * Canonical Bootstrap 5.3 import order. Anything the user selects is
     * emitted in THIS order, never in selection order, so cross-module
     * dependencies always resolve.
     *
     * @var string[]
     */
    private const IMPORT_ORDER = [
        'root',
        'reboot',
        'type',
        'images',
        'containers',
        'grid',
        'tables',
        'forms',
        'buttons',
        'transitions',
        'dropdown',
        'button-group',
        'nav',
        'navbar',
        'card',
        'accordion',
        'breadcrumb',
        'pagination',
        'badge',
        'alert',
        'progress',
        'list-group',
        'close',
        'toasts',
        'modal',
        'tooltip',
        'popover',
        'carousel',
        'spinners',
        'offcanvas',
        'placeholders',
        'helpers',
    ];

    private Registry $params;

    private string $element;

    private ?string $hash = null;

    public function __construct(Registry $params, string $element)
    {
        $this->params  = $params;
        $this->element = $element;
    }

    /* ==================================================================== */

    public function cssExists(): bool
    {
        return is_file(JPATH_ROOT . '/' . $this->getRelativeCssPath());
    }

    public function getRelativeCssPath(): string
    {
        return 'media/plg_system_' . $this->element . '/css/bootstrap.' . $this->getHash() . '.min.css';
    }

    /**
     * Configuration hash: changes whenever selected modules, variables,
     * custom SCSS or the Bootstrap sources themselves change.
     */
    public function getHash(): string
    {
        if ($this->hash !== null) {
            return $this->hash;
        }

        $variablesScss = $this->getScssSourcePath() . '/_variables.scss';

        $payload = [
            'layout'     => (array) $this->params->get('bs_layout', []),
            'content'    => (array) $this->params->get('bs_content', []),
            'components' => (array) $this->params->get('bs_components', []),
            'minify'     => (int) $this->params->get('bs_minify', 1),
            'bs_mtime'   => is_file($variablesScss) ? filemtime($variablesScss) : 0,
        ];

        return $this->hash = substr(md5(json_encode($payload)), 0, 12);
    }

    /**
     * @return true|string  true on success, error message on failure.
     */
    public function compile(): bool|string
    {
        $sourcePath = $this->getScssSourcePath();

        if (!is_dir($sourcePath)) {
            return $this->fail('Bootstrap SCSS sources not found at ' . $sourcePath);
        }

        require_once \dirname(__DIR__, 2) . '/vendor/scssphp/scss.inc.php';

        try {
            $compiler = new \ScssPhp\ScssPhp\Compiler();
            $compiler->setImportPaths($sourcePath);
            $compiler->setOutputStyle(
                (int) $this->params->get('bs_minify', 1) === 1
                    ? \ScssPhp\ScssPhp\OutputStyle::COMPRESSED
                    : \ScssPhp\ScssPhp\OutputStyle::EXPANDED
            );

            $css = $compiler->compileString($this->buildScssEntry())->getCss();
        } catch (\Throwable $e) {
            return $this->fail('SCSS compilation failed: ' . $e->getMessage());
        }

        $dir  = JPATH_ROOT . '/media/plg_system_' . $this->element . '/css';
        $file = JPATH_ROOT . '/' . $this->getRelativeCssPath();

        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return $this->fail('Cannot create output directory ' . $dir);
        }

        if (file_put_contents($file, $css) === false) {
            return $this->fail('Cannot write ' . $file);
        }

        $this->cleanupOldBuilds($dir, basename($file));

        return true;
    }

    /* ==================================================================== */

    /**
     * Builds the SCSS entry point in memory.
     */
    private function buildScssEntry(): string
    {
        $selected = array_merge(
            (array) $this->params->get('bs_layout', []),
            (array) $this->params->get('bs_content', []),
            (array) $this->params->get('bs_components', [])
        );

        $lines = [
            '// Generated by VP Speed — do not edit, regenerated on settings save.',
            '@import "functions";',
        ];


        $lines[] = '@import "variables";';
        $lines[] = '@import "variables-dark";';
        $lines[] = '@import "maps";';
        $lines[] = '@import "mixins";';
        $lines[] = '@import "utilities";';

        foreach (self::IMPORT_ORDER as $module) {
            if (in_array($module, $selected, true)) {
                $lines[] = '@import "' . $module . '";';
            }
        }

        // Utilities API generates the actual utility classes — always last.
        if (in_array('utilities-api', $selected, true)) {
            $lines[] = '@import "utilities/api";';
        }


        return implode("\n", $lines) . "\n";
    }


    private function getScssSourcePath(): string
    {
        return JPATH_ROOT . '/media/vendor/bootstrap/scss';
    }

    /**
     * Removes stale bootstrap.{hash}.min.css builds, keeping the current one.
     */
    private function cleanupOldBuilds(string $dir, string $keep): void
    {
        foreach (glob($dir . '/bootstrap.*.min.css') ?: [] as $file) {
            if (basename($file) !== $keep) {
                @unlink($file);
            }
        }
    }

    private function fail(string $message): string
    {
        try {
            Log::add('[VP Speed] ' . $message, Log::ERROR, 'plg_system_' . $this->element);
        } catch (\Throwable $e) {
            // Logging must never break the site.
        }

        return $message;
    }
}
