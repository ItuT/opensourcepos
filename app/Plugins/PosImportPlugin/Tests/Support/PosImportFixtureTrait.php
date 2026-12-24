<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Tests\Support;

use App\Libraries\Plugins\PluginLogger;
use App\Models\PluginConfig;
use App\Plugins\PosImportPlugin\Migrations\CreatePosImportTables;
use CodeIgniter\Config\Factories;
use CodeIgniter\Events\Events;
use Config\Database;
use Config\Services;

trait PosImportFixtureTrait
{
    protected function setUpPosImport(): void
    {
        Events::removeAllListeners();
        Services::injectMock('pluginLogger', $this->createStub(PluginLogger::class));

        if (!class_exists(CreatePosImportTables::class, false)) {
            require_once dirname(__DIR__, 2) . '/Migrations/20261223150000_CreatePosImportTables.php';
        }

        (new CreatePosImportTables(Database::connect(), Database::forge()))->up();
        $this->cleanPosImportState();
    }

    protected function tearDownPosImport(): void
    {
        $this->cleanPosImportState();

        Events::removeAllListeners();
        Factories::reset('config');
        Services::resetSingle('pluginLogger');
        Services::resetSingle('pluginManager');
    }

    protected function cleanPosImportState(): void
    {
        $db = Database::connect();

        if ($db->tableExists('posimport_links')) {
            $db->table('posimport_links')->emptyTable();
        }

        $db->table('plugin_config')->where('plugin_id', 'posimport')->delete();
        $db->table('plugin_migrations')->where('plugin_id', 'posimport')->delete();
        $db->table('permissions')->where('module_id', 'posimport')->delete();
        $db->table('modules')->where('module_id', 'posimport')->delete();
    }

    protected function enablePosImport(): void
    {
        (new PluginConfig())->setValue('posimport', 'enabled', '1', true);
    }

    protected function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/fixtures/' . $name);
    }
}
