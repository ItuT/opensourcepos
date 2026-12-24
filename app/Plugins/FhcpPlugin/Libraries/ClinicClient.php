<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Libraries;

use Config\Services;
use Throwable;

/**
 * HTTP client for the clinic management system's point-of-sale API.
 *
 * Every call is started here, by the POS: the clinic system never calls in.
 * That keeps the integration working when the POS runs on a machine inside
 * the clinic with no public address.
 *
 * Credentials are injected (see FhcpPlugin::client()) so this class can be
 * used and tested without the plugin's stored configuration.
 */
class ClinicClient
{
    private const PLUGIN_ID = 'fhcp';

    /**
     * Seconds. Short, because a sale completion waits on this.
     */
    private const TIMEOUT = 8;

    private const CONNECT_TIMEOUT = 4;

    public function __construct(
        private readonly string $apiUrl,
        private readonly string $apiKey,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->apiUrl !== '' && $this->apiKey !== '';
    }

    public function ping(): ClinicResponse
    {
        return $this->request('GET', 'ping');
    }

    public function searchPatients(string $query): ClinicResponse
    {
        return $this->request('GET', 'patients', query: ['q' => $query]);
    }

    public function getPatient(string $patientId): ClinicResponse
    {
        return $this->request('GET', 'patients/' . rawurlencode($patientId));
    }

    public function recordSale(array $sale): ClinicResponse
    {
        return $this->request('POST', 'sales', json: $sale);
    }

    private function request(string $method, string $path, array $query = [], ?array $json = null): ClinicResponse
    {
        if (!$this->isConfigured()) {
            return new ClinicResponse(0, null, 'The clinic connection is not configured');
        }

        $options = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->apiKey,
                'Accept'        => 'application/json',
            ],
            'timeout'         => self::TIMEOUT,
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'http_errors'     => false,
            // The key must only ever go to the configured host.
            'allow_redirects' => false,
        ];

        if ($query !== []) {
            $options['query'] = $query;
        }

        if ($json !== null) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body']                    = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $url = rtrim($this->apiUrl, '/') . '/integrations/pos/' . $path;

        try {
            $response = Services::curlrequest()->request($method, $url, $options);
        } catch (Throwable $e) {
            // The message can contain the URL but never the key, which is
            // only ever sent as a header.
            log_plugin_message('error', "{$method} {$path} failed: " . $e->getMessage(), self::PLUGIN_ID, 'api');

            return new ClinicResponse(0, null, $this->transportReason($e));
        }

        $status = $response->getStatusCode();
        $body   = json_decode((string) $response->getBody(), true);

        if ($status >= 400) {
            log_plugin_message('warning', "{$method} {$path} returned HTTP {$status}", self::PLUGIN_ID, 'api');
        }

        return new ClinicResponse($status, is_array($body) ? $body : null);
    }

    /**
     * Staff see this, so keep it to the cause without the URL.
     */
    private function transportReason(Throwable $e): string
    {
        $message = $e->getMessage();

        if (stripos($message, 'timed out') !== false || stripos($message, 'timeout') !== false) {
            return 'timed out';
        }

        if (stripos($message, 'resolve host') !== false) {
            return 'address could not be found';
        }

        if (stripos($message, 'SSL') !== false || stripos($message, 'certificate') !== false) {
            return 'secure connection failed';
        }

        return 'connection failed';
    }
}
