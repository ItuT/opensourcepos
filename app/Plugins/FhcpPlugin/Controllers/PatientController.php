<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Controllers;

use App\Controllers\Secure_Controller;
use App\Libraries\Sale_lib;
use App\Models\Customer;
use App\Plugins\FhcpPlugin\FhcpPlugin;
use App\Plugins\FhcpPlugin\Libraries\ClinicResponse;
use App\Plugins\FhcpPlugin\Models\PatientLink;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Finding a clinic patient at the till and putting them on the current sale.
 *
 * Guarded by the 'sales' permission: anyone who can ring up a sale can say
 * who it is for. What comes back from the clinic system is identity only —
 * ID, name, phone.
 */
class PatientController extends Secure_Controller
{
    use PluginControllerTrait;

    private const MIN_QUERY_LENGTH = 2;

    private readonly FhcpPlugin $plugin;
    private readonly PatientLink $links;

    public function __construct()
    {
        parent::__construct('sales');

        $this->plugin = $this->enabledPlugin();
        $this->links  = new PatientLink();
    }

    public function getSearch(): ResponseInterface
    {
        $query = trim((string) $this->request->getGet('q'));

        if (mb_strlen($query) < self::MIN_QUERY_LENGTH) {
            return $this->response->setJSON(['success' => true, 'items' => []]);
        }

        $response = $this->plugin->client()->searchPatients($query);

        if (!$response->ok()) {
            return $this->response->setJSON([
                'success' => false,
                'items'   => [],
                'message' => $this->failureMessage($response),
            ]);
        }

        $items = [];

        foreach ($response->body['items'] ?? [] as $patient) {
            if (!is_array($patient) || empty($patient['patientId'])) {
                continue;
            }

            $items[] = [
                'patient_id' => (string) $patient['patientId'],
                'name'       => (string) ($patient['fullName'] ?? ''),
                'phone'      => (string) ($patient['phone'] ?? ''),
            ];
        }

        return $this->response->setJSON(['success' => true, 'items' => $items]);
    }

    /**
     * Puts a clinic patient on the current sale, creating the matching POS
     * customer the first time.
     *
     * Only the patient ID is taken from the browser. The name and phone are
     * fetched from the clinic system, so a customer can never be linked to a
     * patient that does not exist or be given details the clinic does not hold.
     */
    public function postSelect(): ResponseInterface
    {
        $patientId = trim((string) $this->request->getPost('patient_id'));

        if (preg_match('/\A[A-Za-z0-9~_-]{1,40}\z/', $patientId) !== 1) {
            return $this->fail(lang('FhcpPlugin.patient_not_found'));
        }

        $response = $this->plugin->client()->getPatient($patientId);

        if (!$response->ok() || empty($response->body['patientId'])) {
            return $this->fail($this->failureMessage($response));
        }

        $patient = $response->body;

        // The clinic's own ID, not the one typed: same patient, one spelling.
        $patientId  = (string) $patient['patientId'];
        $customerId = $this->saveCustomer($patientId, $patient);

        if ($customerId === null) {
            return $this->fail(lang('FhcpPlugin.customer_not_saved'));
        }

        $this->putOnSale($customerId);

        return $this->response->setJSON([
            'success'     => true,
            'customer_id' => $customerId,
            'message'     => lang('FhcpPlugin.patient_selected', [(string) ($patient['fullName'] ?? $patientId)]),
        ]);
    }

    private function saveCustomer(string $patientId, array $patient): ?int
    {
        $customers = model(Customer::class);

        $firstName = trim((string) ($patient['firstName'] ?? ''));
        $lastName  = trim((string) ($patient['lastName'] ?? ''));
        $fullName  = trim((string) ($patient['fullName'] ?? "{$firstName} {$lastName}"));

        $customerId = $this->links->personIdFor($patientId);

        if ($customerId !== null && !$this->isLiveCustomer($customers, $customerId)) {
            $this->links->unlink($customerId);
            $customerId = null;
        }

        if ($customerId !== null) {
            // The clinic system is where a patient's name and number are
            // kept; refresh the copy here. Everything else on the customer
            // (discounts, address, notes) is the POS's own and is left alone.
            $personData = [
                'first_name'   => $firstName,
                'last_name'    => $lastName,
                'phone_number' => (string) ($patient['phone'] ?? ''),
            ];
            db_connect()->table('people')->where('person_id', $customerId)->update($personData);
            $this->links->link($customerId, $patientId, $fullName);

            return $customerId;
        }

        $personData = [
            'first_name'   => $firstName,
            'last_name'    => $lastName,
            'gender'       => null,
            'email'        => '',
            'phone_number' => (string) ($patient['phone'] ?? ''),
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => lang('FhcpPlugin.customer_comment', [$patientId]),
        ];
        $customerData = [
            'consent'           => 0,
            'account_number'    => null,
            'tax_id'            => '',
            'company_name'      => null,
            'discount'          => 0.00,
            'discount_type'     => PERCENT,
            'package_id'        => null,
            'taxable'           => 1,
            'date'              => date('Y-m-d H:i:s'),
            'employee_id'       => (int) $this->session->get('person_id'),
            'sales_tax_code_id' => null,
        ];

        if (!$customers->saveCustomer($personData, $customerData)) {
            return null;
        }

        $customerId = (int) $customerData['person_id'];
        $this->links->link($customerId, $patientId, $fullName);
        triggerPluginEvent('customer_saved', [$customerId], []);

        return $customerId;
    }

    private function isLiveCustomer(Customer $customers, int $customerId): bool
    {
        if (!$customers->exists($customerId)) {
            return false;
        }

        return (int) ($customers->getInfo($customerId)->deleted ?? 0) === 0;
    }

    /**
     * Same effect as choosing the customer in the register
     * (Sales::postSelectCustomer).
     */
    private function putOnSale(int $customerId): void
    {
        $saleLib = new Sale_lib();
        $saleLib->set_customer($customerId);

        $info = model(Customer::class)->getInfo($customerId);

        if ((string) $info->discount !== '') {
            $saleLib->apply_customer_discount((string) $info->discount, (int) $info->discount_type);
        }
    }

    private function failureMessage(ClinicResponse $response): string
    {
        if (!$this->plugin->client()->isConfigured()) {
            return lang('FhcpPlugin.not_configured');
        }

        if ($response->status === 404) {
            return lang('FhcpPlugin.patient_not_found');
        }

        if ($response->isAuthFailure()) {
            return lang('FhcpPlugin.key_refused');
        }

        return lang('FhcpPlugin.clinic_unreachable');
    }

    private function fail(string $message): ResponseInterface
    {
        return $this->response->setJSON(['success' => false, 'message' => $message]);
    }
}
