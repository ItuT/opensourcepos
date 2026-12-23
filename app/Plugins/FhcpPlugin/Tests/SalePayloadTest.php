<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Tests;

use App\Plugins\FhcpPlugin\Libraries\SalePayload;
use Tests\Support\PluginTestCase;

/**
 * What the clinic system is told about a sale: above all the amount, which
 * ends up in a patient's payment history and the clinic's income figures.
 *
 * @internal
 */
final class SalePayloadTest extends PluginTestCase
{
    private const SALE = ['sale_id' => 101, 'sale_time' => '2026-12-23 10:15:00', 'invoice_number' => null];

    private function build(array $payments, array $items = [], string $kind = SalePayload::KIND_SALE, ?int $original = null, array $sale = self::SALE): array
    {
        return SalePayload::build('a1b2c3', '12345', $kind, $original, $sale, $payments, $items, ' Lineo M ', 'Due');
    }

    private function payment(string $type, float $amount, float $refund = 0, int $adjustment = 0): array
    {
        return ['payment_type' => $type, 'payment_amount' => $amount, 'cash_refund' => $refund, 'cash_adjustment' => $adjustment];
    }

    public function testSimpleCashSale(): void
    {
        $payload = $this->build(
            [$this->payment('Cash', 150.00)],
            [['name' => 'Paracetamol 500mg', 'quantity_purchased' => '2.000', 'item_unit_price' => '75.00', 'discount' => '0.00', 'discount_type' => PERCENT]],
        );

        $this->assertSame([
            'posInstanceId'  => 'a1b2c3',
            'saleId'         => 101,
            'type'           => 'sale',
            'patientId'      => '12345',
            'saleDate'       => '2026-12-23',
            'amount'         => '150.00',
            'receiptNumber'  => 'POS 101',
            'paymentMethods' => ['Cash'],
            'items'          => [['name' => 'Paracetamol 500mg', 'quantity' => 2.0, 'total' => 150.0]],
            'cashier'        => 'Lineo M',
        ], $payload);
    }

    public function testChangeGivenIsNotCountedAsReceived(): void
    {
        $payload = $this->build([$this->payment('Cash', 200.00, 50.00)]);

        $this->assertSame('150.00', $payload['amount']);
        $this->assertArrayNotHasKey('total', $payload);
    }

    public function testSplitTenderAddsUpAndListsEachMethodOnce(): void
    {
        $payload = $this->build([
            $this->payment('Cash', 100.00),
            $this->payment('Debit Card', 49.90),
            $this->payment('Cash', 0.10),
        ]);

        $this->assertSame('150.00', $payload['amount']);
        $this->assertSame(['Cash', 'Debit Card'], $payload['paymentMethods']);
    }

    public function testAmountLeftOnAccountIsNotReceivedButIsInTheTotal(): void
    {
        $payload = $this->build([$this->payment('Cash', 100.00), $this->payment('Due', 50.00)]);

        $this->assertSame('100.00', $payload['amount']);
        $this->assertSame('150.00', $payload['total']);
        $this->assertSame(['Cash'], $payload['paymentMethods']);
    }

    public function testSaleEntirelyOnAccountReceivesNothing(): void
    {
        $payload = $this->build([$this->payment('Due', 150.00)]);

        $this->assertSame('sale', $payload['type']);
        $this->assertSame('0.00', $payload['amount']);
        $this->assertSame('150.00', $payload['total']);
        $this->assertSame([], $payload['paymentMethods']);
    }

    public function testDueLabelIsMatchedWhateverItsCase(): void
    {
        $payload = $this->build([$this->payment('due', 150.00)]);

        $this->assertSame('0.00', $payload['amount']);
    }

    public function testCashRoundingLineIsNotATender(): void
    {
        // 99.98 rounded up to 100.00 at the till: the cash row holds the 100.00
        // actually handed over, the adjustment row the 0.02 difference.
        $payload = $this->build([
            $this->payment('Cash', 100.00),
            $this->payment('Cash Adjustment', 0.02, 0, 1),
        ]);

        $this->assertSame('100.00', $payload['amount']);
        $this->assertSame(['Cash'], $payload['paymentMethods']);
    }

