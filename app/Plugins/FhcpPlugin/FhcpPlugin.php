<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin;

use App\Libraries\Plugins\BasePlugin;
use App\Libraries\Sale_lib;
use App\Models\Employee;
use App\Models\PluginMigrationModel;
use App\Plugins\FhcpPlugin\Libraries\ClinicClient;
use App\Plugins\FhcpPlugin\Libraries\ClinicResponse;
use App\Plugins\FhcpPlugin\Libraries\SalePayload;
use App\Plugins\FhcpPlugin\Libraries\SaleSyncService;
use App\Plugins\FhcpPlugin\Models\PatientLink;
use CodeIgniter\Events\Events;
use Config\Database;
use Config\Services;
use Throwable;

/**
 * Connects the POS to the FHCP clinic management system.
 *
 * The cashier picks a clinic patient at the till; the patient becomes (or is
 * matched to) a POS customer. When a sale or return for such a customer is
 * completed, it is recorded as a payment on the patient's record in the
 * clinic system.
 *
 * The POS stays the system of record for items, prices and stock; the clinic
 * system stays the system of record for patients. Nothing clinical is ever
 * fetched: a patient is an ID, a name and a phone number here.
 *
 * Copyright (c) 2026 Itumeleng Tlali
 */
class FhcpPlugin extends BasePlugin
{
    public const PLUGIN_ID = 'fhcp';

    /**
     * Doubles as the allowlist for saveSettings(), so a crafted form post
     * cannot write keys the plugin does not own (instance_id above all).
     */
    private const EDITABLE_SETTINGS = ['api_url', 'api_key'];

    /**
     * How many older queued sales to send along with a new one.
     */
    private const FLUSH_ON_SALE = 5;

    /**
     * After the clinic system fails to answer, sales are only queued for this
     * many seconds instead of each one waiting on its own timeout. A cashier
     * with a queue of patients should lose a few seconds once per outage, not
     * once per sale.
     */
    private const PAUSE_SECONDS = 120;

    private ?string $saveError = null;

    public function getPluginId(): string
    {
        return self::PLUGIN_ID;
    }

    public function getPluginName(): string
    {
        return 'FHCP Clinic';
    }

