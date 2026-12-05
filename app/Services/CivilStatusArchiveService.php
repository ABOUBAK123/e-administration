<?php

namespace App\Services;

use App\Models\CivilStatusRecord;
use App\Models\CivilStatusRecordStatusHistory;
use App\Models\WorkflowExecution;

/**
 * Archivage automatique des actes d'état civil une fois signés, et recherche
 * d'un acte archivé réutilisable lors d'une nouvelle demande du même usager.
 */
class CivilStatusArchiveService
{
    public const WORKFLOW_TYPE = 'civil_status_act';

    /**
     * Appelé à la fin d'un circuit de signature : si le circuit concerne un acte
     * d'état civil, le dossier est archivé et l'acte signé conservé.
     */
    public static function handleCompletedExecution(WorkflowExecution $execution): void
    {
        $data = is_array($execution->step_data) ? $execution->step_data : [];
        if (($data['workflow_type'] ?? null) !== self::WORKFLOW_TYPE || empty($data['civil_status_record_id']) || !$execution->document_id) {
            return;
        }

        $record = CivilStatusRecord::find($data['civil_status_record_id']);
        if (!$record || $record->status === 'archived') {
            return;
        }

        $from = $record->status;
        $record->update([
            'status'               => 'archived',
            'archived_document_id' => $execution->document_id,
            'archived_at'          => now(),
        ]);

        CivilStatusRecordStatusHistory::create([
            'record_id'   => $record->id,
            'from_status' => $from,
            'to_status'   => 'archived',
            'changed_by'  => auth()->id(),
            'note'        => 'Archivage automatique après signature de l\'acte.',
            'created_at'  => now(),
        ]);
    }

    /** Dernier acte signé archivé pour le même usager (même administration, même type, même numéro). */
    public static function findArchivedAct(CivilStatusRecord $record): ?CivilStatusRecord
    {
        $ident = CivilStatusRecord::normalizeIdentification($record->identification_number);
        if ($ident === null) {
            return null;
        }

        return CivilStatusRecord::query()
            ->where('administration_type', $record->administration_type)
            ->where('administration_id', $record->administration_id)
            ->where('record_type_id', $record->record_type_id)
            ->where('identification_number', $ident)
            ->where('status', 'archived')
            ->whereNotNull('archived_document_id')
            ->where('id', '!=', $record->id)
            ->orderByDesc('archived_at')
            ->orderByDesc('created_at')
            ->first();
    }
}