    public function testAmountsThatFloatsGetWrongAreExact(): void
    {
        $payload = $this->build([
            $this->payment('Cash', 0.10),
            $this->payment('Debit Card', 0.20),
            $this->payment('Check', 150.10),
        ]);

        $this->assertSame('150.40', $payload['amount']);
    }

    public function testRefundIsANegativeReturn(): void
    {
        $payload = $this->build(
            [$this->payment('Cash', -50.00)],
            [['name' => 'Paracetamol 500mg', 'quantity_purchased' => '-2.000', 'item_unit_price' => '25.00', 'discount' => '0.00', 'discount_type' => PERCENT]],
            SalePayload::KIND_RETURN,
            77,
        );

        $this->assertSame('return', $payload['type']);
        $this->assertSame('-50.00', $payload['amount']);
        $this->assertSame(77, $payload['originalSaleId']);
        $this->assertSame([['name' => 'Paracetamol 500mg', 'quantity' => -2.0, 'total' => -50.0]], $payload['items']);
    }

    public function testSmallNegativeAmountKeepsItsSign(): void
    {
        $payload = $this->build([$this->payment('Cash', -0.05)], [], SalePayload::KIND_RETURN);

        $this->assertSame('-0.05', $payload['amount']);
        $this->assertSame('return', $payload['type']);
    }

    public function testExchangeRungUpAsAReturnWhereTheCustomerPaysIsASale(): void
    {
        // The clinic system refuses a "return" with a positive amount, so
        // the type must follow the money.
        $payload = $this->build([$this->payment('Cash', 20.00)], [], SalePayload::KIND_RETURN, 77);

        $this->assertSame('sale', $payload['type']);
        $this->assertSame('20.00', $payload['amount']);
    }

    public function testEvenExchangeInReturnModeStaysAReturn(): void
    {
        $payload = $this->build([], [], SalePayload::KIND_RETURN);

        $this->assertSame('return', $payload['type']);
        $this->assertSame('0.00', $payload['amount']);
    }

    public function testReturnNotMadeAgainstASaleHasNoOriginal(): void
    {
        $payload = $this->build([$this->payment('Cash', -10.00)], [], SalePayload::KIND_RETURN, 0);

        $this->assertArrayNotHasKey('originalSaleId', $payload);
    }

    public function testInvoiceNumberIsUsedAsTheReceiptNumberWhenThereIsOne(): void
    {
        $payload = $this->build([], [], sale: ['sale_id' => 101, 'sale_time' => '2026-12-23 10:15:00', 'invoice_number' => ' INV-2026-0042 ']);

        $this->assertSame('INV-2026-0042', $payload['receiptNumber']);
    }

    public function testLineTotalsApplyPercentAndFixedDiscounts(): void
    {
        $payload = $this->build([], [
            ['name' => 'Ten percent off', 'quantity_purchased' => '3.000', 'item_unit_price' => '10.00', 'discount' => '10.00', 'discount_type' => PERCENT],
            ['name' => 'Two off each', 'quantity_purchased' => '3.000', 'item_unit_price' => '10.00', 'discount' => '2.00', 'discount_type' => FIXED],
            ['name' => null, 'quantity_purchased' => '1.000', 'item_unit_price' => '5.00', 'discount' => '0.00', 'discount_type' => PERCENT],
        ]);

        $this->assertSame([
            ['name' => 'Ten percent off', 'quantity' => 3.0, 'total' => 27.0],
            ['name' => 'Two off each', 'quantity' => 3.0, 'total' => 24.0],
            ['name' => 'Item', 'quantity' => 1.0, 'total' => 5.0],
        ], $payload['items']);
    }

    public function testVeryLongSalesAreCappedAtWhatTheClinicAccepts(): void
    {
        $rows = array_fill(0, 250, ['name' => 'Item', 'quantity_purchased' => '1', 'item_unit_price' => '1', 'discount' => '0', 'discount_type' => PERCENT]);

        $this->assertCount(200, $this->build([], $rows)['items']);
    }
}
