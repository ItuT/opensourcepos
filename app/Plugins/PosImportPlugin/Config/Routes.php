<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// The module menu entry links to /{module_id}, so the plugin's page lives
// under 'posimport' rather than 'plugins/posimport'.
$routes->get('posimport', '\App\Plugins\PosImportPlugin\Controllers\ImportController::getIndex');
$routes->post('posimport/import', '\App\Plugins\PosImportPlugin\Controllers\ImportController::postImport');

$routes->get('plugins/posimport/icon', '\App\Plugins\PosImportPlugin\Controllers\IconController::getIcon');
