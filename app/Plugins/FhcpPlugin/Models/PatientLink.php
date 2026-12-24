<?php

declare(strict_types=1);

namespace App\Plugins\FhcpPlugin\Models;

use CodeIgniter\Model;

/**
 * Links a POS customer to a clinic patient.
 */
class PatientLink extends Model
{
    protected $table            = 'fhcp_patient_links';
    protected $primaryKey       = 'person_id';
    protected $useAutoIncrement = false;
    protected $returnType       = 'array';
    protected $allowedFields    = ['person_id', 'patient_id', 'patient_name', 'linked_at'];

    public function patientIdFor(int $personId): ?string
    {
        $row = $this->builder()->where('person_id', $personId)->get()->getRowArray();

        return $row === null ? null : (string) $row['patient_id'];
    }

    public function linkFor(int $personId): ?array
    {
        return $this->builder()->where('person_id', $personId)->get()->getRowArray();
    }

    public function personIdFor(string $patientId): ?int
    {
        $row = $this->builder()->where('patient_id', $patientId)->get()->getRowArray();

        return $row === null ? null : (int) $row['person_id'];
    }

    public function link(int $personId, string $patientId, string $patientName): bool
    {
        $data = [
            'patient_id'   => $patientId,
            'patient_name' => mb_substr($patientName, 0, 255),
            'linked_at'    => date('Y-m-d H:i:s'),
        ];

        if ($this->linkFor($personId) !== null) {
            return $this->builder()->where('person_id', $personId)->update($data);
        }

        return (bool) $this->builder()->insert(['person_id' => $personId] + $data);
    }

    public function unlink(int $personId): void
    {
        $this->builder()->where('person_id', $personId)->delete();
    }
}
