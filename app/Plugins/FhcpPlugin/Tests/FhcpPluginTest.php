<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Tests;

use App\Models\PluginConfig;
use App\Plugins\FhcpPlugin\FhcpPlugin;
use App\Plugins\FhcpPlugin\Models\PatientLink;
use App\Plugins\FhcpPlugin\Models\SaleSync;
use App\Plugins\FhcpPlugin\Tests\Support\FhcpFixtureTrait;
use CodeIgniter\Events\Events;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PluginTestCase;

/**
 * The plugin as the POS sees it: its settings, and what happens when a sale
 * or return completes.
 *
 * @internal
 */
final class FhcpPluginTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FhcpFixtureTrait;
    use EmployeeFixtureTrait;

    private const KEY = 'fhcpk_0123456789abcdef_s3cr3t';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private FhcpPlugin $plugin;
    private PluginConfig $config;
    private int $employeeId;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpFhcp();
        $this->plugin     = new FhcpPlugin();
        $this->config     = new PluginConfig();
        $this->employeeId = $this->createEmployee(first_name: 'Lineo', last_name: 'M');
    }

    protected function tearDown(): void
    {
        $this->tearDownFhcp();

        parent::tearDown();
    }

    private function configure(): void
    {
        $this->plugin->install();
        $this->assertTrue($this->plugin->saveSettings(['api_url' => 'https://api.clinic.test', 'api_key' => self::KEY]));
    }

    private function stored(string $key): ?string
    {
        return $this->config->getValue('fhcp', $key);
    }

    // ── Settings ─────────────────────────────────────────────────────────

    public function testKeyIsStoredEncryptedAndNeverShownAgain(): void
    {
        $this->configure();

        $this->assertNotSame('', (string) $this->stored('api_key'));
        $this->assertStringNotContainsString('fhcpk_', (string) $this->stored('api_key'));
        $this->assertStringNotContainsString('s3cr3t', (string) $this->stored('api_key'));

        $settings = $this->plugin->getSettings();
        $this->assertSame('', $settings['api_key']);
        $this->assertTrue($settings['api_key_configured']);
        $this->assertStringNotContainsString('s3cr3t', (string) json_encode($settings));
    }

    public function testStoredKeyIsTheOneSentToTheClinic(): void
    {
        $this->configure();
        $calls = $this->injectCurl([[200, ['ok' => true]]]);

        $this->plugin->client()->ping();

        $this->assertSame('Bearer ' . self::KEY, $calls[0]['options']['headers']['Authorization']);
        $this->assertSame('https://api.clinic.test/integrations/pos/ping', $calls[0]['url']);
    }

    public function testBlankKeyKeepsTheStoredOne(): void
    {
        $this->configure();
        $before = $this->stored('api_key');

        $this->assertTrue($this->plugin->saveSettings(['api_url' => 'https://other.clinic.test/', 'api_key' => '']));

        $this->assertSame($before, $this->stored('api_key'));
        $this->assertSame('https://other.clinic.test', $this->stored('api_url'));
    }

    public function testKeyCanBeClearedExplicitly(): void
    {
        $this->configure();

        $this->assertTrue($this->plugin->saveSettings(['api_key' => '', 'clear_api_key' => '1']));

        $this->assertSame('', $this->stored('api_key'));
        $this->assertFalse($this->plugin->client()->isConfigured());
    }

    public function testUndecryptableStoredKeyIsNotSent(): void
    {
        $this->configure();
        $this->config->setValue('fhcp', 'api_key', 'not-something-we-encrypted');

        $this->assertFalse($this->plugin->client()->isConfigured());
    }

    #[DataProvider('provideUnsafeAddressesAreRefused')]
    public function testUnsafeAddressesAreRefused(string $url): void
    {
        $this->assertSame(
            ENVIRONMENT !== 'production' && str_starts_with($url, 'http://'),
            FhcpPlugin::apiUrlAllowed($url),
        );
    }

    public static function provideUnsafeAddressesAreRefused(): iterable
    {
        return [
            'plain http in production' => ['http://api.clinic.test'],
            'no scheme'                => ['api.clinic.test'],
            'other scheme'             => ['ftp://api.clinic.test'],
            'credentials in address'   => ['https://user:pass@api.clinic.test'],
            'query string'             => ['https://api.clinic.test/?next=x'],
            'fragment'                 => ['https://api.clinic.test/#x'],
            'no host'                  => ['https://'],
        ];
    }

    public function testRefusedAddressSavesNothing(): void
    {
        $this->configure();

        $this->assertFalse($this->plugin->saveSettings(['api_url' => 'ftp://api.clinic.test', 'api_key' => 'fhcpk_other']));

        $this->assertSame(lang('FhcpPlugin.api_url_invalid'), $this->plugin->getSaveError());
        $this->assertSame('https://api.clinic.test', $this->stored('api_url'));
        $calls = $this->injectCurl([[200, ['ok' => true]]]);
        $this->plugin->client()->ping();
        $this->assertSame('Bearer ' . self::KEY, $calls[0]['options']['headers']['Authorization']);
    }

    public function testHttpsAddressIsAccepted(): void
    {
        $this->assertTrue(FhcpPlugin::apiUrlAllowed('https://abc123.execute-api.af-south-1.amazonaws.com'));
        $this->assertTrue(FhcpPlugin::apiUrlAllowed('https://api.clinic.test/prod'));
    }

    public function testSettingsFormCannotChangeTheInstanceId(): void
    {
        $this->configure();
        $instanceId = $this->plugin->instanceId();

        $this->plugin->saveSettings(['instance_id' => 'evil0000', 'enabled' => '0', 'api_url' => 'https://api.clinic.test']);

        $this->assertSame($instanceId, $this->plugin->instanceId());
        $this->assertMatchesRegularExpression('/^[a-z0-9]{8}$/', $instanceId);
    }

    public function testInstanceIdSurvivesReinstallCalls(): void
    {
        $this->plugin->install();
        $first = $this->plugin->instanceId();
        $this->plugin->install();

        $this->assertSame($first, (new FhcpPlugin())->instanceId());
    }

    public function testInstallRegistersTheMenuEntry(): void
    {
        $this->plugin->install();

        $db = Database::connect();
        $this->assertSame(1, $db->table('modules')->where('module_id', 'fhcp')->countAllResults());
        $this->assertSame(1, $db->table('permissions')->where('permission_id', 'fhcp')->countAllResults());

        // Cashiers work from the home menu.
        $grant = $db->table('grants')->where(['permission_id' => 'fhcp', 'person_id' => 1])->get()->getRowArray();
        $this->assertSame('home', $grant['menu_group']);
    }

    /**
     * Read from the files rather than through lang(): a missing key shows
     * on screen as "FhcpPlugin.some_key", and lang() returning the key for
     * both sides of a comparison would hide exactly that.
     */
    public function testEveryLanguageKeyThePluginUsesIsDefined(): void
    {
        $root    = dirname(__DIR__);
        $strings = require $root . '/Language/en/FhcpPlugin.php';
        $module  = require $root . '/Language/en/Module.php';

        $used  = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Tests/') || str_contains($file->getPathname(), '/Language/')) {
                continue;
            }

            preg_match_all("/lang\\('FhcpPlugin\\.([a-z_]+)'/", (string) file_get_contents($file->getPathname()), $matches);
            $used = array_merge($used, $matches[1]);
        }

        $used = array_unique($used);
        sort($used);

        $this->assertGreaterThan(20, count($used));
        $this->assertSame([], array_values(array_diff($used, array_keys($strings))), 'Used but not defined');
        $this->assertSame([], array_values(array_diff(array_keys($strings), $used)), 'Defined but never used');
        $this->assertSame(['fhcp', 'fhcp_desc'], array_keys($module));

        foreach ($strings + $module as $key => $text) {
            $this->assertNotSame('', trim($text), "Empty string for {$key}");
        }
    }

    public function testUninstallDropsThePluginsTables(): void
    {
        $this->plugin->install();

        $this->assertTrue($this->plugin->uninstall());

        $db = Database::connect();
        $db->resetDataCache();
        $this->assertFalse($db->tableExists('fhcp_sale_sync'));
        $this->assertFalse($db->tableExists('fhcp_patient_links'));

        $this->createFhcpTables();
    }

    // ── Sales ────────────────────────────────────────────────────────────

    public function testCompletedSaleForAPatientIsRecordedInTheClinic(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $customerId = $this->createCustomer('12345');
        $saleId     = $this->createPaidSale($this->employeeId, $customerId, [['Cash', 200.00, 50.00]]);
        $calls      = $this->injectCurl([[201, ['paymentId' => "pos-x-{$saleId}", 'duplicate' => false]]]);

        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);

        $this->assertCount(1, $calls);
        $this->assertSame('POST', $calls[0]['method']);
        $this->assertSame('https://api.clinic.test/integrations/pos/sales', $calls[0]['url']);
        $this->assertSame([
            'posInstanceId'  => $this->plugin->instanceId(),
            'saleId'         => $saleId,
            'type'           => 'sale',
            'patientId'      => '12345',
            'saleDate'       => '2026-12-23',
            'amount'         => '150.00',
            'receiptNumber'  => "POS {$saleId}",
            'paymentMethods' => ['Cash'],
            'items'          => [['name' => 'Paracetamol 500mg', 'quantity' => 2, 'total' => 150]],
            'cashier'        => 'Lineo M',
        ], $this->sentBody($calls[0]));

        $entry = $this->syncEntry($saleId);
        $this->assertSame(SaleSync::SENT, $entry['status']);
        $this->assertSame("pos-x-{$saleId}", $entry['payment_id']);
        $this->assertNull($entry['last_error']);
    }

    public function testSaleWithoutACustomerIsNotSentAnywhere(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $saleId = $this->createPaidSale($this->employeeId, null);
        $calls  = $this->injectCurl([]);

        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);

        $this->assertCount(0, $calls);
        $this->assertNull($this->syncEntry($saleId));
    }

    public function testSaleForACustomerWhoIsNotAPatientIsNotSent(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $saleId = $this->createPaidSale($this->employeeId, $this->createCustomer(null));
        $calls  = $this->injectCurl([]);

        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);

        $this->assertCount(0, $calls);
        $this->assertNull($this->syncEntry($saleId));
    }

    public function testReturnIsSentAsANegativeAmountAgainstTheOriginalSale(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $customerId = $this->createCustomer('12345');
        $saleId     = $this->createPaidSale($this->employeeId, $customerId, [['Cash', -50.00]], -2, 25.00);
        $calls      = $this->injectCurl([[201, ['paymentId' => 'p']]]);

        Events::trigger('return_completed', $saleId, 77, []);

        $body = $this->sentBody($calls[0]);
        $this->assertSame('return', $body['type']);
        $this->assertSame('-50.00', $body['amount']);
        $this->assertSame(77, $body['originalSaleId']);
        $this->assertSame(SaleSync::SENT, $this->syncEntry($saleId)['status']);
    }

    public function testClinicBeingDownNeverReachesTheCashierAndTheSaleWaits(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $saleId = $this->createPaidSale($this->employeeId, $this->createCustomer('12345'));
        $this->injectCurl([new RuntimeException('cURL error 7: Failed to connect')]);

        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);

        $entry = $this->syncEntry($saleId);
        $this->assertSame(SaleSync::PENDING, $entry['status']);
        $this->assertSame(1, (int) $entry['attempts']);
        $this->assertStringContainsString('No response from the clinic system', $entry['last_error']);
        $this->assertGreaterThan(date('Y-m-d H:i:s'), $entry['next_attempt_at']);
    }

    public function testWaitingSaleGoesOutWithTheNextSuccessfulSale(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $customerId = $this->createCustomer('12345');
        $first      = $this->createPaidSale($this->employeeId, $customerId);
        $this->injectCurl([[503, 'unavailable']]);
        Events::trigger('sale_completed', $first, SALE_TYPE_POS, []);
        $this->assertSame(SaleSync::PENDING, $this->syncEntry($first)['status']);

        // Its retry time arrives, and the pause after the outage is over.
        Database::connect()->table('fhcp_sale_sync')->where('sale_id', $first)->update(['next_attempt_at' => '2000-01-01 00:00:00']);
        $this->config->setValue('fhcp', 'paused_until', '0');

        $second = $this->createPaidSale($this->employeeId, $customerId);
        $calls  = $this->injectCurl([[201, ['paymentId' => 'second']], [201, ['paymentId' => 'first']]]);
        Events::trigger('sale_completed', $second, SALE_TYPE_POS, []);

        $this->assertSame([$second, $first], [$this->sentBody($calls[0])['saleId'], $this->sentBody($calls[1])['saleId']]);
        $this->assertSame(SaleSync::SENT, $this->syncEntry($first)['status']);
        $this->assertSame(SaleSync::SENT, $this->syncEntry($second)['status']);
    }

    public function testBacklogIsNotAttemptedWhileTheClinicIsStillDown(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $customerId = $this->createCustomer('12345');
        $first      = $this->createPaidSale($this->employeeId, $customerId);
        (new SaleSync())->enqueue($first, 'sale', null, '12345');
        $second = $this->createPaidSale($this->employeeId, $customerId);
        $calls  = $this->injectCurl([new RuntimeException('cURL error 28: timed out')]);

        Events::trigger('sale_completed', $second, SALE_TYPE_POS, []);

        // One timeout for the new sale, and no further waiting on the old one.
        $this->assertCount(1, $calls);
        $this->assertSame(SaleSync::PENDING, $this->syncEntry($first)['status']);
    }

    public function testDuringAnOutageLaterSalesAreQueuedWithoutWaitingOnTheClinic(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $customerId = $this->createCustomer('12345');
        $first      = $this->createPaidSale($this->employeeId, $customerId);
        $second     = $this->createPaidSale($this->employeeId, $customerId);
        $third      = $this->createPaidSale($this->employeeId, $customerId);
        $calls      = $this->injectCurl([new RuntimeException('cURL error 28: timed out')]);

        Events::trigger('sale_completed', $first, SALE_TYPE_POS, []);
        Events::trigger('sale_completed', $second, SALE_TYPE_POS, []);
        Events::trigger('sale_completed', $third, SALE_TYPE_POS, []);
        Events::trigger('user_logged_in', $this->employeeId, []);

        // One timeout in total, not one per sale; nothing is lost.
        $this->assertCount(1, $calls);

        foreach ([$first, $second, $third] as $saleId) {
            $this->assertSame(SaleSync::PENDING, $this->syncEntry($saleId)['status']);
        }
    }

    public function testSendingResumesOnceThePauseIsOverAndClearsTheBacklog(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $customerId = $this->createCustomer('12345');
        $first      = $this->createPaidSale($this->employeeId, $customerId);
        $second     = $this->createPaidSale($this->employeeId, $customerId);
        $this->injectCurl([[502, 'bad gateway']]);
        Events::trigger('sale_completed', $first, SALE_TYPE_POS, []);
        Events::trigger('sale_completed', $second, SALE_TYPE_POS, []);

        // The pause and the first sale's retry wait both run out.
        $this->config->setValue('fhcp', 'paused_until', (string) (time() - 1));
        Database::connect()->table('fhcp_sale_sync')->where('sale_id', $first)->update(['next_attempt_at' => '2000-01-01 00:00:00']);

        $third = $this->createPaidSale($this->employeeId, $customerId);
        $calls = $this->injectCurl([[201, ['paymentId' => 'c']], [201, ['paymentId' => 'a']], [201, ['paymentId' => 'b']]]);
        Events::trigger('sale_completed', $third, SALE_TYPE_POS, []);

        $this->assertCount(3, $calls);

        foreach ([$first, $second, $third] as $saleId) {
            $this->assertSame(SaleSync::SENT, $this->syncEntry($saleId)['status']);
        }
    }

    public function testARefusalDoesNotPauseSending(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $unknown = $this->createPaidSale($this->employeeId, $this->createCustomer('99999', 'No', 'Body'));
        $known   = $this->createPaidSale($this->employeeId, $this->createCustomer('12345'));
        $calls   = $this->injectCurl([
            [404, ['error' => ['code' => 'PATIENT_NOT_FOUND', 'message' => 'Patient not found']]],
            [201, ['paymentId' => 'p']],
        ]);

        Events::trigger('sale_completed', $unknown, SALE_TYPE_POS, []);
        Events::trigger('sale_completed', $known, SALE_TYPE_POS, []);

        $this->assertCount(2, $calls);
        $this->assertSame(SaleSync::SENT, $this->syncEntry($known)['status']);
    }

    public function testThePauseCannotBeSetFromTheSettingsForm(): void
    {
        $this->configure();

        $this->plugin->saveSettings(['paused_until' => (string) (time() + 99999), 'api_url' => 'https://api.clinic.test']);

        $this->assertNull($this->stored('paused_until'));
    }

    public function testSaleTheClinicRefusesIsNotRetriedOnItsOwn(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $saleId = $this->createPaidSale($this->employeeId, $this->createCustomer('99999'));
        $this->injectCurl([[404, ['error' => ['code' => 'PATIENT_NOT_FOUND', 'message' => 'Patient not found']]]]);

        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);

        $entry = $this->syncEntry($saleId);
        $this->assertSame(SaleSync::FAILED, $entry['status']);
        $this->assertSame('HTTP 404 Patient not found', $entry['last_error']);
        $this->assertSame([], (new SaleSync())->due(10, '2099-01-01 00:00:00'));
    }

    public function testRefusedKeyKeepsTheSaleWaitingForTheKeyToBeFixed(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $saleId = $this->createPaidSale($this->employeeId, $this->createCustomer('12345'));
        $this->injectCurl([[403, ['message' => 'Forbidden']]]);

        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);

        $entry = $this->syncEntry($saleId);
        $this->assertSame(SaleSync::PENDING, $entry['status']);
        $this->assertStringContainsString('refused the integration key', $entry['last_error']);
    }

    public function testSameSaleCompletingTwiceIsSentOnce(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $saleId = $this->createPaidSale($this->employeeId, $this->createCustomer('12345'));
        $calls  = $this->injectCurl([[201, ['paymentId' => 'p']]]);

        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);
        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);

        $this->assertCount(1, $calls);
    }

    public function testSaleKeepsThePatientItWasMadeForIfTheCustomerIsRelinked(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $customerId = $this->createCustomer('12345');
        $saleId     = $this->createPaidSale($this->employeeId, $customerId);
        $this->injectCurl([[503, 'down']]);
        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);

        (new PatientLink())->link($customerId, '67890', 'Someone Else');
        Database::connect()->table('fhcp_sale_sync')->where('sale_id', $saleId)->update(['next_attempt_at' => null]);
        $calls = $this->injectCurl([[201, ['paymentId' => 'p']]]);
        $this->plugin->syncService()->flush();

        $this->assertSame('12345', $this->sentBody($calls[0])['patientId']);
    }

    public function testWithNoConnectionConfiguredTheSaleWaitsAndNothingIsRequested(): void
    {
        $this->plugin->install();
        $this->plugin->registerEvents();
        $saleId = $this->createPaidSale($this->employeeId, $this->createCustomer('12345'));
        $calls  = $this->injectCurl([]);

        Events::trigger('sale_completed', $saleId, SALE_TYPE_POS, []);

        $this->assertCount(0, $calls);
        $this->assertSame(SaleSync::PENDING, $this->syncEntry($saleId)['status']);
    }

    public function testQueuedSalesGoOutWhenSomeoneSignsIn(): void
    {
        $this->configure();
        $this->plugin->registerEvents();
        $saleId = $this->createPaidSale($this->employeeId, $this->createCustomer('12345'));
        (new SaleSync())->enqueue($saleId, 'sale', null, '12345');
        $calls = $this->injectCurl([[200, ['paymentId' => 'p', 'duplicate' => true]]]);

        Events::trigger('user_logged_in', $this->employeeId, []);

        $this->assertCount(1, $calls);
        $this->assertSame(SaleSync::SENT, $this->syncEntry($saleId)['status']);
    }

    public function testQueuedSaleThatWasDeletedFromThePosStopsBeingRetried(): void
    {
        $this->configure();
        (new SaleSync())->enqueue(987654, 'sale', null, '12345');
        $calls = $this->injectCurl([]);

        $this->plugin->syncService()->flush();

        $this->assertCount(0, $calls);
        $this->assertSame(SaleSync::FAILED, $this->syncEntry(987654)['status']);
    }

    public function testDeletingACustomerRemovesTheirPatientLink(): void
    {
        $this->plugin->install();
        $this->plugin->registerEvents();
        $customerId = $this->createCustomer('12345');

        Events::trigger('customer_deleted', $customerId, '', []);

        $this->assertNull((new PatientLink())->patientIdFor($customerId));
    }

    public function testRetryWaitsGrowButAreCapped(): void
    {
        $queue = new SaleSync();
        $queue->enqueue(1, 'sale', null, '12345');

        $waits = [];

        for ($attempt = 1; $attempt <= 9; $attempt++) {
            $before = time();
            $queue->markRetry(1, 'down');
            $waits[] = (int) round((strtotime($queue->entry(1)['next_attempt_at']) - $before) / 60);
        }

        $this->assertSame([1, 2, 4, 8, 16, 32, 60, 60, 60], $waits);
        $this->assertSame(9, (int) $queue->entry(1)['attempts']);
    }
}
