<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AgentApi\RestoreAgentRecordRequest;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Records\PhrRecordRestoreService;
use App\Services\PHR\Records\RecordRestoreRefused;
use App\Support\AgentApi\AgentApiScopes;
use Illuminate\Http\JsonResponse;

/**
 * records.restore (#468): undo an agent's or a person's delete, by the tombstone's version.
 * Restoring is granted with deleting: a document needs documents:delete, every other record
 * clinical:delete. The record returns pending review.
 */
final class AgentRecordRestoreController extends Controller
{
    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrRecordRestoreService $restores,
    ) {}

    public function restore(RestoreAgentRecordRequest $request, int $patient): JsonResponse
    {
        $resourceType = $request->resourceType();
        $scope = $resourceType === 'documents' ? AgentApiScopes::DOCUMENTS_DELETE : AgentApiScopes::CLINICAL_DELETE;
        abort_unless((bool) $request->user('api')?->tokenCan($scope), 403, "Restoring {$resourceType} needs the {$scope} scope.");
        $resolvedPatient = $this->accessService->writablePatient($patient, (int) $request->user('api')->id);

        try {
            $result = $this->restores->restore($resolvedPatient, $resourceType, $request->recordId(), $request->expectedVersion());
        } catch (RecordRestoreRefused $refused) {
            return response()->json(['message' => $refused->getMessage(), 'reason' => $refused->reason], 409);
        }

        return response()->json([
            'resource_type' => $resourceType,
            'patient_id' => (int) $resolvedPatient->id,
            'outcome' => $result->outcome,
            'version' => $result->version,
            'data' => $result->change(),
            'restored_with' => $result->restoredWith,
        ]);
    }
}
