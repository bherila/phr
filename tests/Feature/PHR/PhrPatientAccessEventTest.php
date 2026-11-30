<?php

namespace Tests\Feature\PHR;

use App\Models\PhrAllergy;
use App\Models\PhrDocument;
use App\Models\PhrExport;
use App\Models\PhrPatient;
use App\Models\PhrPatientAccessEvent;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use App\Services\PHR\Access\PhrPatientAccessRecorder;
use App\Services\PHR\NativeBackup\PhrNativeBackupCatalog;
use App\Services\Uptime\UptimeJobCatalog;
use App\Support\AgentApi\AgentApiScopes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Tests\Concerns\ConfiguresPassportKeys;
use Tests\TestCase;

/**
 * Who opened a shared patient's records in PHR (#492): one event per person, patient, kind
 * and resource within the window, none for an owner nobody shares with or for a connected
 * app, listed on History for the owner and managers, pruned after its retention and removed
 * with the patient. Every value is synthetic.
 */
final class PhrPatientAccessEventTest extends TestCase
{
    use ConfiguresPassportKeys;

    private User $owner;

    private User $viewer;

    private PhrPatient $patient;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(PhrDocument::STORAGE_DISK);
        Storage::fake('phr_exports');
        Queue::fake();
        $this->travelTo(Carbon::parse('2026-03-04 05:06:07'));
        $this->owner = $this->createUser(['name' => 'Synthetic Owner']);
        $this->patient = $this->patient($this->owner);
        $this->viewer = $this->createUser(['name' => 'Synthetic Viewer']);
        $this->grant($this->patient, $this->viewer, PhrPatientUserAccess::LEVEL_VIEWER);
    }

    public function test_a_shared_users_views_are_recorded_once_per_window(): void
    {
        $allergy = PhrAllergy::query()->create(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'substance' => 'Synthetic pollen']);
        $base = "/api/phr/patients/{$this->patient->id}";

        $this->actingAs($this->viewer)->getJson("{$base}/allergies")->assertOk();
        $this->getJson("{$base}/allergies/{$allergy->id}")->assertOk();
        $this->assertSame([
            [$this->viewer->id, 'viewed', 'allergies', null],
            [$this->viewer->id, 'viewed', 'allergies', $allergy->id],
        ], $this->events());

        // Repeats within the window are the same access.
        $this->travel(9)->minutes();
        $this->getJson("{$base}/allergies")->assertOk();
        $this->getJson("{$base}/allergies/{$allergy->id}")->assertOk();
        $this->assertSame(2, PhrPatientAccessEvent::query()->count());

        // The window slides from the event, so past it the same access is recorded again.
        $this->travel(2)->minutes();
        $this->getJson("{$base}/allergies")->assertOk();
        $this->assertSame(3, PhrPatientAccessEvent::query()->count());

        // A refused or missing record is not an access.
        $this->getJson("{$base}/allergies/999999")->assertNotFound();
        $this->assertSame(3, PhrPatientAccessEvent::query()->count());
    }

    public function test_a_concurrent_identical_access_writes_one_event(): void
    {
        // Another request records the same access between this one's check and its write.
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced): void {
            if ($raced || ! str_contains($query->sql, 'phr_patient_access_events') || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')) {
                return;
            }
            $raced = true;
            DB::table('phr_patient_access_events')->insert([
                'patient_id' => $this->patient->id, 'user_id' => $this->viewer->id, 'kind' => PhrPatientAccessEvent::VIEWED,
                'resource_type' => 'allergies', 'resource_id' => null, 'occurred_at' => now(),
                'dedup_key' => PhrPatientAccessRecorder::dedupKey($this->viewer->id, $this->patient->id, PhrPatientAccessEvent::VIEWED, 'allergies', null, now()),
            ]);
        });

        $this->actingAs($this->viewer)->getJson("/api/phr/patients/{$this->patient->id}/allergies")->assertOk();
        $this->assertTrue($raced);
        $this->assertSame([[$this->viewer->id, 'viewed', 'allergies', null]], $this->events());
    }

    public function test_a_shared_users_document_open_and_download_are_one_download(): void
    {
        $document = $this->document();

        $this->actingAs($this->viewer)->get("/api/phr/patients/{$this->patient->id}/documents/{$document->id}/file")->assertOk();
        $this->get(URL::temporarySignedRoute('phr.documents.download', now()->addMinutes(5), ['document' => $document->id]))->assertOk();
        $this->assertSame([[$this->viewer->id, 'downloaded', 'documents', $document->id]], $this->events());

        $this->travel(11)->minutes();
        $this->get(URL::temporarySignedRoute('phr.documents.download', now()->addMinutes(5), ['document' => $document->id]))->assertOk();
        $this->assertSame(2, PhrPatientAccessEvent::query()->count());
    }

    public function test_the_owners_export_and_backup_of_a_shared_patient_are_recorded(): void
    {
        $this->actingAs($this->owner);
        $export = (int) $this->postJson("/api/phr/patients/{$this->patient->id}/exports", ['formats' => ['zip']])->assertAccepted()->json('export.id');
        $backup = (int) $this->postJson("/api/phr/patients/{$this->patient->id}/native-backups")->assertAccepted()->json('backup.id');
        $this->assertSame([
            [$this->owner->id, 'exported', 'exports', $export],
            [$this->owner->id, 'backed_up', 'native-backups', $backup],
        ], $this->events());

        // Downloading that export within the window is the same export; a later one is not.
        $this->readyExport($export);
        $this->get(URL::temporarySignedRoute('phr.exports.download', now()->addMinutes(5), ['export' => $export]))->assertOk();
        $this->assertSame(2, PhrPatientAccessEvent::query()->count());
        $this->travel(11)->minutes();
        $this->get(URL::temporarySignedRoute('phr.exports.download', now()->addMinutes(5), ['export' => $export]))->assertOk();
        $this->assertSame(3, PhrPatientAccessEvent::query()->count());
    }

    public function test_an_owner_nobody_shares_with_records_nothing(): void
    {
        $owner = $this->createUser();
        $patient = $this->patient($owner);
        $document = $this->document($patient, $owner);
        $this->actingAs($owner);
        $this->getJson("/api/phr/patients/{$patient->id}")->assertOk();
        $this->getJson("/api/phr/patients/{$patient->id}/allergies")->assertOk();
        $this->get("/api/phr/patients/{$patient->id}/documents/{$document->id}/file")->assertOk();
        $this->postJson("/api/phr/patients/{$patient->id}/exports", ['formats' => ['zip']])->assertAccepted();
        $this->postJson("/api/phr/patients/{$patient->id}/native-backups")->assertAccepted();
        $this->assertSame(0, PhrPatientAccessEvent::query()->count());

        // Once it is shared, the owner's own access is recorded too.
        $this->grant($patient, $this->createUser(), PhrPatientUserAccess::LEVEL_VIEWER);
        $this->getJson("/api/phr/patients/{$patient->id}/allergies")->assertOk();
        $this->assertSame([[$owner->id, 'viewed', 'allergies', null]], $this->events());
    }

    public function test_a_connected_app_is_not_recorded_here(): void
    {
        $this->configurePassportKeys();
        $client = Client::query()->create([
            'name' => 'Synthetic Assistant', 'secret' => null, 'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'revoked' => false,
        ]);
        Passport::actingAs($this->viewer, [AgentApiScopes::CLINICAL_READ], 'api', $client);
        $this->getJson("/api/v1/patients/{$this->patient->id}/allergies")->assertOk();
        $this->assertSame(0, PhrPatientAccessEvent::query()->count());
    }

    public function test_a_paired_device_is_not_recorded_but_the_same_page_in_the_browser_is(): void
    {
        $token = $this->viewer->issueMcpToken();
        $this->getJson("/api/phr/patients/{$this->patient->id}/respiratory-events/summary", ['Authorization' => "Bearer {$token}"])->assertOk();
        $this->assertSame(0, PhrPatientAccessEvent::query()->count());

        $this->actingAs($this->viewer)->getJson("/api/phr/patients/{$this->patient->id}/respiratory-events/summary")->assertOk();
        $this->assertSame([[$this->viewer->id, 'viewed', 'respiratory-events', null]], $this->events());
    }

    public function test_a_shared_users_upcoming_items_are_one_view(): void
    {
        $base = "/api/phr/patients/{$this->patient->id}";

        $this->actingAs($this->viewer)->getJson("{$base}/reminders")->assertOk();
        $this->getJson("{$base}/reminders?include_hidden=1")->assertOk();
        $this->assertSame([[$this->viewer->id, 'viewed', 'reminders', null]], $this->events());

        // The Summary page preloads them, and that read is recorded too: within the window it
        // is the same view, past it a new one.
        $this->get("/phr/patient/{$this->patient->id}")->assertOk();
        $this->assertSame(1, PhrPatientAccessEvent::query()->where('resource_type', 'reminders')->count());
        $this->travel(11)->minutes();
        $html = (string) $this->get("/phr/patient/{$this->patient->id}")->assertOk()->getContent();
        $this->assertStringContainsString("{$base}/reminders", $html);
        $this->assertSame(2, PhrPatientAccessEvent::query()->where('resource_type', 'reminders')->count());
    }

    public function test_a_page_opened_directly_records_the_reads_it_preloads(): void
    {
        $allergy = PhrAllergy::query()->create(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'substance' => 'Synthetic pollen']);

        // The page inlines the detail (and its list) for the browser, which never asks for them.
        $html = (string) $this->actingAs($this->viewer)->get("/phr/patient/{$this->patient->id}/allergies/{$allergy->id}")->assertOk()->getContent();
        $this->assertStringContainsString("/api/phr/patients/{$this->patient->id}/allergies/{$allergy->id}", $html);
        $events = $this->events();
        $this->assertContains([$this->viewer->id, 'viewed', 'allergies', $allergy->id], $events);
        $this->assertContains([$this->viewer->id, 'viewed', 'allergies', null], $events);
        $this->assertNotContains([$this->viewer->id, 'viewed', 'review', null], $events, 'The sidebar count is not a read of records.');

        // Fetching the same detail through the API within the window is the same access.
        $this->getJson("/api/phr/patients/{$this->patient->id}/allergies/{$allergy->id}")->assertOk();
        $this->assertSame($events, $this->events());

        // An owner nobody shares with still records nothing on a first load.
        $owner = $this->createUser();
        $patient = $this->patient($owner);
        $this->actingAs($owner)->get("/phr/patient/{$patient->id}/allergies")->assertOk();
        $this->assertSame(0, PhrPatientAccessEvent::query()->where('patient_id', $patient->id)->count());
    }

    public function test_a_session_request_with_a_bearer_header_is_still_recorded(): void
    {
        $this->actingAs($this->viewer);
        $this->getJson("/api/phr/patients/{$this->patient->id}/respiratory-events/summary", ['Authorization' => 'Bearer not-a-real-token'])->assertOk();
        $this->getJson("/api/phr/patients/{$this->patient->id}/allergies", ['Authorization' => 'Bearer not-a-real-token'])->assertOk();
        $this->assertSame([
            [$this->viewer->id, 'viewed', 'respiratory-events', null],
            [$this->viewer->id, 'viewed', 'allergies', null],
        ], $this->events());
    }

    public function test_a_failed_write_never_fails_the_request(): void
    {
        Schema::drop('phr_patient_access_events');

        $this->actingAs($this->viewer)->getJson("/api/phr/patients/{$this->patient->id}/allergies")->assertOk();
    }

    public function test_the_access_view_is_for_the_owner_and_managers_and_filters(): void
    {
        $allergy = PhrAllergy::query()->create(['patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'substance' => 'Synthetic pollen']);
        $document = $this->document();
        $base = "/api/phr/patients/{$this->patient->id}";
        $this->actingAs($this->viewer)->getJson("{$base}/allergies")->assertOk();
        $this->travel(1)->days();
        $this->get("{$base}/documents/{$document->id}/file")->assertOk();
        $this->actingAs($this->owner)->getJson("{$base}/allergies/{$allergy->id}")->assertOk();

        $all = $this->getJson("{$base}/access-events")->assertOk();
        $this->assertSame([
            [$this->owner->id, 'Synthetic Owner', 'viewed', 'allergies', $allergy->id],
            [$this->viewer->id, 'Synthetic Viewer', 'downloaded', 'documents', $document->id],
            [$this->viewer->id, 'Synthetic Viewer', 'viewed', 'allergies', null],
        ], array_map(static fn (array $event): array => [$event['user_id'], $event['user_name'], $event['kind'], $event['resource_type'], $event['resource_id']], $all->json('events')));
        $this->assertSame(['Synthetic Owner', 'Synthetic Viewer'], array_column($all->json('people'), 'name'));
        $this->assertSame(PhrPatientAccessEvent::KINDS, $all->json('kinds'));
        $this->assertSame(365, $all->json('retention_days'));
        $this->assertNull($all->json('next_before_id'));

        $this->assertSame([$this->viewer->id, $this->viewer->id], array_column($this->getJson("{$base}/access-events?user_id={$this->viewer->id}")->json('events'), 'user_id'));
        $this->assertSame(['downloaded'], array_column($this->getJson("{$base}/access-events?kind=downloaded")->json('events'), 'kind'));
        // The first day only, given as the viewer's local day boundaries.
        $firstDay = $this->getJson("{$base}/access-events?".http_build_query(['from' => '2026-03-04T00:00:00+00:00', 'to' => '2026-03-05T00:00:00+00:00']))->json('events');
        $this->assertSame([[$this->viewer->id, 'allergies']], array_map(static fn (array $event): array => [$event['user_id'], $event['resource_type']], $firstDay));
        $this->getJson("{$base}/access-events?kind=edited")->assertUnprocessable();

        // A page holds the newest ACCESS_LIMIT; the next continues before its last.
        for ($i = 0; $i < 50; $i++) {
            PhrPatientAccessEvent::query()->create([
                'patient_id' => $this->patient->id, 'user_id' => $this->viewer->id, 'kind' => 'viewed', 'resource_type' => 'allergies',
                'resource_id' => 1000 + $i, 'occurred_at' => now(), 'dedup_key' => hash('sha256', "synthetic-{$i}"),
            ]);
        }
        $first = $this->getJson("{$base}/access-events")->assertOk();
        $this->assertCount(50, $first->json('events'));
        $this->assertIsInt($first->json('next_before_id'));
        $this->assertCount(3, $this->getJson("{$base}/access-events?before_id={$first->json('next_before_id')}")->json('events'));

        // A manager sees it; a viewer is refused, and someone without access finds nothing.
        $manager = $this->createUser();
        $this->grant($this->patient, $manager, PhrPatientUserAccess::LEVEL_MANAGER);
        $this->actingAs($manager)->getJson("{$base}/access-events")->assertOk();
        $this->actingAs($this->viewer)->getJson("{$base}/access-events")->assertForbidden();
        $this->actingAs($this->createUser())->getJson("{$base}/access-events")->assertNotFound();
    }

    public function test_events_past_the_retention_are_pruned(): void
    {
        $row = fn (Carbon $at, string $key): PhrPatientAccessEvent => PhrPatientAccessEvent::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->viewer->id, 'kind' => 'viewed', 'resource_type' => 'allergies',
            'resource_id' => null, 'occurred_at' => $at, 'dedup_key' => hash('sha256', $key),
        ]);
        $row(now()->subDays(366), 'old');
        $kept = $row(now()->subDays(364), 'kept');

        $this->artisan('phr:access-events:prune')->assertSuccessful();
        $this->assertSame([$kept->id], PhrPatientAccessEvent::query()->pluck('id')->all());

        config(['phr.access_event_retention_days' => 30]);
        $this->artisan('phr:access-events:prune')->assertSuccessful();
        $this->assertSame(0, PhrPatientAccessEvent::query()->count());
    }

    public function test_the_prune_is_scheduled_daily_through_the_uptime_wrapper(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(static fn ($event): bool => str_contains((string) $event->command, 'phr:access-events:prune'));
        $this->assertCount(1, $events);
        $this->assertStringContainsString('phr:uptime:run-task', (string) $events->first()?->command);
        $this->assertSame('0 0 * * *', $events->first()?->expression);
        $this->assertSame('phr:access-events:prune', UptimeJobCatalog::scheduledCommand('phr:access-events:prune'));
        $script = (string) file_get_contents(base_path('.github/scripts/verify-phr-candidate.sh'));
        $this->assertStringContainsString("'phr:access-events:prune'", $script);
    }

    public function test_deleting_the_patient_removes_its_events_and_backups_leave_them_out(): void
    {
        $this->actingAs($this->viewer)->getJson("/api/phr/patients/{$this->patient->id}/allergies")->assertOk();
        $other = $this->patient($this->owner);
        $this->grant($other, $this->viewer, PhrPatientUserAccess::LEVEL_VIEWER);
        $this->getJson("/api/phr/patients/{$other->id}/allergies")->assertOk();
        $this->assertSame(2, PhrPatientAccessEvent::query()->count());

        $this->assertArrayHasKey('phr_patient_access_events', PhrNativeBackupCatalog::excluded());
        $this->assertArrayNotHasKey('phr_patient_access_events', PhrNativeBackupCatalog::included());

        $this->actingAs($this->owner);
        $preview = $this->getJson("/api/phr/data-hub/patients/{$this->patient->id}/deletion-preview")->assertOk();
        $this->assertSame(1, $preview->json('deletion_preview.record_counts.phr_patient_access_events'));
        // Someone opening the patient after the preview does not change what the owner confirmed.
        $this->actingAs($this->viewer)->getJson("/api/phr/patients/{$this->patient->id}")->assertOk();
        $this->assertSame(3, PhrPatientAccessEvent::query()->count());
        $this->actingAs($this->owner)->deleteJson("/api/phr/patients/{$this->patient->id}", [
            'confirmation' => 'DELETE',
            'preview_digest' => (string) $preview->json('deletion_preview.preview_digest'),
            'acknowledge_active_shares' => true,
        ])->assertSuccessful();

        $this->assertSame([$other->id], PhrPatientAccessEvent::query()->pluck('patient_id')->all());
    }

    public function test_every_recorded_route_exists_and_takes_the_patient(): void
    {
        foreach (PhrPatientAccessRecorder::READ_ROUTES as $name => [$kind, $type, $parameter]) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, "{$name} is not a route.");
            $this->assertContains('GET', $route->methods(), "{$name} is not a read.");
            $this->assertContains('patient', $route->parameterNames(), "{$name} has no {patient}.");
            if ($parameter !== null) {
                $this->assertContains($parameter, $route->parameterNames(), "{$name} has no {{$parameter}}.");
            }
            $this->assertContains($kind, PhrPatientAccessEvent::KINDS);
            $this->assertStringStartsNotWith('api/v1', $route->uri(), "{$name} is a connected-app route, audited on its own.");
            $this->assertContains('web', $route->gatherMiddleware(), "{$name} is not in the web group.");
            $this->assertNotSame('', $type);
        }
    }

    /** @return list<array{0: int|null, 1: string, 2: string|null, 3: int|null}> */
    private function events(): array
    {
        return PhrPatientAccessEvent::query()->orderBy('id')->get()
            ->map(static fn (PhrPatientAccessEvent $event): array => [$event->user_id, $event->kind, $event->resource_type, $event->resource_id])
            ->all();
    }

    private function patient(User $owner): PhrPatient
    {
        $patient = PhrPatient::query()->create(['owner_user_id' => $owner->id, 'display_name' => 'Synthetic Patient']);
        $this->grant($patient, $owner, PhrPatientUserAccess::LEVEL_OWNER);

        return $patient;
    }

    private function grant(PhrPatient $patient, User $user, string $level): void
    {
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id, 'user_id' => $user->id, 'access_level' => $level,
            'granted_by_user_id' => $patient->owner_user_id, 'granted_at' => now(),
        ]);
    }

    private function document(?PhrPatient $patient = null, ?User $owner = null): PhrDocument
    {
        $patient ??= $this->patient;
        $owner ??= $this->owner;
        $path = "source/synthetic-{$patient->id}.pdf";
        Storage::disk(PhrDocument::STORAGE_DISK)->put($path, '%PDF-1.4 synthetic');

        return PhrDocument::query()->create([
            'patient_id' => $patient->id, 'user_id' => $owner->id, 'uploaded_by_user_id' => $owner->id,
            'title' => 'Synthetic PDF', 'document_type' => 'lab_report', 'original_filename' => 'synthetic.pdf',
            'storage_disk' => PhrDocument::STORAGE_DISK, 'storage_path' => $path, 'mime_type' => 'application/pdf',
            'byte_size' => strlen('%PDF-1.4 synthetic'), 'file_hash' => hash('sha256', '%PDF-1.4 synthetic'), 'source' => 'manual_upload',
        ]);
    }

    private function readyExport(int $id): void
    {
        $path = "patients/{$this->patient->id}/exports/synthetic.zip";
        Storage::disk('phr_exports')->put($path, 'synthetic zip');
        PhrExport::query()->whereKey($id)->update([
            'status' => PhrExport::STATUS_READY, 'storage_disk' => 'phr_exports', 'storage_path' => $path,
            'filename' => 'synthetic.zip', 'expires_at' => now()->addDay(),
        ]);
    }
}
