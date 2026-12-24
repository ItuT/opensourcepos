<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Controllers;

use App\Plugins\FhcpPlugin\FhcpPlugin;
use CodeIgniter\Exceptions\PageNotFoundException;

/**
 * Routes are registered for every plugin directory, enabled or not, so each
 * controller must refuse to serve when the plugin is disabled rather than
 * rely on the route not existing.
 */
trait PluginControllerTrait
{
    private function enabledPlugin(): FhcpPlugin
    {
        $plugin = service('pluginManager')->getPlugin(FhcpPlugin::PLUGIN_ID);

        if (!$plugin instanceof FhcpPlugin || !$plugin->isEnabled()) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $plugin;
    }
}
