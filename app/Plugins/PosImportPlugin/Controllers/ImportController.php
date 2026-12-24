<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Controllers;

use App\Controllers\Secure_Controller;
use App\Models\Stock_location;
use App\Plugins\PosImportPlugin\Libraries\CsvTable;
use App\Plugins\PosImportPlugin\Libraries\ImportException;
use App\Plugins\PosImportPlugin\Libraries\ImportResult;
use App\Plugins\PosImportPlugin\Libraries\TableImporter;
use App\Plugins\PosImportPlugin\PosImportPlugin;
use Config\Database;

/**
 * The plugin's page: upload a list exported from another POS.
 *
 * Guarded by the 'posimport' permission registered in
 * PosImportPlugin::install().
 */
class ImportController extends Secure_Controller
{
    use PluginControllerTrait;

    private readonly PosImportPlugin $plugin;

    public function __construct()
    {
        parent::__construct('posimport');

        $this->plugin = $this->enabledPlugin();
    }

    public function getIndex(): string
    {
        return $this->page(TableImporter::CUSTOMERS);
    }

    public function postImport(): string
    {
        $kind = (string) $this->request->getPost('kind');
        $file = $this->request->getFile('import_file');

        if (!in_array($kind, TableImporter::KINDS, true)) {
            return $this->page(TableImporter::CUSTOMERS, null, lang('PosImportPlugin.error_unknown_kind'));
        }

        if ($file === null || !$file->isValid()) {
            return $this->page($kind, null, lang('PosImportPlugin.error_upload_failed'));
        }

        if (strtolower($file->getClientExtension()) !== 'csv') {
            return $this->page($kind, null, lang('PosImportPlugin.error_not_csv'));
        }

        $location = $this->request->getPost('location_id');
        set_time_limit(240);

        try {
            $result = (new TableImporter())->import(
                $kind,
                CsvTable::fromFile($file->getTempName()),
                (int) $this->session->get('person_id'),
                is_numeric($location) ? (int) $location : null,
            );
        } catch (ImportException $e) {
            return $this->page($kind, null, lang($e->languageKey, $e->arguments));
        }

        return $this->page($kind, $result);
    }

    private function page(string $kind, ?ImportResult $result = null, ?string $error = null): string
    {
        $locations = [];
        $rows      = Database::connect()->table('stock_locations')->where('deleted', 0)->orderBy('location_id', 'ASC')->get()->getResultArray();

        foreach ($rows as $row) {
            $locations[(int) $row['location_id']] = (string) $row['location_name'];
        }

        return $this->plugin->renderPluginView('import', [
            'kind'            => $kind,
            'kinds'           => TableImporter::KINDS,
            'locations'       => $locations,
            'defaultLocation' => model(Stock_location::class)->getDefaultLocationId('items') ?? array_key_first($locations),
            'result'          => $result,
            'error'           => $error,
        ]);
    }
}
