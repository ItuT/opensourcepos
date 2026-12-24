<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Tests;

use App\Plugins\PosImportPlugin\Libraries\CsvTable;
use App\Plugins\PosImportPlugin\Libraries\ImportException;
use App\Plugins\PosImportPlugin\Libraries\ImportResult;
use App\Plugins\PosImportPlugin\Libraries\TableImporter;
use App\Plugins\PosImportPlugin\Tests\Support\PosImportFixtureTrait;
use CodeIgniter\Test\DatabaseTestTrait;
use Config\Database;
use Tests\Support\DatabaseBootstrapTrait;
use Tests\Support\EmployeeFixtureTrait;
use Tests\Support\PluginTestCase;

/**
 * What importing each kind of exported list does to the POS's own tables.
 *
 * @internal
 */
final class TableImporterTest extends PluginTestCase
{
    use DatabaseTestTrait;
    use DatabaseBootstrapTrait;
    use PosImportFixtureTrait;
    use EmployeeFixtureTrait;

    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $seedOnce    = true;
    protected $refresh     = false;
    protected $namespace   = 'App';
    private TableImporter $importer;
    private int $employeeId;
    private int $locationId;

    /**
     * Makes barcodes and company names unique to one test, since rows made
     * by earlier tests stay in the test database.
     */
    private string $tag;

    protected function setUp(): void
    {
        $this->resetDatabaseOnce();

        parent::setUp();

        $this->setUpPosImport();
        $this->importer   = new TableImporter();
        $this->employeeId = $this->createEmployee(first_name: 'Import', last_name: 'Tester');
        $this->locationId = (int) Database::connect()->table('stock_locations')->where('deleted', 0)->get()->getRow()->location_id;
        $this->tag        = strtoupper(substr(uniqid(), -8));
    }

    protected function tearDown(): void
    {
        $this->tearDownPosImport();

        parent::tearDown();
    }

    private function import(string $kind, string $csv, ?int $locationId = null): ImportResult
    {
        return $this->importer->import($kind, CsvTable::fromString($csv), $this->employeeId, $locationId ?? $this->locationId);
    }

    private function tagged(string $fixture): string
    {
        return str_replace(['PIMP-', 'Example Pharma', 'Sample Courier'], [$this->tag . '-', 'Pharma ' . $this->tag, 'Courier ' . $this->tag], $this->fixture($fixture));
    }

    private function localId(string $kind, string $sourceId): int
    {
        $row = Database::connect()->table('posimport_links')->where(['kind' => $kind, 'source_id' => $sourceId])->get()->getRowArray();
        $this->assertNotNull($row, "nothing imported for {$kind} {$sourceId}");

        return (int) $row['local_id'];
    }

    private function customer(string $sourceId): array
    {
        return Database::connect()->table('people')
            ->join('customers', 'customers.person_id = people.person_id')
            ->where('people.person_id', $this->localId('customers', $sourceId))
            ->get()
            ->getRowArray();
    }

    private function item(string $sourceId): array
    {
        return Database::connect()->table('items')->where('item_id', $this->localId('items', $sourceId))->get()->getRowArray();
    }

    private function stock(int $itemId): float
    {
        $row = Database::connect()->table('item_quantities')->where(['item_id' => $itemId, 'location_id' => $this->locationId])->get()->getRowArray();

        return (float) $row['quantity'];
    }

    private function rowCount(string $table): int
    {
        return Database::connect()->table($table)->countAllResults();
    }

    // ── Customers ────────────────────────────────────────────────────────

    public function testCustomersExportIsImportedAsItIs(): void
    {
        $before = $this->rowCount('customers');

        $result = $this->import(TableImporter::CUSTOMERS, $this->fixture('customers_export.csv'));

        $this->assertSame([6, 0, [], []], [$result->created, $result->updated, $result->skipped, $result->warnings]);
        $this->assertSame($before + 6, $this->rowCount('customers'));

        $customer = $this->customer('33');
        $this->assertSame('Security', $customer['first_name']);
        $this->assertSame('Guard Example', $customer['last_name']);
        $this->assertSame('50001234', $customer['phone_number']);
        $this->assertSame('', $customer['email']);
        $this->assertSame('1', (string) $customer['consent']);
        $this->assertSame('0', (string) $customer['deleted']);
        $this->assertSame((string) $this->employeeId, (string) $customer['employee_id']);
    }

