<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Libraries;

use App\Plugins\FhcpPlugin\Models\PatientLink;
use App\Plugins\FhcpPlugin\Models\SaleSync;
use Config\Database;
use Throwable;

/**
 * Gets completed sales into the clinic system, each exactly once.
 *
 * A sale is first written to the outbox (SaleSync), then sent. Sending can
 * fail or be interrupted at any point; the outbox row is what guarantees the
 * sale is tried again, and the clinic system de-duplicates on the sale number
 * so a retry of something that did arrive is harmless.
 */
class SaleSyncService
{
    private const PLUGIN_ID = 'fhcp';

    private readonly SaleSync $queue;
    private readonly PatientLink $links;

    public function __construct(
        private readonly ClinicClient $client,
        private readonly string $instanceId,
        private readonly string $dueLabel,
        ?SaleSync $queue = null,
        ?PatientLink $links = null,
    ) {
        $this->queue = $queue ?? new SaleSync();
        $this->links = $links ?? new PatientLink();
    }

    /**
     * Queues a just-completed sale if its customer is a clinic patient.
     *
     * @return bool Whether the sale is (now or already) in the outbox.
     */
    public function queueSale(int $saleId, string $kind, ?int $originalSaleId = null): bool
    {
        $sale = $this->saleRow($saleId);

        if ($sale === null || empty($sale['customer_id'])) {
            return false;
        }

        $patientId = $this->links->patientIdFor((int) $sale['customer_id']);

        if ($patientId === null) {
            return false;
        }

        try {
            $this->queue->enqueue($saleId, $kind, $originalSaleId, $patientId);
        } catch (Throwable $e) {
            // Lost a race with another request queueing the same sale.
            if ($this->queue->entry($saleId) === null) {
                throw $e;
            }
        }

        return true;
    }

    /**
     * Tries to deliver one queued sale and records the outcome.
     *
     * @return ClinicResponse|null Null when there was nothing to send.
     */
    public function send(int $saleId): ?ClinicResponse
    {
        $entry = $this->queue->entry($saleId);

        if ($entry === null || $entry['status'] === SaleSync::SENT) {
            return null;
        }

        $sale = $this->saleRow($saleId);

        if ($sale === null) {
            $this->queue->markFailed($saleId, 'The sale no longer exists in the POS');

            return null;
        }

        $payload = SalePayload::build(
            $this->instanceId,
            (string) $entry['patient_id'],
            (string) $entry['kind'],
            $entry['original_sale_id'] === null ? null : (int) $entry['original_sale_id'],
            $sale,
            $this->paymentRows($saleId),
            $this->itemRows($saleId),
            $this->cashierName((int) $sale['employee_id']),
            $this->dueLabel,
        );

        $response = $this->client->recordSale($payload);

        if ($response->ok()) {
            $this->queue->markSent($saleId, (string) ($response->body['paymentId'] ?? ''));
        } elseif ($response->isRetryable()) {
            $this->queue->markRetry($saleId, $response->describe());
        } else {
            $this->queue->markFailed($saleId, $response->describe());
            log_plugin_message('error', "Sale {$saleId} was refused by the clinic system: " . $response->describe(), self::PLUGIN_ID);
        }

        return $response;
    }

    /**
     * Sends queued sales whose retry time has come, oldest first.
     *
     * Stops at the first sale that cannot be delivered for a reason that
     * would stop the rest too (clinic unreachable, key refused), so a sale
     * completion never waits on a queue of timeouts.
     *
     * @return array{sent: int, failed: int, retry: int}
     */
    public function flush(int $limit = 10): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'retry' => 0];

        if (!$this->client->isConfigured()) {
            return $result;
        }

        foreach ($this->queue->due($limit) as $entry) {
            $response = $this->send((int) $entry['sale_id']);

            if ($response === null) {
                $result['failed']++;
            } elseif ($response->ok()) {
                $result['sent']++;
            } elseif ($response->isRetryable()) {
                $result['retry']++;

                break;
            } else {
                $result['failed']++;
            }
        }

        return $result;
    }

    private function saleRow(int $saleId): ?array
    {
        return Database::connect()->table('sales')
            ->select('sale_id, sale_time, customer_id, employee_id, invoice_number')
            ->where('sale_id', $saleId)
            ->get()
            ->getRowArray();
    }

    private function paymentRows(int $saleId): array
    {
        return Database::connect()->table('sales_payments')
            ->select('payment_type, payment_amount, cash_refund, cash_adjustment')
            ->where('sale_id', $saleId)
            ->orderBy('payment_id', 'asc')
            ->get()
            ->getResultArray();
    }

    private function itemRows(int $saleId): array
    {
        return Database::connect()->table('sales_items')
            ->select('items.name, sales_items.quantity_purchased, sales_items.item_unit_price, sales_items.discount, sales_items.discount_type')
            ->join('items', 'items.item_id = sales_items.item_id', 'left')
            ->where('sales_items.sale_id', $saleId)
            ->orderBy('sales_items.line', 'asc')
            ->get()
            ->getResultArray();
    }

    private function cashierName(int $employeeId): string
    {
        $row = Database::connect()->table('people')
            ->select('first_name, last_name')
            ->where('person_id', $employeeId)
            ->get()
            ->getRowArray();

        return $row === null ? '' : trim($row['first_name'] . ' ' . $row['last_name']);
    }
}
