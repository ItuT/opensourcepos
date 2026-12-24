<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Tests;

use App\Plugins\FhcpPlugin\Libraries\ClinicResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\PluginTestCase;

/**
 * Retry-or-not is the decision that keeps sales from being lost (retry too
 * little) or stuck forever (retry what will never succeed).
 *
 * @internal
 */
final class ClinicResponseTest extends PluginTestCase
{
    #[DataProvider('provideOkAndRetryable')]
    public function testOkAndRetryable(int $status, bool $ok, bool $retryable): void
    {
        $response = new ClinicResponse($status);

        $this->assertSame($ok, $response->ok());
        $this->assertSame($retryable, $response->isRetryable());
    }

    public static function provideOkAndRetryable(): iterable
    {
        return [
            'recorded'              => [201, true, false],
            'already recorded'      => [200, true, false],
            'no response'           => [0, false, true],
            'clinic error'          => [500, false, true],
            'gateway timeout'       => [504, false, true],
            'busy'                  => [429, false, true],
            'key refused (401)'     => [401, false, true],
            'key refused (403)'     => [403, false, true],
            'invalid sale'          => [400, false, false],
            'patient not found'     => [404, false, false],
            'redirect is not an ok' => [302, false, false],
        ];
    }

    public function testDescribeNamesTheClinicsReason(): void
    {
        $response = new ClinicResponse(404, ['error' => ['code' => 'PATIENT_NOT_FOUND', 'message' => 'Patient not found']]);

        $this->assertSame('HTTP 404 Patient not found', $response->describe());
        $this->assertSame('PATIENT_NOT_FOUND', $response->errorCode());
    }

    public function testDescribeHandlesGatewayAndTransportFailures(): void
    {
        $this->assertSame('The clinic system refused the integration key (HTTP 403)', (new ClinicResponse(403, ['message' => 'Forbidden']))->describe());
        $this->assertSame('No response from the clinic system: timed out', (new ClinicResponse(0, null, 'timed out'))->describe());
        $this->assertSame('HTTP 502', (new ClinicResponse(502))->describe());
        $this->assertSame('', (new ClinicResponse(201))->describe());
    }

    public function testUnexpectedBodyShapesDoNotBreakDescribe(): void
    {
        $response = new ClinicResponse(400, ['error' => 'plain string']);

        $this->assertSame('HTTP 400', $response->describe());
        $this->assertSame('', $response->errorCode());
    }
}
