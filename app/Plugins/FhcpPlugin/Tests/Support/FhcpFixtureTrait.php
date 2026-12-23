<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Tests\Support;

use App\Libraries\Plugins\PluginLogger;
use App\Models\PluginConfig;
use App\Plugins\FhcpPlugin\Migrations\CreateFhcpTables;
use ArrayObject;
use CodeIgniter\Config\Factories;
use CodeIgniter\Events\Events;
use CodeIgniter\HTTP\CURLRequest;
use CodeIgniter\HTTP\Response;
use CodeIgniter\HTTP\ResponseInterface;
use Config\App;
use Config\Database;
use Config\Services;
use RuntimeException;
use Throwable;

trait FhcpFixtureTrait
{
    protected function setUpFhcp(): void
    {
        Events::removeAllListeners();
        Services::injectMock('pluginLogger', $this->createStub(PluginLogger::class));

        $this->createFhcpTables();
        $this->cleanFhcpState();
    }

    protected function tearDownFhcp(): void
    {
        $this->cleanFhcpState();

        Events::removeAllListeners();
        Factories::reset('config');
        Services::resetSingle('curlrequest');
        Services::resetSingle('pluginLogger');
        Services::resetSingle('pluginManager');
    }

    protected function createFhcpTables(): void
    {
        if (!class_exists(CreateFhcpTables::class, false)) {
            require_once dirname(__DIR__, 2) . '/Migrations/20261223120000_CreateFhcpTables.php';
        }

        (new CreateFhcpTables(Database::connect(), Database::forge()))->up();
    }

    protected function cleanFhcpState(): void
    {
        $db = Database::connect();

        foreach (['fhcp_sale_sync', 'fhcp_patient_links'] as $table) {
            if ($db->tableExists($table)) {
                $db->table($table)->emptyTable();
            }
        }

        $db->table('plugin_config')->where('plugin_id', 'fhcp')->delete();
        $db->table('plugin_migrations')->where('plugin_id', 'fhcp')->delete();
        $db->table('permissions')->where('module_id', 'fhcp')->delete();
        $db->table('modules')->where('module_id', 'fhcp')->delete();
    }

    protected function enableFhcp(): void
    {
        (new PluginConfig())->setValue('fhcp', 'enabled', '1', true);
    }

    /**
     * @param list<array{0: int, 1: array|string}|Throwable> $responses [status, body] returned (or exception
     *                                                                  thrown) by consecutive requests
     *
     * @return ArrayObject<int, array{method: string, url: string, options: array}> every request made
     */
    protected function injectCurl(array $responses): ArrayObject
    {
        $calls = new ArrayObject();

        $curl = $this->createMock(CURLRequest::class);
        $curl->method('request')->willReturnCallback(
            static function (string $method, string $url, array $options = []) use (&$responses, $calls): ResponseInterface {
                $calls->append(['method' => $method, 'url' => $url, 'options' => $options]);

                $next = array_shift($responses);

                if ($next instanceof Throwable) {
                    throw $next;
                }

                if ($next === null) {
                    throw new RuntimeException('Unexpected request to ' . $url);
                }

                [$status, $body] = $next;

                return (new Response(config(App::class)))
                    ->setStatusCode($status)
                    ->setBody(is_array($body) ? (string) json_encode($body) : $body);
            },
        );

        Services::injectMock('curlrequest', $curl);

        return $calls;
    }

    /**
     * A POS customer, optionally linked to a clinic patient.
     */
    protected function createCustomer(?string $patientId = null, string $first = 'Thabo', string $last = 'Mokoena'): int
    {
        $db = Database::connect();

        $db->table('people')->insert([
            'first_name'   => $first,
            'last_name'    => $last,
            'phone_number' => '5000 8052',
            'email'        => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ]);
        $personId = (int) $db->insertID();

        $db->table('customers')->insert([
            'person_id' => $personId,
            'taxable'   => 1,
            'discount'  => 0,
            'deleted'   => 0,
        ]);

        if ($patientId !== null) {
            $db->table('fhcp_patient_links')->insert([
                'person_id'    => $personId,
                'patient_id'   => $patientId,
                'patient_name' => trim("{$first} {$last}"),
                'linked_at'    => date('Y-m-d H:i:s'),
            ]);
        }

        return $personId;
    }

    /**
     * A completed sale of one item, paid in full with one tender.
     *
     * @param array<int, array{0: string, 1: float, 2?: float, 3?: int}> $payments [type, amount, cash refund, cash adjustment]
     */
    protected function createPaidSale(
        int $employeeId,
        ?int $customerId,
        array $payments = [['Cash', 150.00]],
        float $quantity = 2,
        float $unitPrice = 75.00,
        string $itemName = 'Paracetamol 500mg',
        string $saleTime = '2026-12-23 10:15:00',
    ): int {
        $db     = Database::connect();
        $unique = uniqid();

        $db->table('items')->insert([
            'name'        => $itemName,
            'category'    => 'Pharmacy',
            'description' => '',
            'cost_price'  => 1,
            'unit_price'  => $unitPrice,
            'item_number' => "FHCP-{$unique}",
        ]);
        $itemId = (int) $db->insertID();

        $db->table('sales')->insert([
            'sale_time'      => $saleTime,
            'customer_id'    => $customerId,
            'employee_id'    => $employeeId,
            'comment'        => '',
            'invoice_number' => null,
        ]);
        $saleId = (int) $db->insertID();

        $db->table('sales_items')->insert([
            'sale_id'            => $saleId,
            'item_id'            => $itemId,
            'line'               => 1,
            'quantity_purchased' => $quantity,
            'item_cost_price'    => 1,
            'item_unit_price'    => $unitPrice,
            'item_location'      => 1,
        ]);

        foreach ($payments as $payment) {
            $db->table('sales_payments')->insert([
                'sale_id'         => $saleId,
                'payment_type'    => $payment[0],
                'payment_amount'  => $payment[1],
                'cash_refund'     => $payment[2] ?? 0,
                'cash_adjustment' => $payment[3] ?? 0,
                'employee_id'     => $employeeId,
                'payment_time'    => $saleTime,
                'reference_code'  => '',
            ]);
        }

        return $saleId;
    }

    protected function syncEntry(int $saleId): ?array
    {
        return Database::connect()->table('fhcp_sale_sync')->where('sale_id', $saleId)->get()->getRowArray();
    }

    /**
     * The JSON body of a recorded request.
     */
    protected function sentBody(array $call): array
    {
        return json_decode((string) ($call['options']['body'] ?? ''), true) ?? [];
    }
}