    public function getPluginDescription(): string
    {
        return lang('FhcpPlugin.description');
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function registerEvents(): void
    {
        Events::on('sale_completed', $this->onSaleCompleted(...));
        Events::on('return_completed', $this->onReturnCompleted(...));
        Events::on('customer_deleted', $this->onCustomerDeleted(...));
        Events::on('user_logged_in', $this->onUserLoggedIn(...));
        Events::on('view:sales_register_buttons', $this->injectRegisterPatient(...));
        Events::on('view:module_icon_fhcp', $this->injectModuleIcon(...));
    }

    public function install(): bool
    {
        $this->log('info', 'Installing FHCP Clinic plugin');

        foreach (self::EDITABLE_SETTINGS as $key) {
            if ($this->getSetting($key) === null) {
                $this->setSetting($key, '');
            }
        }

        $this->instanceId();
        // In the home menu, next to Sales: this page is where a cashier
        // starts a sale for a patient, not a back-office screen.
        $this->registerModule('fhcp', 75, 'home');

        return true;
    }

    /**
     * Leaves the database as it was before install. The outbox and the
     * patient links go with it; sales already recorded in the clinic system
     * are not touched.
     */
    public function uninstall(): bool
    {
        $this->log('info', 'Uninstalling FHCP Clinic plugin');

        $forge = Database::forge();
        $forge->dropTable('fhcp_sale_sync', true);
        $forge->dropTable('fhcp_patient_links', true);

        (new PluginMigrationModel())->setVersion($this->getPluginId(), 0);

        return true;
    }

    public function getConfigView(): ?string
    {
        return __DIR__ . DIRECTORY_SEPARATOR . 'Views' . DIRECTORY_SEPARATOR . 'config';
    }

    /**
     * Rendered into the browser, so the key is replaced by a flag saying
     * whether one is stored.
     */
    public function getSettings(): array
    {
        return [
            'api_url'            => $this->apiUrl(),
            'api_key'            => '',
            'api_key_configured' => $this->apiKey() !== '',
            'instance_id'        => $this->instanceId(),
        ];
    }

    /**
     * The form never renders the stored key, so an empty key field means
     * "unchanged". Nothing is persisted when the key cannot be encrypted, so
     * a failing encrypter can never downgrade it to plaintext.
     */
    public function saveSettings(array $settings): bool
    {
        $this->saveError = null;
        $normalized      = [];

        if (array_key_exists('api_url', $settings)) {
            $url = rtrim(trim((string) $settings['api_url']), '/');

            if ($url !== '' && !self::apiUrlAllowed($url)) {
                $this->saveError = lang('FhcpPlugin.api_url_invalid');

                return false;
            }

            $normalized['api_url'] = $url;
        }

        if (array_key_exists('api_key', $settings)) {
            $key = trim((string) $settings['api_key']);

            if ($key !== '') {
                $encrypted = $this->encrypt($key);

                if ($encrypted === null) {
                    $this->saveError = lang('FhcpPlugin.key_not_stored');

                    return false;
                }

                $normalized['api_key'] = $encrypted;
            } elseif (!empty($settings['clear_api_key'])) {
                $normalized['api_key'] = '';
            }
        }

        return $normalized === [] || parent::saveSettings($normalized);
    }

    public function getSaveError(): ?string
    {
        return $this->saveError;
    }

    /**
     * The key is sent to this address on every call, so it must be https.
     * Plain http is accepted only outside production, for a local test API.
     */
    public static function apiUrlAllowed(string $url): bool
    {
        $parts = parse_url($url);

        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');

        return $scheme === 'https' || ($scheme === 'http' && ENVIRONMENT !== 'production');
    }

    public function client(): ClinicClient
    {
        return new ClinicClient($this->apiUrl(), $this->apiKey());
    }

    public function syncService(): SaleSyncService
    {
        return new SaleSyncService($this->client(), $this->instanceId(), lang('Sales.due'));
    }

    /**
     * Identifies this POS installation to the clinic system, so sale numbers
     * from two POS databases connected to one clinic cannot collide. Created
     * once and never changed: changing it would make the clinic system treat
     * every already-recorded sale as new.
     */
    public function instanceId(): string
    {
        $id = (string) $this->getSetting('instance_id', '');

        if (preg_match('/^[a-z0-9]{4,16}$/', $id) !== 1) {
            $id = bin2hex(random_bytes(4));
            $this->setSetting('instance_id', $id);
        }

        return $id;
    }

    /**
     * BasePlugin::renderView() is protected, so this exposes it for the
     * plugin's own controllers.
     */
    public function renderPluginView(string $viewName, array $data = []): string
    {
        return $this->renderView($viewName, $data);
    }

    public function onSaleCompleted(int $saleId, int $saleType = SALE_TYPE_POS, array $pluginData = []): void
    {
        $this->syncSale($saleId, SalePayload::KIND_SALE, null);
    }

    public function onReturnCompleted(int $returnSaleId, int $originalSaleId = 0, array $pluginData = []): void
    {
        $this->syncSale($returnSaleId, SalePayload::KIND_RETURN, $originalSaleId > 0 ? $originalSaleId : null);
    }

    /**
     * A deleted customer is no longer anyone's patient here. Sales already
     * queued keep the patient they were made for.
     */
    public function onCustomerDeleted(int $personId, string $email = '', array $pluginData = []): void
    {
        try {
            (new PatientLink())->unlink($personId);
        } catch (Throwable $e) {
            $this->log('error', "Could not remove the patient link for customer {$personId}: " . $e->getMessage());
        }
    }

    /**
     * Sales that could not be sent earlier (the last ones of a day with the
     * connection down, say) go out when someone next signs in.
     */
    public function onUserLoggedIn(int $personId = 0, array $pluginData = []): void
    {
        if ($this->isPaused()) {
            return;
        }

        try {
            $this->syncService()->flush(self::FLUSH_ON_SALE);
        } catch (Throwable $e) {
            $this->log('error', 'Sending queued sales at sign-in failed: ' . $e->getMessage());
        }
    }

    /**
     * Shown in the register's checkout area: which clinic patient this sale
     * will be recorded against, or a way to choose one.
     */
    public function injectRegisterPatient(array $data = []): void
    {
        $personId = (int) session()->get('person_id');

        if ($personId === 0 || !model(Employee::class)->has_module_grant('sales', $personId)) {
            return;
        }

        $customerId = (new Sale_lib())->get_customer();
        $link       = $customerId > 0 ? (new PatientLink())->linkFor($customerId) : null;

        echo $this->renderView('register_patient', [
            'link'       => $link,
            'configured' => $this->client()->isConfigured(),
        ]);
    }

    public function injectModuleIcon(): void
    {
        echo $this->renderView('module_icon');
    }

    /**
     * Never lets a failure here reach the cashier: the sale is already
     * committed, and anything queued is retried later.
     */
    private function syncSale(int $saleId, string $kind, ?int $originalSaleId): void
    {
        try {
            $service = $this->syncService();

            if (!$service->queueSale($saleId, $kind, $originalSaleId)) {
                return;
            }

            // Queued is safe. Whether to also wait on the clinic right now
            // depends on whether it answered a moment ago.
            if ($this->isPaused()) {
                return;
            }

            $response = $service->send($saleId);
            $this->notePause($response);

            // Only clear the backlog when the clinic is answering.
            if ($response !== null && $response->ok()) {
                $service->flush(self::FLUSH_ON_SALE);
            }
        } catch (Throwable $e) {
            $this->log('error', "Recording sale {$saleId} in the clinic system failed: " . $e->getMessage());
        }
    }

    private function isPaused(): bool
    {
        return (int) $this->getSetting('paused_until', '0') > time();
    }

    /**
     * Starts the pause when the clinic system did not answer or is failing,
     * and ends it on the first answer. A refusal (bad key, unknown patient)
     * is an answer: the clinic is up, so there is nothing to wait out.
     */
    private function notePause(?ClinicResponse $response): void
    {
        if ($response === null) {
            return;
        }

        if ($response->status === 0 || $response->status >= 500) {
            $this->setSetting('paused_until', (string) (time() + self::PAUSE_SECONDS));
        } elseif ((string) $this->getSetting('paused_until', '0') !== '0') {
            $this->setSetting('paused_until', '0');
        }
    }

    private function apiUrl(): string
    {
        return (string) $this->getSetting('api_url', '');
    }

    private function apiKey(): string
    {
        return $this->decrypt((string) $this->getSetting('api_key', ''));
    }

    /**
     * @return string|null Null when the value could not be encrypted.
     */
    private function encrypt(string $value): ?string
    {
        try {
            return base64_encode(Services::encrypter()->encrypt($value));
        } catch (Throwable $e) {
            $this->log('critical', 'Could not encrypt the integration key; refusing to store it as plaintext: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * An undecryptable value yields no key at all rather than being sent
     * as-is: a mangled secret must never leave this server.
     */
    private function decrypt(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            $decoded = base64_decode($value, true);

            if ($decoded !== false) {
                return Services::encrypter()->decrypt($decoded);
            }
        } catch (Throwable) {
            // Fall through.
        }

        $this->log('error', 'The stored integration key could not be decrypted; enter it again in the plugin settings');

        return '';
    }
}