    public function testImportingTheSameListAgainAddsNobody(): void
    {
        $this->import(TableImporter::CUSTOMERS, $this->fixture('customers_export.csv'));
        $before = $this->rowCount('customers');
        $people = $this->rowCount('people');

        $result = $this->import(TableImporter::CUSTOMERS, $this->fixture('customers_export.csv'));

        $this->assertSame([0, 6], [$result->created, $result->updated]);
        $this->assertSame($before, $this->rowCount('customers'));
        $this->assertSame($people, $this->rowCount('people'));
    }

    public function testALaterExportUpdatesTheSamePersonAndKeepsWhatItDoesNotMention(): void
    {
        $this->import(TableImporter::CUSTOMERS, "ID,Last Name,First Name,Email,Phone Number\n77,Old,Name,old@example.test,111\n");
        $personId = $this->localId('customers', '77');
        Database::connect()->table('people')->where('person_id', $personId)->update(['address_1' => 'Kept Street 1']);

        // Renamed in the other POS; phone and email cells now blank.
        $result = $this->import(TableImporter::CUSTOMERS, "ID,Last Name,First Name,Email,Phone Number\n77,New,Name,,\n");

        $this->assertSame(1, $result->updated);
        $customer = $this->customer('77');
        $this->assertSame($personId, (int) $customer['person_id']);
        $this->assertSame('New', $customer['last_name']);
        $this->assertSame('111', $customer['phone_number']);
        $this->assertSame('old@example.test', $customer['email']);
        $this->assertSame('Kept Street 1', $customer['address_1']);
    }

    public function testRowsThatCannotBeCustomersAreReportedByLine(): void
    {
        $csv = "ID,Last Name,First Name,Email\n"
            . ",No,Id,\n"
            . "81,,,\n"
            . "82,Bad,Email,not-an-email\n"
            . "83,Good,Row,Good@Example.Test\n";

        $result = $this->import(TableImporter::CUSTOMERS, $csv);

        $this->assertSame(2, $result->created);
        $this->assertSame([2, 3], array_column($result->skipped, 'line'));
        $this->assertSame([4], array_column($result->warnings, 'line'));
        $this->assertSame('', $this->customer('82')['email']);
        $this->assertSame('good@example.test', $this->customer('83')['email']);
    }

    public function testACustomerPurgedHereIsMadeAgain(): void
    {
        $this->import(TableImporter::CUSTOMERS, "ID,Last Name,First Name\n90,Gone,Soon\n");
        $first = $this->localId('customers', '90');
        Database::connect()->table('customers')->where('person_id', $first)->delete();

        $result = $this->import(TableImporter::CUSTOMERS, "ID,Last Name,First Name\n90,Gone,Soon\n");

        $this->assertSame(1, $result->created);
        $this->assertNotSame($first, $this->localId('customers', '90'));
    }

    // ── The wrong file ───────────────────────────────────────────────────

    public function testAnItemsFileIsNotAcceptedAsCustomers(): void
    {
        $before = $this->rowCount('people');

        try {
            $this->import(TableImporter::CUSTOMERS, $this->tagged('items_export.csv'));
            $this->fail('An items file was imported as customers');
        } catch (ImportException $e) {
            $this->assertSame('PosImportPlugin.error_missing_column', $e->languageKey);
        }

        $this->assertSame($before, $this->rowCount('people'));
    }

    public function testASuppliersFileIsNotAcceptedAsCustomers(): void
    {
        try {
            $this->import(TableImporter::CUSTOMERS, $this->tagged('suppliers_export.csv'));
            $this->fail('A suppliers file was imported as customers');
        } catch (ImportException $e) {
            $this->assertSame('PosImportPlugin.error_wrong_kind', $e->languageKey);
        }
    }

    public function testACustomersFileIsNotAcceptedAsItems(): void
    {
        $this->expectException(ImportException::class);
        $this->import(TableImporter::ITEMS, $this->fixture('customers_export.csv'));
    }

