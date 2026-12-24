<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// The module menu entry links to /{module_id}, so the plugin's page lives
// under 'fhcp' rather than 'plugins/fhcp'.
$routes->get('fhcp', '\App\Plugins\FhcpPlugin\Controllers\FhcpController::getIndex');
$routes->post('fhcp/retry', '\App\Plugins\FhcpPlugin\Controllers\FhcpController::postRetry');

// Used from the register as well as the plugin's page.
$routes->get('fhcp/patients/search', '\App\Plugins\FhcpPlugin\Controllers\PatientController::getSearch');
$routes->post('fhcp/patients/select', '\App\Plugins\FhcpPlugin\Controllers\PatientController::postSelect');

$routes->post('plugins/fhcp/testConnection', '\App\Plugins\FhcpPlugin\Controllers\SettingsController::postTestConnection');
$routes->get('plugins/fhcp/icon', '\App\Plugins\FhcpPlugin\Controllers\IconController::getIcon');
