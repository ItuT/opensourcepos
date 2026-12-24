<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Controllers;

use App\Controllers\Secure_Controller;
use App\Plugins\FhcpPlugin\FhcpPlugin;
use App\Plugins\FhcpPlugin\Libraries\ClinicClient;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * "Test connection" for the plugin's settings dialog. Guarded by the
 * 'plugins' permission, like the settings themselves.
 */
class SettingsController extends Secure_Controller
{
    use PluginControllerTrait;

    private readonly FhcpPlugin $plugin;

    public function __construct()
    {
        parent::__construct('plugins');

        $this->plugin = $this->enabledPlugin();
    }

    /**
     * Tests the address and key as typed, before they are saved. A blank
     * key means "the one already stored" — but the stored key is only ever
     * sent to the stored address, never to a new one typed into the form.
     */
    public function postTestConnection(): ResponseInterface
    {
        $url    = rtrim(trim((string) $this->request->getPost('api_url')), '/');
        $key    = trim((string) $this->request->getPost('api_key'));
        $stored = $this->plugin->getSettings();

        if ($url === '') {
            return $this->result(false, lang('FhcpPlugin.api_url_required'));
        }

        if (!FhcpPlugin::apiUrlAllowed($url)) {
            return $this->result(false, lang('FhcpPlugin.api_url_invalid'));
        }

        if ($key === '') {
            if (!$stored['api_key_configured']) {
                return $this->result(false, lang('FhcpPlugin.api_key_required'));
            }

            if ($url !== $stored['api_url']) {
                return $this->result(false, lang('FhcpPlugin.reenter_key_for_new_url'));
            }

            $client = $this->plugin->client();
        } else {
            $client = new ClinicClient($url, $key);
        }

        $response = $client->ping();

        if ($response->ok() && !empty($response->body['ok'])) {
            $clinic = (string) ($response->body['clinicName'] ?? '');

            return $this->result(true, $clinic !== ''
                ? lang('FhcpPlugin.connection_ok_clinic', [$clinic])
                : lang('FhcpPlugin.connection_ok'));
        }

        if ($response->isAuthFailure()) {
            return $this->result(false, lang('FhcpPlugin.key_refused'));
        }

        return $this->result(false, lang('FhcpPlugin.clinic_unreachable'));
    }

    private function result(bool $success, string $message): ResponseInterface
    {
        return $this->response->setJSON(['success' => $success, 'message' => $message]);
    }
}
