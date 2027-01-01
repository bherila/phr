<?php

namespace Tests\Feature\PHR;

use App\Models\PhrLabResult;
use App\Models\PhrPatient;
use App\Services\PHR\Import\PhrFhirImporter;
use Tests\Support\Database\UsesSecondConnection;
use Tests\TestCase;

final class PhrFhirIdentityLockTest extends TestCase
{
    use UsesSecondConnection;

    public function test_two_imports_cannot_both_choose_the_base_id_before_the_first_inserts(): void
    {
        $patient = PhrPatient::query()->create(['owner_user_id' => $this->createUser()->id, 'display_name' => 'Synthetic Patient', 'relationship' => 'self']);
        $bundle = static fn (string $test): array => ['resourceType' => 'Bundle', 'type' => 'collection', 'entry' => [['resource' => [
            'resourceType' => 'Observation', 'id' => 'shared', 'status' => 'final', 'code' => ['text' => $test], 'valueInteger' => 5,
        ]]]];
        $competing = null;
        $pause = $this->pauseAfter(static fn (string $sql): bool => str_contains($sql, 'from "phr_lab_results"'), function () use ($patient, $bundle, &$competing): void {
            $competing = $this->runOnSecondConnection(static function () use ($patient, $bundle): void {
                $other = PhrPatient::query()->findOrFail($patient->id);
                app(PhrFhirImporter::class)->importBundle($bundle('Synthetic glucose'), $other, $other->owner_user_id);
            });
        });

        app(PhrFhirImporter::class)->importBundle($bundle('Synthetic sodium'), $patient, $patient->owner_user_id);

        $this->assertPaused($pause);
        $this->assertWaitedForLock($competing, 'The other import waits while the first chooses its key.');
        $this->assertSame('Synthetic sodium', PhrLabResult::query()->sole()->analyte);
        app(PhrFhirImporter::class)->importBundle($bundle('Synthetic glucose'), $patient, $patient->owner_user_id);
        $this->assertSame(2, PhrLabResult::query()->count());
    }
}
