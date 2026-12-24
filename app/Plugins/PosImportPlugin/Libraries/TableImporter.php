<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Libraries;

use App\Models\Customer;
use App\Models\Inventory;
use App\Models\Item;
use App\Models\Item_quantity;
use App\Models\Item_taxes;
use App\Models\Person;
use App\Models\Supplier;
use App\Plugins\PosImportPlugin\Models\ImportLink;
use CodeIgniter\Database\BaseConnection;
use Config\Database;
use Config\OSPOS;

/**
 * Turns a list exported from another POS (the CSV download on its Customers,
 * Suppliers or Items page) into records here.
 *
 * Each row carries the ID it has in the other POS. The first import of an ID
 * creates a record and remembers the pairing; a later import of the same ID
 * updates that record. A list can therefore be exported and imported again
 * as often as needed while both systems are in use.
 *
 * Only what the row says is changed on an update: a column missing from the
 * file, or a cell left blank, leaves the value here alone.
 */
final class TableImporter
{
    public const CUSTOMERS = 'customers';
    public const SUPPLIERS = 'suppliers';
    public const ITEMS     = 'items';
    public const KINDS     = [self::CUSTOMERS, self::SUPPLIERS, self::ITEMS];

    /**
     * Column names as the export prints them, lower-cased. The first is the
     * current English label; the rest are labels older versions used.
     */
    private const COLUMNS = [
        'id'         => ['id'],
        'last_name'  => ['last name'],
        'first_name' => ['first name'],
        'email'      => ['email', 'e-mail'],
        'phone'      => ['phone number', 'phone'],
        'company'    => ['company name'],
        'agency'     => ['agency name'],
        'category'   => ['category'],
        'barcode'    => ['barcode', 'upc/ean/isbn', 'item number'],
        'item_name'  => ['item name'],
        'cost'       => ['wholesale price', 'cost price'],
        'price'      => ['retail price', 'unit price'],
        'quantity'   => ['quantity'],
        'tax'        => ['tax percent(s)', 'tax percents'],
    ];

    /**
     * What a file must have to be the list it is said to be, and what it
     * must not have.
     */
    private const SHAPE = [
        self::CUSTOMERS => ['needs' => ['id', 'last_name', 'first_name'], 'not' => ['item_name', 'company']],
        self::SUPPLIERS => ['needs' => ['id', 'company'], 'not' => ['item_name']],
        self::ITEMS     => ['needs' => ['id', 'item_name'], 'not' => ['last_name']],
    ];

    private readonly BaseConnection $db;
    private readonly ImportLink $links;

    public function __construct()
    {
        $this->db    = Database::connect();
        $this->links = new ImportLink();
    }