    public function testAnUnknownListTypeIsRefused(): void
    {
        $this->expectException(ImportException::class);
        $this->import('employees', $this->fixture('customers_export.csv'));
    }

    // ── Suppliers ────────────────────────────────────────────────────────

    public function testSuppliersExportIsImported(): void
    {
        $result = $this->import(TableImporter::SUPPLIERS, $this->tagged('suppliers_export.csv'));

        $this->assertSame([2, 0, []], [$result->created, $result->updated, $result->skipped]);

        $db    = Database::connect();
        $goods = $db->table('suppliers')->join('people', 'people.person_id = suppliers.person_id')->where('suppliers.person_id', $this->localId('suppliers', '2'))->get()->getRowArray();
        $cost  = $db->table('suppliers')->where('person_id', $this->localId('suppliers', '3'))->get()->getRowArray();

        $this->assertSame('Pharma ' . $this->tag, $goods['company_name']);
        $this->assertSame('Lineo', $goods['first_name']);
        $this->assertSame('lineo@example.test', $goods['email']);
        $this->assertSame((string) GOODS_SUPPLIER, (string) $goods['category']);
        $this->assertSame('Dispatch', $cost['agency_name']);
        $this->assertSame((string) COST_SUPPLIER, (string) $cost['category']);
    }

    public function testSuppliersImportedAgainAreUpdatedNotDuplicated(): void
    {
        $this->import(TableImporter::SUPPLIERS, $this->tagged('suppliers_export.csv'));
        $before = $this->rowCount('suppliers');

        $result = $this->import(TableImporter::SUPPLIERS, str_replace('Dispatch', 'Front desk', $this->tagged('suppliers_export.csv')));

        $this->assertSame([0, 2], [$result->created, $result->updated]);
        $this->assertSame($before, $this->rowCount('suppliers'));
        $cost = Database::connect()->table('suppliers')->where('person_id', $this->localId('suppliers', '3'))->get()->getRowArray();
        $this->assertSame('Front desk', $cost['agency_name']);
    }

    public function testASupplierWithNoCompanyNameIsSkipped(): void
    {
        $result = $this->import(TableImporter::SUPPLIERS, "ID,Company Name\n4,\n");

        $this->assertSame(0, $result->created);
        $this->assertSame([2], array_column($result->skipped, 'line'));
    }

    // ── Items ────────────────────────────────────────────────────────────

    public function testItemsExportBringsPricesStockAndTax(): void
    {
        $this->import(TableImporter::SUPPLIERS, $this->tagged('suppliers_export.csv'));

        $result = $this->import(TableImporter::ITEMS, $this->tagged('items_export.csv'));

        $this->assertSame([3, 0, []], [$result->created, $result->updated, $result->skipped]);

        $medicine = $this->item('1');
        $this->assertSame('Paracetamol 500mg', $medicine['name']);
        $this->assertSame($this->tag . '-0001', $medicine['item_number']);
        $this->assertSame('Medicine', $medicine['category']);
        $this->assertSame('12.50', $medicine['cost_price']);
        $this->assertSame('20.00', $medicine['unit_price']);
        $this->assertSame($this->localId('suppliers', '2'), (int) $medicine['supplier_id']);
        $this->assertSame('0', (string) $medicine['deleted']);
        $this->assertEqualsWithDelta(140.0, $this->stock((int) $medicine['item_id']), 0.0001);

        $tax = Database::connect()->table('items_taxes')->where('item_id', $medicine['item_id'])->get()->getResultArray();
        $this->assertCount(1, $tax);
        $this->assertEqualsWithDelta(15.0, (float) $tax[0]['percent'], 0.0001);

        // "R 1 250,00" with a no-break space, no barcode, tax cell "-".
        $fee = $this->item('2');
        $this->assertSame('1250.00', $fee['unit_price']);
        $this->assertNull($fee['item_number']);
        $this->assertSame(0, Database::connect()->table('items_taxes')->where('item_id', $fee['item_id'])->countAllResults());

        // "12,5" in a file whose prices use a decimal comma.
        $this->assertEqualsWithDelta(12.5, $this->stock((int) $this->item('3')['item_id']), 0.0001);
    }

