<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Controllers;

use App\Plugins\PosImportPlugin\PosImportPlugin;
use CodeIgniter\Exceptions\PageNotFoundException;

/**
 * Routes are registered for every plugin directory, enabled or not, so each
 * controller must refuse to serve when the plugin is disabled rather than
 * rely on the route not existing.
 */
trait PluginControllerTrait
{
    private function enabledPlugin(): PosImportPlugin
    {
        $plugin = service('pluginManager')->getPlugin(PosImportPlugin::PLUGIN_ID);

        if (!$plugin instanceof PosImportPlugin || !$plugin->isEnabled()) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $plugin;
    }
}
