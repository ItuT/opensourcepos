# Import from another POS

Brings customers, suppliers and items over from another Open Source Point of Sale, using the CSV download on that POS's own list pages.

The built-in CSV import needs each file rearranged into its own template first. This plugin reads the lists exactly as the other POS exports them, and a list can be imported again later without making duplicates.

The plugin is self-contained: it adds no file to core, and everything it installs (its module entry and its one table) is removed again on uninstall.

## Exporting from the other POS

1. Open **Customers**, **Suppliers** or **Items**.
2. Set the table to show all rows. The export contains only the rows on screen.
3. Use the export button above the table and choose CSV.

The file is named after the list, for example `customers_202612220814.csv`. Upload it as it is.

## Importing

1. **Plugins → Import from another POS → Install**, then **Enable**.
2. Open **Import** in the office menu. Other employees need the **Import** permission (Employees → edit → permissions).
3. Choose the file. The list type is picked from the file name; check it is right. For items, also choose the stock location the quantities are for.
4. **Import**. The page then shows how many rows were added and updated, and lists every row that was not imported, by line number, with the reason.

Import suppliers before items, so each item can be matched to its supplier by company name.

## What is read

| List | Columns used | Not carried over |
| --- | --- | --- |
| Customers | ID, Last Name, First Name, Email, Phone Number | Total Spent (it is worked out from sales, which do not come across) |
| Suppliers | ID, Company Name, Agency Name, Category, Last Name, First Name, Email, Phone Number | |
| Items | ID, Barcode, Item Name, Category, Company Name, Wholesale Price, Retail Price, Quantity, Tax Percent(s) | Pictures, attribute columns |

Other columns are ignored. Column names are matched in English, whatever language this POS runs in.

Prices and quantities are read in the other POS's own number format, such as `R 28 601,00` or `$28,601.00`. Which mark is the decimal one is worked out from the whole file.

The export gives an item's tax as a percentage with no name, so the name comes from this POS's default tax name (Configuration → Tax).

## Importing again

Each row carries the ID it has in the other POS. The first import of an ID creates a record here and remembers the pairing; a later import of the same ID updates that record. So while both systems are in use you can export and import as often as you like.

On an update only what the row says is changed. A blank cell, or a column missing from the file, leaves the value here alone. An item's quantity is set to the quantity in the file, and the difference is written to the item's stock history as "Imported from another POS".

## Limits

- Sales, receivings and other history do not come across. Stock on hand does, as a number.
- A file can be up to 5 MB and 20,000 rows.
- The quantity in an items export is for the stock location selected on the other POS's Items page. Export and import once per location if there are several.
- A row whose barcode already belongs to a different item here is not imported, and is listed with that reason.

## Uninstalling

Uninstall removes the module, the permission and the record of which rows were imported. Customers, suppliers and items already imported stay. Importing a list again after reinstalling would add its rows a second time.

## Support

This plugin is not part of Open Source Point of Sale and is not supported by that project.
