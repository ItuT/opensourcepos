<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Tests;

use App\Libraries\Plugins\PluginManager;
use App\Models\PluginConfig;
use App\Plugins\FhcpPlugin\Controllers\FhcpController;
use App\Plugins\FhcpPlugin\Controllers\PatientController;
use App\Plugins\FhcpPlugin\Controllers\SettingsController;
use App\Plugins\FhcpPlugin\FhcpPlugin;
use App\Plugins\FhcpPlugin\Models\PatientLink;
use App\Plugins\FhcpPlugin\Models\SaleSync;
use App\Plugins\FhcpPlugin\Tests\Support\FhcpFixtureTrait;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\App;
use Config\Database;
use Config\Services;
use RuntimeException;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PluginTestCase;

/**
 * The plugin's HTTP endpoints: who may call them, and what choosing a
 * patient at the till does.
 *
 * @internal
 */
final class ControllersTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FhcpFixtureTrait;
    use EmployeeFixtureTrait;

    private const KEY     = 'fhcpk_0123456789abcdef_s3cr3t';
    private const PATIENT = ['patientId' => '12345', 'firstName' => 'Thabo', 'lastName' => 'Mokoena', 'fullName' => 'Thabo Mokoena', 'phone' => '5000 8052'];

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private FhcpPlugin $plugin;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpFhcp();

        $this->plugin = new FhcpPlugin();
        $this->plugin->install();
        $this->plugin->saveSettings(['api_url' => 'https://api.clinic.test', 'api_key' => self::KEY]);
        $this->enableFhcp();

        $manager = $this->createMock(PluginManager::class);
        $manager->method('getPlugin')->willReturn($this->plugin);
        Services::injectMock('pluginManager', $manager);
    }

    protected function tearDown(): void
    {
        $this->tearDownFhcp();
        Services::resetSingle('session');

        parent::tearDown();
    }

    private function signInWith(array $permissionIds): int
    {
        // The POS treats a module with sub-permissions as granted only when
        // at least one of those is granted too (Employee::has_module_grant).
        if (in_array('sales', $permissionIds, true)) {
            $permissionIds[] = 'sales_stock';
        }

        $grants = array_map(
            static fn (string $permissionId): array => ['permission_id' => $permissionId, 'menu_group' => 'home'],
            $permissionIds,
        );

        $personId = $this->createEmployee(grants: $grants);

        $session = Services::session();
        $session->set('person_id', $personId);
        $session->set('menu_group', 'home');
        $session->remove('sales_customer');

        return $personId;
    }

    private function request(string $method, array $data = []): IncomingRequest
    {
        $config  = config(App::class);
        $request = new IncomingRequest($config, new SiteURI($config, 'fhcp'), '', new UserAgent());
        $request->setMethod($method);
        $request->setGlobal($method === 'GET' ? 'get' : 'post', $data);

        return $request;
    }

    /**
     * @template T of \App\Controllers\BaseController
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function controller(string $class, IncomingRequest $request)
    {
        $controller = new $class();
        $controller->initController($request, new Response(config(App::class)), Services::logger());

        return $controller;
    }

    private function json($response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    private function customerRow(int $personId): array
    {
        return Database::connect()->table('people')
            ->join('customers', 'customers.person_id = people.person_id')
            ->where('people.person_id', $personId)
            ->get()
            ->getRowArray();
    }

    // ── Access ───────────────────────────────────────────────────────────

    public function testPatientSearchNeedsTheSalesPermission(): void
    {
        $this->signInWith(['customers']);

        $this->expectException(RedirectException::class);
        new PatientController();
    }

    public function testStatusPageNeedsTheClinicPermission(): void
    {
        $this->signInWith(['sales']);

        $this->expectException(RedirectException::class);
        new FhcpController();
    }

    public function testTestConnectionNeedsThePluginsPermission(): void
    {
        $this->signInWith(['sales', 'fhcp']);

        $this->expectException(RedirectException::class);
        new SettingsController();
    }

    public function testDisabledPluginServesNothing(): void
    {
        $this->signInWith(['sales']);
        (new PluginConfig())->setValue('fhcp', 'enabled', '0', true);

        $this->expectException(PageNotFoundException::class);
        new PatientController();
    }

    // ── Search ───────────────────────────────────────────────────────────

    public function testSearchReturnsWhatTheClinicFound(): void
    {
        $this->signInWith(['sales']);
        $calls = $this->injectCurl([[200, ['items' => [self::PATIENT, ['fullName' => 'no id, skipped']], 'count' => 2]]]);

        $result = $this->json($this->controller(PatientController::class, $this->request('GET', ['q' => ' mokoena ']))->getSearch());

        $this->assertSame(['q' => 'mokoena'], $calls[0]['options']['query']);
        $this->assertSame([
            'success' => true,
            'items'   => [['patient_id' => '12345', 'name' => 'Thabo Mokoena', 'phone' => '5000 8052']],
        ], $result);
    }

    public function testShortSearchDoesNotCallTheClinic(): void
    {
        $this->signInWith(['sales']);
        $calls = $this->injectCurl([]);

        $result = $this->json($this->controller(PatientController::class, $this->request('GET', ['q' => 'm']))->getSearch());

        $this->assertSame(['success' => true, 'items' => []], $result);
        $this->assertCount(0, $calls);
    }

    public function testSearchSaysSoWhenTheClinicCannotBeReached(): void
    {
        $this->signInWith(['sales']);
        $this->injectCurl([new RuntimeException('cURL error 7')]);

        $result = $this->json($this->controller(PatientController::class, $this->request('GET', ['q' => 'mokoena']))->getSearch());

        $this->assertFalse($result['success']);
        $this->assertSame([], $result['items']);
        $this->assertSame(lang('FhcpPlugin.clinic_unreachable'), $result['message']);
    }

    // ── Select ───────────────────────────────────────────────────────────

    public function testChoosingANewPatientCreatesTheCustomerAndPutsThemOnTheSale(): void
    {
        $employeeId = $this->signInWith(['sales']);
        $calls      = $this->injectCurl([[200, self::PATIENT]]);

        $result = $this->json($this->controller(PatientController::class, $this->request('POST', ['patient_id' => '12345']))->postSelect());

        $this->assertTrue($result['success']);
        $this->assertSame('https://api.clinic.test/integrations/pos/patients/12345', $calls[0]['url']);

        $customerId = $result['customer_id'];
        $customer   = $this->customerRow($customerId);
        $this->assertSame('Thabo', $customer['first_name']);
        $this->assertSame('Mokoena', $customer['last_name']);
        $this->assertSame('5000 8052', $customer['phone_number']);
        $this->assertSame(0, (int) $customer['deleted']);
        $this->assertSame($employeeId, (int) $customer['employee_id']);

        $this->assertSame('12345', (new PatientLink())->patientIdFor($customerId));
        $this->assertSame($customerId, (int) Services::session()->get('sales_customer'));
    }

    public function testNameAndPhoneComeFromTheClinicNotTheBrowser(): void
    {
        $this->signInWith(['sales']);
        $this->injectCurl([[200, self::PATIENT]]);

        $result = $this->json($this->controller(PatientController::class, $this->request('POST', [
            'patient_id' => '12345',
            'name'       => 'Someone Else',
            'first_name' => 'Forged',
            'phone'      => '000',
        ]))->postSelect());

        $customer = $this->customerRow($result['customer_id']);
        $this->assertSame('Thabo', $customer['first_name']);
        $this->assertSame('5000 8052', $customer['phone_number']);
    }

    public function testChoosingTheSamePatientAgainReusesTheirCustomer(): void
    {
        $this->signInWith(['sales']);
        $existing = $this->createCustomer('12345', 'Old', 'Name');
        Database::connect()->table('customers')->where('person_id', $existing)->update(['discount' => 10]);
        $this->injectCurl([[200, ['phone' => '6211 0000'] + self::PATIENT]]);

        $result = $this->json($this->controller(PatientController::class, $this->request('POST', ['patient_id' => '12345']))->postSelect());

        $this->assertSame($existing, $result['customer_id']);
        $this->assertSame(1, Database::connect()->table('fhcp_patient_links')->where('patient_id', '12345')->countAllResults());

        // Identity is refreshed from the clinic; the POS's own settings stay.
        $customer = $this->customerRow($existing);
        $this->assertSame('Thabo', $customer['first_name']);
        $this->assertSame('6211 0000', $customer['phone_number']);
        $this->assertSame('10.00', $customer['discount']);
        $this->assertSame($existing, (int) Services::session()->get('sales_customer'));
    }

    public function testPatientWhoseCustomerWasDeletedGetsAFreshOne(): void
    {
        $this->signInWith(['sales']);
        $deleted = $this->createCustomer('12345');
        Database::connect()->table('customers')->where('person_id', $deleted)->update(['deleted' => 1]);
        $this->injectCurl([[200, self::PATIENT]]);

        $result = $this->json($this->controller(PatientController::class, $this->request('POST', ['patient_id' => '12345']))->postSelect());

        $this->assertTrue($result['success']);
        $this->assertNotSame($deleted, $result['customer_id']);
        $this->assertNull((new PatientLink())->patientIdFor($deleted));
        $this->assertSame('12345', (new PatientLink())->patientIdFor($result['customer_id']));
    }

    public function testPatientTheClinicDoesNotHaveIsNotLinked(): void
    {
        $this->signInWith(['sales']);
        $this->injectCurl([[404, ['error' => ['code' => 'PATIENT_NOT_FOUND', 'message' => 'Patient not found']]]]);
        $before = Database::connect()->table('customers')->countAllResults();

        $result = $this->json($this->controller(PatientController::class, $this->request('POST', ['patient_id' => '99999']))->postSelect());

        $this->assertFalse($result['success']);
        $this->assertSame(lang('FhcpPlugin.patient_not_found'), $result['message']);
        $this->assertSame($before, Database::connect()->table('customers')->countAllResults());
        $this->assertSame(0, Database::connect()->table('fhcp_patient_links')->countAllResults());
        $this->assertEmpty(Services::session()->get('sales_customer'));
    }

    public function testMalformedPatientIdNeverReachesTheClinic(): void
    {
        $this->signInWith(['sales']);
        $calls = $this->injectCurl([]);

        foreach (['', '../sales', '12 345', str_repeat('9', 41), "123\n45", '12345/extra', '<b>1</b>'] as $patientId) {
            $result = $this->json($this->controller(PatientController::class, $this->request('POST', ['patient_id' => $patientId]))->postSelect());
            $this->assertFalse($result['success'], "Accepted: {$patientId}");
        }

        $this->assertCount(0, $calls);
    }

    // ── Status page ──────────────────────────────────────────────────────

    public function testRetryNowSendsWaitingAndRefusedSales(): void
    {
        $employeeId = $this->signInWith(['fhcp']);
        $customerId = $this->createCustomer('12345');
        $waiting    = $this->createPaidSale($employeeId, $customerId);
        $refused    = $this->createPaidSale($employeeId, $customerId);
        $queue      = new SaleSync();
        $queue->enqueue($waiting, 'sale', null, '12345');
        $queue->markRetry($waiting, 'down');
        $queue->enqueue($refused, 'sale', null, '12345');
        $queue->markFailed($refused, 'HTTP 404 Patient not found');
        $calls = $this->injectCurl([[201, ['paymentId' => 'a']], [201, ['paymentId' => 'b']]]);

        $result = $this->json($this->controller(FhcpController::class, $this->request('POST'))->postRetry());

        $this->assertTrue($result['success']);
        $this->assertCount(2, $calls);
        $this->assertSame(['pending' => 0, 'sent' => 2, 'failed' => 0], $queue->counts());
    }

    public function testRetryNowReportsWhatIsStillWaiting(): void
    {
        $employeeId = $this->signInWith(['fhcp']);
        $saleId     = $this->createPaidSale($employeeId, $this->createCustomer('12345'));
        (new SaleSync())->enqueue($saleId, 'sale', null, '12345');
        $this->injectCurl([[503, 'down']]);

        $result = $this->json($this->controller(FhcpController::class, $this->request('POST'))->postRetry());

        $this->assertFalse($result['success']);
        $this->assertSame(SaleSync::PENDING, $this->syncEntry($saleId)['status']);
    }

    // ── Test connection ──────────────────────────────────────────────────

    public function testTestConnectionUsesTheTypedAddressAndKey(): void
    {
        $this->signInWith(['plugins']);
        $calls = $this->injectCurl([[200, ['ok' => true, 'clinicName' => 'Family Health Clinic']]]);

        $result = $this->json($this->controller(SettingsController::class, $this->request('POST', [
            'api_url' => 'https://new.clinic.test/',
            'api_key' => 'fhcpk_new',
        ]))->postTestConnection());

        $this->assertTrue($result['success']);
        $this->assertSame('https://new.clinic.test/integrations/pos/ping', $calls[0]['url']);
        $this->assertSame('Bearer fhcpk_new', $calls[0]['options']['headers']['Authorization']);
    }

    public function testStoredKeyIsNeverSentToANewlyTypedAddress(): void
    {
        $this->signInWith(['plugins']);
        $calls = $this->injectCurl([]);

        $result = $this->json($this->controller(SettingsController::class, $this->request('POST', [
            'api_url' => 'https://attacker.test',
            'api_key' => '',
        ]))->postTestConnection());

        $this->assertFalse($result['success']);
        $this->assertCount(0, $calls);
    }

    public function testBlankKeyTestsTheStoredKeyAgainstTheStoredAddress(): void
    {
        $this->signInWith(['plugins']);
        $calls = $this->injectCurl([[200, ['ok' => true, 'clinicName' => '']]]);

        $result = $this->json($this->controller(SettingsController::class, $this->request('POST', [
            'api_url' => 'https://api.clinic.test/',
            'api_key' => '',
        ]))->postTestConnection());

        $this->assertTrue($result['success']);
        $this->assertSame('Bearer ' . self::KEY, $calls[0]['options']['headers']['Authorization']);
    }

    public function testTestConnectionReportsARefusedKey(): void
    {
        $this->signInWith(['plugins']);
        $this->injectCurl([[403, ['message' => 'Forbidden']]]);

        $result = $this->json($this->controller(SettingsController::class, $this->request('POST', [
            'api_url' => 'https://api.clinic.test',
            'api_key' => 'fhcpk_wrong',
        ]))->postTestConnection());

        $this->assertFalse($result['success']);
        $this->assertSame(lang('FhcpPlugin.key_refused'), $result['message']);
    }

    public function testTestConnectionRefusesAnUnsafeAddressWithoutCallingIt(): void
    {
        $this->signInWith(['plugins']);
        $calls = $this->injectCurl([]);

        $result = $this->json($this->controller(SettingsController::class, $this->request('POST', [
            'api_url' => 'ftp://api.clinic.test',
            'api_key' => 'fhcpk_new',
        ]))->postTestConnection());

        $this->assertFalse($result['success']);
        $this->assertCount(0, $calls);
    }
}