    /**
     * @param int|null $locationId Stock location that item quantities are for; ignored for people
     */
    public function import(string $kind, CsvTable $table, int $employeeId, ?int $locationId = null): ImportResult
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new ImportException('PosImportPlugin.error_unknown_kind');
        }

        $columns = $this->resolveColumns($kind, $table);
        $result  = new ImportResult($kind);

        if ($kind === self::ITEMS) {
            if ($locationId === null || !$this->locationExists($locationId)) {
                throw new ImportException('PosImportPlugin.error_no_location');
            }

            $this->importItems($table, $columns, $employeeId, $locationId, $result);
        } elseif ($kind === self::SUPPLIERS) {
            $this->importSuppliers($table, $columns, $result);
        } else {
            $this->importCustomers($table, $columns, $employeeId, $result);
        }

        return $result;
    }

    /**
     * @return array<string, string|null> Field => the file's column for it, or null when the file has none
     */
    private function resolveColumns(string $kind, CsvTable $table): array
    {
        $columns = [];

        foreach (self::COLUMNS as $field => $names) {
            $columns[$field] = $table->firstColumn($names);
        }

        foreach (self::SHAPE[$kind]['needs'] as $field) {
            if ($columns[$field] === null) {
                throw new ImportException('PosImportPlugin.error_missing_column', [self::COLUMNS[$field][0], $kind]);
            }
        }

        foreach (self::SHAPE[$kind]['not'] as $field) {
            if ($columns[$field] !== null) {
                throw new ImportException('PosImportPlugin.error_wrong_kind', [$kind, self::COLUMNS[$field][0]]);
            }
        }

        return $columns;
    }

    /**
     * @param array<string, string|null> $columns
     */
    private function importCustomers(CsvTable $table, array $columns, int $employeeId, ImportResult $result): void
    {
        $customers = model(Customer::class);
        $people    = model(Person::class);

        foreach ($table->rows as $row) {
            $line   = $row['line'];
            $person = $this->personFields($row['values'], $columns, $line, $result);

            if ($person === null) {
                continue;
            }

            $sourceId = $row['values'][$columns['id']];
            $localId  = $this->links->localId(self::CUSTOMERS, $sourceId);

            if ($localId !== null && $this->rowExists('customers', 'person_id', $localId)) {
                if ($people->save_value($person, $localId)) {
                    $result->updated++;
                } else {
                    $result->skip($line, lang('PosImportPlugin.row_not_saved'));
                }

                continue;
            }

            $personData   = $person + $this->blankPerson();
            $customerData = [
                // These people were already customers of the business; the
                // record is being carried over, not newly collected.
                'consent'           => 1,
                'account_number'    => null,
                'tax_id'            => '',
                'company_name'      => null,
                'discount'          => 0.00,
                'discount_type'     => PERCENT,
                'package_id'        => null,
                'taxable'           => 1,
                'date'              => date('Y-m-d H:i:s'),
                'employee_id'       => $employeeId,
                'sales_tax_code_id' => null,
            ];

            if (!$customers->saveCustomer($personData, $customerData)) {
                $result->skip($line, lang('PosImportPlugin.row_not_saved'));

                continue;
            }

            $this->links->link(self::CUSTOMERS, $sourceId, (int) $customerData['person_id']);
            $result->created++;
        }
    }

    /**
     * @param array<string, string|null> $columns
     */
    private function importSuppliers(CsvTable $table, array $columns, ImportResult $result): void
    {
        $suppliers = model(Supplier::class);
        $people    = model(Person::class);

        foreach ($table->rows as $row) {
            $line    = $row['line'];
            $values  = $row['values'];
            $company = $values[$columns['company']];

            if ($values[$columns['id']] === '') {
                $result->skip($line, lang('PosImportPlugin.row_no_id'));

                continue;
            }

            if ($company === '') {
                $result->skip($line, lang('PosImportPlugin.row_no_company'));

                continue;
            }

            // A supplier is a company first; the contact person may be blank.
            $person = $this->personFields($values, $columns, $line, $result, false) ?? [];

            $supplierData = ['company_name' => $company];

            if ($columns['agency'] !== null) {
                $supplierData['agency_name'] = $values[$columns['agency']];
            }

            if ($columns['category'] !== null && $values[$columns['category']] !== '') {
                // The other POS prints the category in its own language,
                // which need not be the language this one runs in.
                $costNames = [strtolower(lang('Suppliers.cost')), 'cost supplier'];

                $supplierData['category'] = in_array(strtolower($values[$columns['category']]), $costNames, true)
                    ? COST_SUPPLIER
                    : GOODS_SUPPLIER;
            }

            $sourceId = $values[$columns['id']];
            $localId  = $this->links->localId(self::SUPPLIERS, $sourceId);

            if ($localId !== null && $this->rowExists('suppliers', 'person_id', $localId)) {
                // Not save_supplier(): the contact columns may all be absent,
                // and it cannot update a person with nothing to set.
                $saved = $this->db->table('suppliers')->where('person_id', $localId)->update($supplierData);

                if ($saved && $person !== []) {
                    $saved = $people->save_value($person, $localId);
                }

                if ($saved) {
                    $result->updated++;
                } else {
                    $result->skip($line, lang('PosImportPlugin.row_not_saved'));
                }

                continue;
            }

            $personData = $person + ['first_name' => '', 'last_name' => '', 'email' => '', 'phone_number' => ''] + $this->blankPerson();
            $supplierData += ['agency_name' => '', 'category' => GOODS_SUPPLIER, 'account_number' => null, 'tax_id' => ''];

            if (!$suppliers->save_supplier($personData, $supplierData)) {
                $result->skip($line, lang('PosImportPlugin.row_not_saved'));

                continue;
            }

            $this->links->link(self::SUPPLIERS, $sourceId, (int) $supplierData['person_id']);
            $result->created++;
        }
    }

    /**
     * @param array<string, string|null> $columns
     */
    private function importItems(CsvTable $table, array $columns, int $employeeId, int $locationId, ImportResult $result): void
    {
        $items      = model(Item::class);
        $quantities = model(Item_quantity::class);
        $taxes      = model(Item_taxes::class);
        $inventory  = model(Inventory::class);

        $decimal = NumberParser::detectDecimalSeparator($this->numberCells($table, $columns));

        foreach ($table->rows as $row) {
            $line     = $row['line'];
            $values   = $row['values'];
            $sourceId = $values[$columns['id']];
            $name     = $values[$columns['item_name']];

            if ($sourceId === '') {
                $result->skip($line, lang('PosImportPlugin.row_no_id'));

                continue;
            }

            if ($name === '') {
                $result->skip($line, lang('PosImportPlugin.row_no_name'));

                continue;
            }

            $localId = $this->links->localId(self::ITEMS, $sourceId);
            if ($localId !== null && !$this->rowExists('items', 'item_id', $localId)) {
                $localId = null;
            }

            $itemData = ['name' => $name];
            $numbers  = [];
            $invalid  = null;

            foreach (['cost' => 'cost_price', 'price' => 'unit_price', 'quantity' => 'quantity'] as $field => $target) {
                if ($columns[$field] === null || $values[$columns[$field]] === '') {
                    continue;
                }

                $number = NumberParser::parse($values[$columns[$field]], $decimal);

                if ($number === null || ($field !== 'quantity' && $number < 0)) {
                    $invalid = $columns[$field];

                    break;
                }

                $numbers[$target] = $number;
            }

            if ($invalid !== null) {
                $result->skip($line, lang('PosImportPlugin.row_bad_number', [$invalid, $values[$invalid]]));

                continue;
            }

            if ($columns['barcode'] !== null && $values[$columns['barcode']] !== '') {
                $barcode = $values[$columns['barcode']];

                if ($this->barcodeTakenByAnother($barcode, $localId)) {
                    $result->skip($line, lang('PosImportPlugin.row_barcode_taken', [$barcode]));

                    continue;
                }

                $itemData['item_number'] = $barcode;
            }

            if ($columns['category'] !== null && $values[$columns['category']] !== '') {
                $itemData['category'] = $values[$columns['category']];
            }

            if ($columns['company'] !== null && $values[$columns['company']] !== '') {
                $supplierId = $this->supplierIdByCompany($values[$columns['company']]);

                if ($supplierId === null) {
                    $result->warn($line, lang('PosImportPlugin.row_supplier_unknown', [$values[$columns['company']]]));
                } else {
                    $itemData['supplier_id'] = $supplierId;
                }
            }

            foreach (['cost_price', 'unit_price'] as $price) {
                if (isset($numbers[$price])) {
                    $itemData[$price] = round($numbers[$price], 2);
                }
            }

            $isNew = $localId === null;

            if ($isNew) {
                $itemData += [
                    'category'              => '',
                    'supplier_id'           => null,
                    'item_number'           => null,
                    'description'           => '',
                    'cost_price'            => 0,
                    'unit_price'            => 0,
                    'reorder_level'         => 0,
                    'receiving_quantity'    => 1,
                    'allow_alt_description' => 0,
                    'is_serialized'         => 0,
                    'deleted'               => 0,
                    'stock_type'            => HAS_STOCK,
                    'item_type'             => ITEM,
                    'qty_per_pack'          => 1,
                    'pack_name'             => 'Each',
                    'hsn_code'              => '',
                ];
            }

            $this->db->transStart();

            $saved  = $items->save_value($itemData, $isNew ? NEW_ENTRY : $localId);
            $itemId = (int) ($itemData['item_id'] ?? 0);

            if ($saved && $itemId > 0) {
                if ($isNew) {
                    $this->links->link(self::ITEMS, $sourceId, $itemId);
                }

                $this->saveQuantity($quantities, $inventory, $itemId, $locationId, $numbers['quantity'] ?? null, $isNew, $employeeId);

                if ($columns['tax'] !== null) {
                    $this->saveTaxes($taxes, $itemId, $values[$columns['tax']], $decimal);
                }
            }

            $this->db->transComplete();

            if (!$saved || $itemId < 1 || !$this->db->transStatus()) {
                $result->skip($line, lang('PosImportPlugin.row_not_saved'));

                continue;
            }

            $isNew ? $result->created++ : $result->updated++;
        }
    }

    /**
     * Sets the stock on hand at the chosen location to what the list says,
     * and records the difference in the item's stock history. A new item
     * gets a zero at every other location, as it does when made by hand.
     */
    private function saveQuantity(
        Item_quantity $quantities,
        Inventory $inventory,
        int $itemId,
        int $locationId,
        ?float $quantity,
        bool $isNew,
        int $employeeId,
    ): void {
        if ($isNew) {
            foreach ($this->locationIds() as $otherId) {
                if ($otherId !== $locationId) {
                    $quantities->save_value(['item_id' => $itemId, 'location_id' => $otherId, 'quantity' => 0], $itemId, $otherId);
                }
            }

            $quantity ??= 0.0;
        }

        if ($quantity === null) {
            return;
        }

        $current = $this->db->table('item_quantities')
            ->where(['item_id' => $itemId, 'location_id' => $locationId])
            ->get()
            ->getRowArray();
        $before = $current === null ? 0.0 : (float) $current['quantity'];

        if ($current !== null && abs($before - $quantity) < 0.0005) {
            return;
        }

        $quantities->save_value(['item_id' => $itemId, 'location_id' => $locationId, 'quantity' => $quantity], $itemId, $locationId);

        $inventory->insert([
            'trans_items'     => $itemId,
            'trans_user'      => $employeeId,
            'trans_comment'   => lang('PosImportPlugin.inventory_comment'),
            'trans_location'  => $locationId,
            'trans_inventory' => $quantity - $before,
        ], false);
    }

    /**
     * The export prints an item's taxes as "15.00%, 2.00%" and gives no
     * names, so the names come from this POS's default tax settings. A cell
     * with no percentage in it (blank, "-", or a tax category name) leaves
     * the item's taxes alone.
     */
    private function saveTaxes(Item_taxes $taxes, int $itemId, string $cell, string $decimal): void
    {
        if (preg_match_all('/([0-9][0-9.,]*)\s*%/u', $cell, $matches) < 1) {
            return;
        }

        $settings = config(OSPOS::class)->settings;
        $rows     = [];

        foreach (array_slice($matches[1], 0, 2) as $index => $text) {
            $percent = NumberParser::parse($text, $decimal);

            if ($percent === null) {
                continue;
            }

            $name   = trim((string) ($settings['default_tax_' . ($index + 1) . '_name'] ?? ''));
            $rows[] = ['name' => $name !== '' ? $name : 'Tax ' . ($index + 1), 'percent' => $percent];
        }

        if ($rows !== []) {
            $taxes->save_value($rows, $itemId);
        }
    }

    /**
     * The name, email and phone a row gives. Returns null, having recorded
     * why, when the row cannot be a person at all.
     *
     * @param array<string, string>      $values
     * @param array<string, string|null> $columns
     *
     * @return array<string, string>|null
     */
    private function personFields(array $values, array $columns, int $line, ImportResult $result, bool $nameRequired = true): ?array
    {
        if ($values[$columns['id']] === '') {
            $result->skip($line, lang('PosImportPlugin.row_no_id'));

            return null;
        }

        $person = [];

        foreach (['first_name', 'last_name'] as $field) {
            if ($columns[$field] !== null) {
                $person[$field] = $values[$columns[$field]];
            }
        }

        if ($nameRequired && trim(implode('', $person)) === '') {
            $result->skip($line, lang('PosImportPlugin.row_no_name'));

            return null;
        }

        if ($columns['phone'] !== null && $values[$columns['phone']] !== '') {
            $person['phone_number'] = $values[$columns['phone']];
        }

        if ($columns['email'] !== null && $values[$columns['email']] !== '') {
            $email = strtolower(trim(strip_tags($values[$columns['email']])));

            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $result->warn($line, lang('PosImportPlugin.row_bad_email', [$values[$columns['email']]]));
            } else {
                $person['email'] = $email;
            }
        }

        return $person;
    }

    /**
     * Columns of the people table that a new person must have a value for.
     *
     * @return array<string, string|null>
     */
    private function blankPerson(): array
    {
        return [
            'first_name'   => '',
            'last_name'    => '',
            'gender'       => null,
            'email'        => '',
            'phone_number' => '',
            'address_1'    => '',
            'address_2'    => '',
            'city'         => '',
            'state'        => '',
            'zip'          => '',
            'country'      => '',
            'comments'     => '',
        ];
    }

    /**
     * @param array<string, string|null> $columns
     *
     * @return list<string>
     */
    private function numberCells(CsvTable $table, array $columns): array
    {
        $cells = [];

        foreach ($table->rows as $row) {
            foreach (['cost', 'price', 'quantity'] as $field) {
                if ($columns[$field] !== null) {
                    $cells[] = $row['values'][$columns[$field]];
                }
            }
        }

        return $cells;
    }

    private function rowExists(string $table, string $column, int $id): bool
    {
        return $this->db->table($table)->where($column, $id)->countAllResults() > 0;
    }

    private function barcodeTakenByAnother(string $barcode, ?int $itemId): bool
    {
        $builder = $this->db->table('items')->where('item_number', $barcode);

        if ($itemId !== null) {
            $builder->where('item_id !=', $itemId);
        }

        return $builder->countAllResults() > 0;
    }

    private function supplierIdByCompany(string $company): ?int
    {
        $row = $this->db->table('suppliers')
            ->select('person_id')
            ->where(['company_name' => $company, 'deleted' => 0])
            ->orderBy('person_id', 'ASC')
            ->get()
            ->getRowArray();

        return $row === null ? null : (int) $row['person_id'];
    }

    private function locationExists(int $locationId): bool
    {
        return in_array($locationId, $this->locationIds(), true);
    }

    /**
     * @return list<int>
     */
    private function locationIds(): array
    {
        $rows = $this->db->table('stock_locations')->select('location_id')->where('deleted', 0)->get()->getResultArray();

        return array_map(static fn (array $row): int => (int) $row['location_id'], $rows);
    }
}
