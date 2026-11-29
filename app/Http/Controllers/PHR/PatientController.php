<?php

namespace App\Http\Controllers\PHR;

use App\Http\Controllers\Controller;
use App\Http\Requests\PHR\StorePatientRequest;
use App\Http\Requests\PHR\UpdatePatientRequest;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Services\PHR\Access\PhrPatientAccessService;
use App\Services\PHR\Access\PhrPatientListService;
use App\Services\PHR\Access\PhrPatientPresenter;
use App\Services\PHR\DataHub\PhrPatientDeletionException;
use App\Services\PHR\DataHub\PhrPatientDeletionPresenter;
use App\Services\PHR\DataHub\PhrPatientDeletionService;
use App\Support\PHR\PhrRowLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PatientController extends Controller
{
    public function __construct(
        private PhrPatientAccessService $accessService,
        private PhrPatientPresenter $presenter,
        private PhrPatientListService $patientList,
        private PhrPatientDeletionService $deletionService,
        private PhrPatientDeletionPresenter $deletionPresenter,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $userId = (int) $request->user()?->id;

        return $this->privateJson($this->patientList->payload($userId), 200);
    }

    public function store(StorePatientRequest $request): JsonResponse
    {
        $userId = (int) $request->user()?->id;
        $validated = $request->validated();

        $patient = DB::transaction(function () use ($userId, $validated): PhrPatient {
            $patient = PhrPatient::create([
                'owner_user_id' => $userId,
                ...$validated,
            ]);

            PhrPatientUserAccess::create([
                'patient_id' => $patient->id,
                'user_id' => $userId,
                'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
                'granted_by_user_id' => $userId,
                'granted_at' => now(),
            ]);

            return $patient;
        });

        $patient->load(['accessGrants.user']);

        return response()->json(['patient' => $this->presenter->payload($patient, $userId)], 201);
    }

    public function show(Request $request, int $patient): JsonResponse
    {
        $userId = (int) $request->user()?->id;
        $resolvedPatient = $this->accessService->accessiblePatient($patient, $userId);

        return response()->json(['patient' => $this->presenter->payload($resolvedPatient, $userId)]);
    }

    public function update(UpdatePatientRequest $request, int $patient): JsonResponse
    {
        $userId = (int) $request->user()?->id;
        $resolvedPatient = $this->accessService->writablePatient($patient, $userId);

        // Applied to the patient as it now stands: a change committed since the read above
        // must not make this edit look like a no-op (a dirty check against the old values).
        DB::transaction(static function () use ($resolvedPatient, $request): void {
            PhrRowLock::refresh($resolvedPatient)->update($request->validated());
        });

        return response()->json(['patient' => $this->presenter->payload($resolvedPatient->refresh(), $userId)]);
    }

    public function destroy(Request $request, int $patient): JsonResponse
    {
        $userId = (int) $request->user()?->id;
        $existing = $this->deletionService->latestForActorAndPatient($userId, $patient);
        if ($existing !== null && ! PhrPatient::query()->whereKey($patient)->exists()) {
            return $this->privateJson(['deletion' => $this->deletionPresenter->payload($existing)], 202);
        }
        $resolvedPatient = $this->accessService->ownedPatient($patient, $userId);
        $validated = $request->validate([
            'confirmation' => ['required', 'string', Rule::in(['DELETE'])],
            'preview_digest' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'acknowledge_active_shares' => ['sometimes', 'boolean'],
        ]);

        try {
            $deletion = $this->deletionService->delete(
                $resolvedPatient,
                $userId,
                (string) $validated['preview_digest'],
                (bool) ($validated['acknowledge_active_shares'] ?? false),
            );
        } catch (PhrPatientDeletionException $exception) {
            return $this->privateJson(['error' => $exception->failureCategory], 409);
        }

        return $this->privateJson(['deletion' => $this->deletionPresenter->payload($deletion)], 202);
    }

    /** @param array<string, mixed> $payload */
    private function privateJson(array $payload, int $status): JsonResponse
    {
        $response = response()->json($payload, $status);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
