<?php

namespace App\Services\PHR\Import;

use App\Models\PhrDocument;
use App\Support\PHR\PhrRecordLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** A file can withdraw many records, and several files can report the same withdrawal. */
final class PhrWithdrawalDocuments
{
    private const array TARGETS = [
        'phr_lab_results' => 'lab_result_id',
        'phr_patient_vitals' => 'vital_id',
        'phr_office_visits' => 'office_visit_id',
        'phr_medications' => 'medication_id',
        'phr_conditions' => 'condition_id',
        'phr_procedures' => 'procedure_id',
        'phr_immunizations' => 'immunization_id',
        'phr_allergies' => 'allergy_id',
        'phr_documents' => 'record_document_id',
    ];

    /** The caller holds the target row and the source document under lock. */
    public static function link(Model $record, int $documentId): void
    {
        $key = [
            'patient_id' => $record->getAttribute('patient_id'),
            'document_id' => $documentId,
            self::TARGETS[$record->getTable()] => $record->getKey(),
        ];
        if (DB::table('phr_withdrawal_documents')->where($key)->lockForUpdate()->first(['id']) === null) {
            DB::table('phr_withdrawal_documents')->insert($key);
        }
    }

    /**
     * Return only live documents for records on this page, in one query.
     *
     * @param  list<array{0: string, 1: Model|null}>  $rows
     * @return array<string, array<int, list<int>>>
     */
    public static function forReview(int $patientId, array $rows): array
    {
        $ids = [];
        foreach ($rows as [, $record]) {
            if ($record !== null && isset(self::TARGETS[$record->getTable()])) {
                $ids[self::TARGETS[$record->getTable()]][] = $record->getKey();
            }
        }
        if ($ids === []) {
            return [];
        }
        $documents = PhrDocument::query()->where('patient_id', $patientId);
        PhrRecordLifecycle::scopeLive($documents);
        $links = DB::table('phr_withdrawal_documents')->where('patient_id', $patientId)
            ->whereIn('document_id', $documents->select('id'))
            ->where(static function ($query) use ($ids): void {
                foreach ($ids as $column => $keys) {
                    $query->orWhereIn($column, $keys);
                }
            })->orderBy('id')->get();
        $result = [];
        foreach ($links as $link) {
            foreach (self::TARGETS as $table => $column) {
                if ($link->{$column} !== null) {
                    $result[$table][(int) $link->{$column}][] = (int) $link->document_id;
                }
            }
        }

        return $result;
    }
}
