<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Models;

use CodeIgniter\Model;

/**
 * The outbox of sales to be recorded in the clinic system.
 *
 * pending  not yet recorded; will be retried
 * sent     recorded by the clinic
 * failed   refused by the clinic; retrying unchanged would be refused again,
 *          so it waits for a person
 */
class SaleSync extends Model
{
    public const PENDING = 'pending';
    public const SENT    = 'sent';
    public const FAILED  = 'failed';

    /**
     * Retry waits double from one minute up to this many minutes.
     */
    private const MAX_BACKOFF_MINUTES = 60;

    protected $table            = 'fhcp_sale_sync';
    protected $primaryKey       = 'sale_id';
    protected $useAutoIncrement = false;
    protected $returnType       = 'array';
    protected $allowedFields    = [
        'sale_id', 'kind', 'original_sale_id', 'patient_id', 'status', 'attempts',
        'last_error', 'payment_id', 'next_attempt_at', 'created_at', 'updated_at',
    ];

    /**
     * Queues a sale. A sale already queued is left exactly as it is.
     */
    public function enqueue(int $saleId, string $kind, ?int $originalSaleId, string $patientId): bool
    {
        if ($this->entry($saleId) !== null) {
            return false;
        }

        $now = date('Y-m-d H:i:s');

        return (bool) $this->builder()->insert([
            'sale_id'          => $saleId,
            'kind'             => $kind,
            'original_sale_id' => $originalSaleId,
            'patient_id'       => $patientId,
            'status'           => self::PENDING,
            'attempts'         => 0,
            'next_attempt_at'  => $now,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
    }

    public function entry(int $saleId): ?array
    {
        return $this->builder()->where('sale_id', $saleId)->get()->getRowArray();
    }

    /**
     * Pending sales whose retry time has come, oldest first.
     *
     * @return array<int, array>
     */
    public function due(int $limit, ?string $now = null): array
    {
        return $this->builder()
            ->where('status', self::PENDING)
            ->groupStart()
            ->where('next_attempt_at IS NULL')
            ->orWhere('next_attempt_at <=', $now ?? date('Y-m-d H:i:s'))
            ->groupEnd()
            ->orderBy('sale_id', 'asc')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }

    public function markSent(int $saleId, string $paymentId): void
    {
        $this->builder()->where('sale_id', $saleId)->update([
            'status'          => self::SENT,
            'payment_id'      => mb_substr($paymentId, 0, 80),
            'last_error'      => null,
            'next_attempt_at' => null,
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);
        $this->bumpAttempts($saleId);
    }

    public function markFailed(int $saleId, string $error): void
    {
        $this->builder()->where('sale_id', $saleId)->update([
            'status'          => self::FAILED,
            'last_error'      => $error,
            'next_attempt_at' => null,
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);
        $this->bumpAttempts($saleId);
    }

    /**
     * Keeps the sale pending and pushes its next attempt back.
     */
    public function markRetry(int $saleId, string $error): void
    {
        $entry    = $this->entry($saleId);
        $attempts = (int) ($entry['attempts'] ?? 0) + 1;
        $wait     = min(2 ** min($attempts - 1, 10), self::MAX_BACKOFF_MINUTES);

        $this->builder()->where('sale_id', $saleId)->update([
            'status'          => self::PENDING,
            'attempts'        => $attempts,
            'last_error'      => $error,
            'next_attempt_at' => date('Y-m-d H:i:s', time() + $wait * 60),
            'updated_at'      => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Makes every unsent sale due now — for "retry now", after the cause of
     * a failure (a wrong key, a patient that was missing) has been fixed.
     */
    public function requeueUnsent(): int
    {
        $this->builder()
            ->whereIn('status', [self::PENDING, self::FAILED])
            ->update([
                'status'          => self::PENDING,
                'next_attempt_at' => date('Y-m-d H:i:s'),
                'updated_at'      => date('Y-m-d H:i:s'),
            ]);

        return $this->db->affectedRows();
    }

    /**
     * @return array{pending: int, sent: int, failed: int}
     */
    public function counts(): array
    {
        $counts = [self::PENDING => 0, self::SENT => 0, self::FAILED => 0];

        $rows = $this->builder()
            ->select('status, COUNT(*) AS total')
            ->groupBy('status')
            ->get()
            ->getResultArray();

        foreach ($rows as $row) {
            if (isset($counts[$row['status']])) {
                $counts[$row['status']] = (int) $row['total'];
            }
        }

        return $counts;
    }

    /**
     * Unsent sales first (they need attention), then the most recent.
     *
     * @return array<int, array>
     */
    public function recent(int $limit = 50): array
    {
        return $this->builder()
            ->orderBy("CASE WHEN status = 'sent' THEN 1 ELSE 0 END", 'asc', false)
            ->orderBy('sale_id', 'desc')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }

    private function bumpAttempts(int $saleId): void
    {
        $this->builder()->where('sale_id', $saleId)->set('attempts', 'attempts + 1', false)->update();
    }
}
