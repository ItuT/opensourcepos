<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Libraries;

/**
 * Turns the rows of one completed sale into the body the clinic system's
 * POST /integrations/pos/sales expects.
 *
 * Pure: it is handed the rows and reads nothing itself, so what the clinic is
 * told about a sale can be checked without a database.
 *
 * Money is carried in integer cents and sent as a decimal string, never as a
 * float, so M150.10 arrives as "150.10" and not 150.09999.
 */
final class SalePayload
{
    public const KIND_SALE   = 'sale';
    public const KIND_RETURN = 'return';
    private const MAX_ITEMS  = 200;

    /**
     * @param array  $sale     sale_id, sale_time, invoice_number
     * @param array  $payments Rows of sales_payments: payment_type, payment_amount, cash_refund, cash_adjustment
     * @param array  $items    Rows of sales_items joined to items: name, quantity_purchased, item_unit_price, discount, discount_type
     * @param string $dueLabel This installation's name for the "Due" (on account) tender
     */
    public static function build(
        string $instanceId,
        string $patientId,
        string $kind,
        ?int $originalSaleId,
        array $sale,
        array $payments,
        array $items,
        string $cashier,
        string $dueLabel,
    ): array {
        $received  = 0;
        $onAccount = 0;
        $methods   = [];

        foreach ($payments as $payment) {
            $net = self::cents($payment['payment_amount'] ?? 0) - self::cents($payment['cash_refund'] ?? 0);

            // A rounding line (cash rounded to the nearest coin) is not a
            // tender: the cash row beside it already holds what was paid.
            if ((int) ($payment['cash_adjustment'] ?? 0) === 1) {
                continue;
            }

            $type = trim((string) ($payment['payment_type'] ?? ''));

            if ($dueLabel !== '' && strcasecmp($type, $dueLabel) === 0) {
                $onAccount += $net;

                continue;
            }

            $received += $net;

            if ($type !== '' && !in_array($type, $methods, true)) {
                $methods[] = $type;
            }
        }

        // Decided by the money, not the register mode: an exchange rung up
        // in return mode where the customer still pays is a sale.
        $type = ($received < 0 || ($received === 0 && $kind === self::KIND_RETURN))
            ? self::KIND_RETURN
            : self::KIND_SALE;

        $saleId        = (int) $sale['sale_id'];
        $invoiceNumber = trim((string) ($sale['invoice_number'] ?? ''));

        $payload = [
            'posInstanceId'  => $instanceId,
            'saleId'         => $saleId,
            'type'           => $type,
            'patientId'      => $patientId,
            'saleDate'       => substr((string) $sale['sale_time'], 0, 10),
            'amount'         => self::money($received),
            'receiptNumber'  => mb_substr($invoiceNumber !== '' ? $invoiceNumber : 'POS ' . $saleId, 0, 60),
            'paymentMethods' => array_slice(array_map(static fn (string $m): string => mb_substr($m, 0, 60), $methods), 0, 10),
            'items'          => self::items($items),
            'cashier'        => mb_substr(trim($cashier), 0, 120),
        ];

        if ($onAccount !== 0) {
            $payload['total'] = self::money($received + $onAccount);
        }

        if ($originalSaleId !== null && $originalSaleId > 0) {
            $payload['originalSaleId'] = $originalSaleId;
        }

        return $payload;
    }

    private static function items(array $rows): array
    {
        $items = [];

        foreach (array_slice($rows, 0, self::MAX_ITEMS) as $row) {
            $name = trim((string) ($row['name'] ?? ''));

            if ($name === '') {
                $name = 'Item';
            }

            $quantity = (float) ($row['quantity_purchased'] ?? 0);
            $price    = (float) ($row['item_unit_price'] ?? 0);
            $discount = (float) ($row['discount'] ?? 0);

            // Same arithmetic as Sale::getInfo().
            $total = (int) ($row['discount_type'] ?? PERCENT) === PERCENT
                ? $quantity * $price - round($quantity * $price * $discount / 100, 2)
                : $quantity * ($price - $discount);

            $items[] = [
                'name'     => mb_substr($name, 0, 200),
                'quantity' => $quantity,
                'total'    => round($total, 2),
            ];
        }

        return $items;
    }

    private static function cents(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private static function money(int $cents): string
    {
        $sign  = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return sprintf('%s%d.%02d', $sign, intdiv($cents, 100), $cents % 100);
    }
}
