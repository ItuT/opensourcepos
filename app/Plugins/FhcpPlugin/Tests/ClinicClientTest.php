<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Tests;

use App\Plugins\FhcpPlugin\Libraries\ClinicClient;
use App\Plugins\FhcpPlugin\Tests\Support\FhcpFixtureTrait;
use CodeIgniter\Test\DatabaseTestTrait;
use RuntimeException;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\PluginTestCase;

/**
 * @internal
 */
final class ClinicClientTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use FhcpFixtureTrait;

    private const KEY = 'fhcpk_0123456789abcdef_s3cr3t';

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpFhcp();
    }

    protected function tearDown(): void
    {
        $this->tearDownFhcp();

        parent::tearDown();
    }

    private function client(string $url = 'https://api.clinic.test/'): ClinicClient
    {
        return new ClinicClient($url, self::KEY);
    }

    public function testRequestsGoToThePosRoutesWithTheKeyAsBearer(): void
    {
        $calls = $this->injectCurl([[200, ['ok' => true]]]);

        $response = $this->client()->ping();

        $this->assertTrue($response->ok());
        $this->assertSame('GET', $calls[0]['method']);
        $this->assertSame('https://api.clinic.test/integrations/pos/ping', $calls[0]['url']);
        $this->assertSame('Bearer ' . self::KEY, $calls[0]['options']['headers']['Authorization']);
    }

    public function testKeyIsNeverFollowedToAnotherHostAndErrorsAreNotThrown(): void
    {
        $calls = $this->injectCurl([[200, ['ok' => true]]]);

        $this->client()->ping();

        $this->assertFalse($calls[0]['options']['allow_redirects']);
        $this->assertFalse($calls[0]['options']['http_errors']);
        $this->assertLessThanOrEqual(10, $calls[0]['options']['timeout']);
    }

    public function testSearchSendsTheQueryAsAParameter(): void
    {
        $calls = $this->injectCurl([[200, ['items' => []]]]);

        $this->client()->searchPatients('mok & co');

        $this->assertSame('https://api.clinic.test/integrations/pos/patients', $calls[0]['url']);
        $this->assertSame(['q' => 'mok & co'], $calls[0]['options']['query']);
    }

    public function testPatientIdCannotChangeThePath(): void
    {
        $calls = $this->injectCurl([[404, ['error' => ['code' => 'PATIENT_NOT_FOUND']]]]);

        $this->client()->getPatient('../sales?x=1');

        $this->assertSame('https://api.clinic.test/integrations/pos/patients/..%2Fsales%3Fx%3D1', $calls[0]['url']);
    }

    public function testRecordSalePostsJson(): void
    {
        $calls = $this->injectCurl([[201, ['paymentId' => 'pos-a1b2c3-101']]]);

        $response = $this->client()->recordSale(['saleId' => 101, 'amount' => '150.00', 'cashier' => "Mats'ekelo"]);

        $this->assertSame('POST', $calls[0]['method']);
        $this->assertSame('https://api.clinic.test/integrations/pos/sales', $calls[0]['url']);
        $this->assertSame('application/json', $calls[0]['options']['headers']['Content-Type']);
        $this->assertSame(['saleId' => 101, 'amount' => '150.00', 'cashier' => "Mats'ekelo"], $this->sentBody($calls[0]));
        $this->assertSame('pos-a1b2c3-101', $response->body['paymentId']);
    }

    public function testTransportFailureBecomesARetryableResponseWithoutTheUrlOrKey(): void
    {
        $this->injectCurl([new RuntimeException('cURL error 28: Operation timed out after 8001 ms for https://api.clinic.test/x Bearer ' . self::KEY)]);

        $response = $this->client()->ping();

        $this->assertSame(0, $response->status);
        $this->assertTrue($response->isRetryable());
        $this->assertSame('No response from the clinic system: timed out', $response->describe());
        $this->assertStringNotContainsString(self::KEY, $response->describe());
    }

    public function testNonJsonErrorPageIsStillAResponse(): void
    {
        $this->injectCurl([[502, '<html>Bad Gateway</html>']]);

        $response = $this->client()->ping();

        $this->assertSame(502, $response->status);
        $this->assertNull($response->body);
        $this->assertTrue($response->isRetryable());
    }

    public function testUnconfiguredClientMakesNoRequest(): void
    {
        $calls = $this->injectCurl([]);

        $this->assertFalse((new ClinicClient('', self::KEY))->isConfigured());
        $this->assertFalse((new ClinicClient('https://api.clinic.test', ''))->isConfigured());
        $this->assertSame(0, (new ClinicClient('https://api.clinic.test', ''))->ping()->status);
        $this->assertCount(0, $calls);
    }
}
