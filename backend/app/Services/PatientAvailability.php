<?php

namespace App\Services;

use App\Models\PatientReport;

/**
 * Whether waiting patients can come in for an offer, from what they have
 * reported. One query for any number of patients, so lists and allocation
 * runs stay fast.
 */
class PatientAvailability
{
    /**
     * @param  int[]  $patientIds
     * @return array<int, array{flags: array<int, array{label: string, tone: string}>, unseen: int}>
     *         Keyed by patient id; patients with nothing to show are left out.
     */
    public static function forPatients(array $patientIds): array
    {
        if (!$patientIds) {
            return [];
        }

        $reports = PatientReport::whereIn('patient_id', array_unique($patientIds))
            ->where(fn ($q) => $q->where(fn ($c) => $c->current())->orWhere(fn ($u) => $u->unseen()))
            ->orderByDesc('created_at')
            ->get(['id', 'patient_id', 'kind', 'starts_on', 'ends_on', 'acknowledged_at', 'resolved_at', 'created_at']);

        $out = [];
        foreach ($reports as $r) {
            $entry = $out[$r->patient_id] ?? ['flags' => [], 'unseen' => 0];
            if (!$r->acknowledged_at) {
                $entry['unseen']++;
            }
            if ($r->isCurrent()) {
                $entry['flags'][] = ['label' => $r->flagLabel(), 'tone' => $r->flagTone()];
            }
            $out[$r->patient_id] = $entry;
        }

        return $out;
    }
}
