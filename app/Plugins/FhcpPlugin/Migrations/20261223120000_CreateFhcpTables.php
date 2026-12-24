<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Migrations;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Database\Forge;

/**
 * The plugin's two tables.
 *
 * Dropped by FhcpPlugin::uninstall() — `down()` is never called by the
 * PluginManager, so it is deliberately not defined here.
 */
class CreateFhcpTables
{
    public function __construct(
        private readonly BaseConnection $db,
        private readonly Forge $forge,
    ) {
    }

    public function up(): void
    {
        // Which POS customer is which clinic patient. One row per customer,
        // and a patient is never linked to two customers.
        $this->forge->addField([
            'person_id'    => ['type' => 'INT', 'constraint' => 10],
            'patient_id'   => ['type' => 'VARCHAR', 'constraint' => 40],
            'patient_name' => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'linked_at'    => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('person_id', true);
        $this->forge->addUniqueKey('patient_id');
        $this->forge->createTable('fhcp_patient_links', true, [
            'CHARSET' => 'utf8mb4',
            'COLLATE' => 'utf8mb4_unicode_520_ci',
        ]);

        // One row per sale that must reach the clinic: an outbox. A sale is
        // written here before any attempt to send it, so a failed or
        // interrupted send is retried instead of lost. The patient is copied
        // in at sale time: relinking the customer later must not move a past
        // sale to someone else's record.
        $this->forge->addField([
            'sale_id'          => ['type' => 'INT', 'constraint' => 10],
            'kind'             => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'sale'],
            'original_sale_id' => ['type' => 'INT', 'constraint' => 10, 'null' => true],
            'patient_id'       => ['type' => 'VARCHAR', 'constraint' => 40],
            'status'           => ['type' => 'VARCHAR', 'constraint' => 10, 'default' => 'pending'],
            'attempts'         => ['type' => 'INT', 'constraint' => 10, 'default' => 0],
            'last_error'       => ['type' => 'TEXT', 'null' => true],
            'payment_id'       => ['type' => 'VARCHAR', 'constraint' => 80, 'null' => true],
            'next_attempt_at'  => ['type' => 'DATETIME', 'null' => true],
            'created_at'       => ['type' => 'DATETIME', 'null' => true],
            'updated_at'       => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('sale_id', true);
        $this->forge->addKey(['status', 'next_attempt_at']);
        $this->forge->createTable('fhcp_sale_sync', true, [
            'CHARSET' => 'utf8mb4',
            'COLLATE' => 'utf8mb4_unicode_520_ci',
        ]);
    }
}
