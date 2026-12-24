<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin;

use App\Libraries\Plugins\BasePlugin;
use App\Models\PluginMigrationModel;
use CodeIgniter\Events\Events;
use Config\Database;

/**
 * Brings customers, suppliers and items over from another Open Source Point
 * of Sale, using the CSV download on that POS's own list pages.
 *
 * The built-in CSV import needs each file rearranged into its own template
 * first. This reads the lists exactly as the other POS exports them, and can
 * be run again with a fresh export without making duplicates.
 *
 * Copyright (c) 2026 Itumeleng Tlali
 */
class PosImportPlugin extends BasePlugin
{
    public const PLUGIN_ID = 'posimport';

    public function getPluginId(): string
    {
        return self::PLUGIN_ID;
    }

    public function getPluginName(): string
    {
        return 'Import from another POS';
    }

    public function getPluginDescription(): string
    {
        return lang('PosImportPlugin.description');
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function registerEvents(): void
    {
        Events::on('view:module_icon_posimport', $this->injectModuleIcon(...));
    }

    public function install(): bool
    {
        $this->log('info', 'Installing the POS import plugin');

        // A back-office job, so it sits with the other office modules.
        return $this->registerModule('posimport', 510, 'office');
    }

    /**
     * Drops the record of what came from where. Customers, suppliers and
     * items already imported stay; importing a list again afterwards would
     * add them a second time.
     */
    public function uninstall(): bool
    {
        $this->log('info', 'Uninstalling the POS import plugin');

        Database::forge()->dropTable('posimport_links', true);
        (new PluginMigrationModel())->setVersion($this->getPluginId(), 0);

        return true;
    }

    public function getConfigView(): ?string
    {
        return null;
    }

    public function renderPluginView(string $viewName, array $data = []): string
    {
        return $this->renderView($viewName, $data);
    }

    public function injectModuleIcon(): void
    {
        echo $this->renderView('module_icon');
    }
}
