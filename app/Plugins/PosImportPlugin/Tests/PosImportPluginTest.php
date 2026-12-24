<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Tests;

use App\Libraries\Plugins\PluginManager;
use App\Plugins\PosImportPlugin\Controllers\ImportController;
use App\Plugins\PosImportPlugin\PosImportPlugin;
use App\Plugins\PosImportPlugin\Tests\Support\PosImportFixtureTrait;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Config\Services;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PluginTestCase;

/**
 * The plugin as the POS sees it: its menu entry, its texts, and who may open
 * its page.
 *
 * @internal
 */
final class PosImportPluginTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use PosImportFixtureTrait;
    use EmployeeFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private PosImportPlugin $plugin;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpPosImport();
        $this->plugin = new PosImportPlugin();

        $manager = $this->createMock(PluginManager::class);
        $manager->method('getPlugin')->willReturn($this->plugin);
        Services::injectMock('pluginManager', $manager);
    }

    protected function tearDown(): void
    {
        $this->tearDownPosImport();
        Services::resetSingle('session');

        parent::tearDown();
    }

    private function signInWith(array $permissionIds): void
    {
        $grants = array_map(
            static fn (string $permissionId): array => ['permission_id' => $permissionId, 'menu_group' => 'office'],
            $permissionIds,
        );

        $session = Services::session();
        $session->set('person_id', $this->createEmployee(grants: $grants));
        $session->set('menu_group', 'office');
    }

    public function testInstallAddsTheImportPageToTheOfficeMenu(): void
    {
        $this->assertTrue($this->plugin->install());

        $db = Database::connect();
        $this->assertSame(1, $db->table('modules')->where('module_id', 'posimport')->countAllResults());
        $this->assertSame(1, $db->table('permissions')->where('permission_id', 'posimport')->countAllResults());

        $grant = $db->table('grants')->where(['permission_id' => 'posimport', 'person_id' => 1])->get()->getRowArray();
        $this->assertSame('office', $grant['menu_group']);
    }

    public function testUninstallDropsTheRecordOfWhatWasImported(): void
    {
        $this->plugin->install();

        $this->assertTrue($this->plugin->uninstall());
        $this->assertFalse(Database::connect()->tableExists('posimport_links'));
    }

    public function testThePageNeedsTheImportPermission(): void
    {
        $this->plugin->install();
        $this->enablePosImport();
        $this->signInWith(['customers']);

        $this->expectException(RedirectException::class);
        new ImportController();
    }

    public function testThePageOpensForSomeoneWithTheImportPermission(): void
    {
        $this->plugin->install();
        $this->enablePosImport();
        $this->signInWith(['posimport']);

        $this->assertInstanceOf(ImportController::class, new ImportController());
    }

    public function testADisabledPluginServesNothing(): void
    {
        $this->plugin->install();
        $this->signInWith(['posimport']);

        $this->expectException(PageNotFoundException::class);
        new ImportController();
    }

    /**
     * Read from the files rather than through lang(): a missing key shows
     * on screen as "PosImportPlugin.some_key", and lang() returning the key
     * for both sides of a comparison would hide exactly that.
     */
    public function testEveryLanguageKeyThePluginUsesIsDefined(): void
    {
        $root    = dirname(__DIR__);
        $strings = require $root . '/Language/en/PosImportPlugin.php';
        $module  = require $root . '/Language/en/Module.php';

        $used  = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Tests/') || str_contains($file->getPathname(), '/Language/')) {
                continue;
            }

            preg_match_all('/PosImportPlugin\\.([a-z_]+)/', (string) file_get_contents($file->getPathname()), $matches);
            $used = array_merge($used, $matches[1]);
        }

        // Built from a variable in the code: 'kind_' . $kind and 'result_' . $section.
        $used = array_diff(array_unique($used), ['kind_', 'result_']);
        $used = array_merge($used, ['kind_customers', 'kind_suppliers', 'kind_items', 'result_skipped', 'result_warnings']);

        $this->assertSame([], array_values(array_diff($used, array_keys($strings))), 'used but not defined');
        $this->assertSame([], array_values(array_diff(array_keys($strings), $used)), 'defined but not used');
        $this->assertArrayHasKey('posimport', $module);
    }
}
