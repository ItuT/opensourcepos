<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;

/**
 * The plugin's one table.
 *
 * Dropped by PosImportPlugin::uninstall() — `down()` is never called by the
 * PluginManager, so it is deliberately not defined here.
 */
class CreatePosImportTables
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Forge $forge,
    ) {
    }

    public function up(): void
    {
        // Which record here was made from which ID in the other POS.
        $this->forge->addField([
            'kind'        => ['type' => 'VARCHAR', 'constraint' => 20],
            'source_id'   => ['type' => 'VARCHAR', 'constraint' => 40],
            'local_id'    => ['type' => 'INT', 'constraint' => 10],
            'imported_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey(['kind', 'source_id'], true);
        $this->forge->createTable('posimport_links', true, [
            'CHARSET' => 'utf8mb4',
            'COLLATE' => 'utf8mb4_unicode_520_ci',
        ]);
    }
}
