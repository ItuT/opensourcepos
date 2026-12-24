<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Tests;

use App\Plugins\PosImportPlugin\Libraries\CsvTable;
use App\Plugins\PosImportPlugin\Libraries\ImportException;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class CsvTableTest extends TestCase
{
    public function testReadsAListAsThePosExportsIt(): void
    {
        $table = CsvTable::fromString((string) file_get_contents(__DIR__ . '/fixtures/customers_export.csv'));

        // The export ends every line with a comma; that is not a column.
        $this->assertSame(['id', 'last name', 'first name', 'email', 'phone number', 'total spent'], $table->headers);
        $this->assertCount(6, $table->rows);
        $this->assertSame(2, $table->rows[0]['line']);
        $this->assertSame(
            ['id' => '16', 'last name' => 'Demo', 'first name' => 'Palesa Example', 'email' => '', 'phone number' => '', 'total spent' => 'R 586,00'],
            $table->rows[2]['values'],
        );
        // Inner spacing in a name is the other POS's data, not ours to tidy.
        $this->assertSame('Tester  Two', $table->rows[4]['values']['last name']);
    }

    public function testColumnNamesIgnoreCaseAndSpacing(): void
    {
        $table = CsvTable::fromString("  id ,LAST   NAME,First Name\n1,A,B\n");

        $this->assertTrue($table->hasColumn('last name'));
        $this->assertSame('first name', $table->firstColumn(['given name', 'first name']));
        $this->assertNull($table->firstColumn(['nope']));
    }

    public function testByteOrderMarkSemicolonsAndBlankLinesAreHandled(): void
    {
        $table = CsvTable::fromString("\xEF\xBB\xBFID;\"Item Name\";Quantity\r\n1;\"Tea; loose\";3\r\n\r\n;;\r\n2;Coffee;4\r\n");

        $this->assertSame(['id', 'item name', 'quantity'], $table->headers);
        $this->assertCount(2, $table->rows);
        $this->assertSame('Tea; loose', $table->rows[0]['values']['item name']);
        $this->assertSame(5, $table->rows[1]['line']);
    }

    public function testFileSavedInTheWindowsCodePageIsStillReadable(): void
    {
        $table = CsvTable::fromString("ID,Last Name,First Name\n1,Mokh\xE9le,Jos\xE9\n");

        $this->assertSame('Mokhéle', $table->rows[0]['values']['last name']);
    }

    public function testShortRowsReadAsBlankCells(): void
    {
        $table = CsvTable::fromString("ID,Last Name,First Name,Email\n7,Only\n");

        $this->assertSame(['id' => '7', 'last name' => 'Only', 'first name' => '', 'email' => ''], $table->rows[0]['values']);
    }

    public function testARepeatedColumnNameKeepsItsFirstPosition(): void
    {
        $table = CsvTable::fromString("ID,Category,Category\n1,first,second\n");

        $this->assertSame(['id', 'category'], $table->headers);
        $this->assertSame('first', $table->rows[0]['values']['category']);
    }

    public function testAFileWithNoColumnNamesIsRefused(): void
    {
        $this->expectException(ImportException::class);
        CsvTable::fromString(",,,\n1,2,3\n");
    }

    public function testAMissingOrEmptyFileIsRefused(): void
    {
        $this->expectException(ImportException::class);
        CsvTable::fromFile(__DIR__ . '/fixtures/does-not-exist.csv');
    }
}
