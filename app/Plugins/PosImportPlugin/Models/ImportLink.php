<?php

declare(strict_types=1);

namespace App\Plugins\PosImportPlugin\Models;

use CodeIgniter\Model;

/**
 * Which record here came from which record in the other POS.
 *
 * This is what makes importing the same list again safe: a row whose ID was
 * imported before updates the record it made then instead of adding another.
 */
class ImportLink extends Model
{
    protected $table            = 'posimport_links';
    protected $useAutoIncrement = false;
    protected $allowedFields    = ['kind', 'source_id', 'local_id', 'imported_at'];

    public function localId(string $kind, string $sourceId): ?int
    {
        $row = $this->db->table($this->table)
            ->where(['kind' => $kind, 'source_id' => $sourceId])
            ->get()
            ->getRowArray();

        return $row === null ? null : (int) $row['local_id'];
    }

    public function link(string $kind, string $sourceId, int $localId): void
    {
        $builder = $this->db->table($this->table);
        $where   = ['kind' => $kind, 'source_id' => $sourceId];
        $values  = ['local_id' => $localId, 'imported_at' => date('Y-m-d H:i:s')];

        if ($builder->where($where)->countAllResults() > 0) {
            $this->db->table($this->table)->where($where)->update($values);

            return;
        }

        $this->db->table($this->table)->insert($where + $values);
    }
}