    public function testAnItemWhoseSupplierIsNotHereIsImportedWithANote(): void
    {
        $result = $this->import(TableImporter::ITEMS, $this->tagged('items_export.csv'));

        $this->assertSame(3, $result->created);
        // Lines 2 and 4 name suppliers that were never imported.
        $this->assertSame([2, 4], array_column($result->warnings, 'line'));
        $this->assertNull($this->item('1')['supplier_id']);
    }

    public function testStockChangesAreWrittenToTheItemsStockHistory(): void
    {
        $this->import(TableImporter::ITEMS, $this->tagged('items_export.csv'));
        $itemId  = (int) $this->item('1')['item_id'];
        $history = static fn (): array => Database::connect()->table('inventory')->where('trans_items', $itemId)->orderBy('trans_id', 'ASC')->get()->getResultArray();

        $this->assertCount(1, $history());
        $this->assertEqualsWithDelta(140.0, (float) $history()[0]['trans_inventory'], 0.0001);
        $this->assertSame((string) $this->employeeId, (string) $history()[0]['trans_user']);

        // Same list again: nothing moved, so nothing is added to the history.
        $this->import(TableImporter::ITEMS, $this->tagged('items_export.csv'));
        $this->assertCount(1, $history());

        // A later export after 15 were sold in the other POS.
        $result = $this->import(TableImporter::ITEMS, str_replace(',140,', ',125,', $this->tagged('items_export.csv')));

        $this->assertSame([0, 3], [$result->created, $result->updated]);
        $this->assertEqualsWithDelta(125.0, $this->stock($itemId), 0.0001);
        $this->assertCount(2, $history());
        $this->assertEqualsWithDelta(-15.0, (float) $history()[1]['trans_inventory'], 0.0001);
    }

    public function testALaterExportUpdatesPricesAndLeavesOtherItemFieldsAlone(): void
    {
        $this->import(TableImporter::ITEMS, $this->tagged('items_export.csv'));
        $itemId = (int) $this->item('1')['item_id'];
        $before = $this->rowCount('items');
        Database::connect()->table('items')->where('item_id', $itemId)->update(['description' => 'Set here', 'reorder_level' => 20]);

        $this->import(TableImporter::ITEMS, str_replace('"R 20,00"', '"R 22,50"', $this->tagged('items_export.csv')));

        $item = $this->item('1');
        $this->assertSame($before, $this->rowCount('items'));
        $this->assertSame('22.50', $item['unit_price']);
        $this->assertSame('Set here', $item['description']);
        $this->assertEqualsWithDelta(20.0, (float) $item['reorder_level'], 0.0001);
    }

    public function testABarcodeAnotherItemAlreadyHasIsNotOverwritten(): void
    {
        $this->import(TableImporter::ITEMS, "ID,Barcode,Item Name\n500,{$this->tag}-DUP,First\n");

        $result = $this->import(TableImporter::ITEMS, "ID,Barcode,Item Name\n501,{$this->tag}-DUP,Second\n");

        $this->assertSame(0, $result->created);
        $this->assertSame([2], array_column($result->skipped, 'line'));
        $this->assertSame('First', $this->item('500')['name']);
    }

    public function testRowsWithUnusableNumbersOrNoNameAreSkipped(): void
    {
        $csv = "ID,Item Name,Retail Price,Quantity\n"
            . "600,Fine,\"R 10,00\",1\n"
            . "601,Broken price,ten rand,1\n"
            . "602,Negative price,\"R -5,00\",1\n"
            . "603,,\"R 5,00\",1\n"
            . ",No id,\"R 5,00\",1\n";

        $result = $this->import(TableImporter::ITEMS, $csv);

        $this->assertSame(1, $result->created);
        $this->assertSame([3, 4, 5, 6], array_column($result->skipped, 'line'));
    }

    public function testItemsNeedAStockLocationThatExists(): void
    {
        $this->expectException(ImportException::class);
        $this->import(TableImporter::ITEMS, $this->tagged('items_export.csv'), 999999);
    }
}
