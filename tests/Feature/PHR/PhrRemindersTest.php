<?php

namespace Tests\Feature\PHR;

use App\Models\PhrImmunization;
use App\Models\PhrMedication;
use App\Models\PhrMedicationFill;
use App\Models\PhrOfficeVisit;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\PhrReminderState;
use App\Models\User;
use App\Support\AgentApi\AgentApiScopes;
use App\Support\PHR\PhrReviewStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\ConfiguresPassportKeys;
use Tests\TestCase;

/**
 * The Upcoming items (#491): computed from the record on every read, with a person's
 * snooze or dismissal kept beside it. Every value here is synthetic.
 */
final class PhrRemindersTest extends TestCase
{
    use ConfiguresPassportKeys;

    private User $owner;

    private PhrPatient $patient;

    private int $nextId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['phr.refill_reminder_lead_days' => 7, 'phr.refill_reminder_overdue_days' => 30]);
        $this->travelTo(Carbon::parse('2026-11-30 10:00:00'));
        $this->owner = $this->createUser();
        $this->patient = $this->patientOf($this->owner, 'Synthetic Reminder Patient');
    }

    public function test_a_refill_shows_from_the_lead_time_before_the_supply_runs_out(): void
    {
        $medication = $this->medication('Synthetic Statin');
        // 2026-11-05 + 30 days runs out 2026-12-05; shown from 2026-11-28.
        $fill = $this->fill($medication, '2026-11-05', 30, ['pharmacy_name' => 'Synthetic Pharmacy']);

        $this->actingAs($this->owner)->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('refill_lead_days', 7)
            ->assertJsonPath('hidden_count', 0)
            ->assertJsonPath('can_manage', true)
            ->assertExactJson([
                'reminders' => [[
                    'key' => 'refill-'.$fill->id,
                    'kind' => 'refill',
                    'title' => 'Refill Synthetic Statin',
                    'due_on' => '2026-12-05',
                    'remind_on' => '2026-11-28',
                    'due_in_days' => 5,
                    'status' => 'upcoming',
                    'state' => 'open',
                    'snoozed_until' => null,
                    'medication' => ['id' => $medication->id, 'name' => 'Synthetic Statin'],
                    'fill' => ['id' => $fill->id, 'filled_on' => '2026-11-05', 'days_supply' => 30, 'pharmacy_name' => 'Synthetic Pharmacy'],
                ]],
                'hidden_count' => 0,
                'as_of' => '2026-11-30',
                'refill_lead_days' => 7,
                'can_manage' => true,
            ]);

        // Before the lead time it is not yet upcoming.
        $this->travelTo(Carbon::parse('2026-11-27 23:00:00'));
        $this->assertSame([], $this->listed());

        // On the day it runs out, then past it until the overdue window closes.
        $this->travelTo(Carbon::parse('2026-12-05 08:00:00'));
        $this->assertSame([['due', 0]], $this->statuses());
        $this->travelTo(Carbon::parse('2027-01-04 08:00:00'));
        $this->assertSame([['overdue', -30]], $this->statuses());
        $this->travelTo(Carbon::parse('2027-01-05 08:00:00'));
        $this->assertSame([], $this->listed());
    }

    public function test_the_lead_time_is_configurable(): void
    {
        $this->fill($this->medication('Synthetic Inhaler'), '2026-11-01', 60);
        $this->assertSame([], $this->listed());

        config(['phr.refill_reminder_lead_days' => 31]);
        $this->assertSame(['2026-12-31'], array_column($this->listed(), 'due_on'));
        $this->assertSame(['2026-11-30'], array_column($this->listed(), 'remind_on'));
    }

    public function test_a_fill_without_a_days_supply_yields_nothing(): void
    {
        $this->fill($this->medication('Synthetic Ointment'), '2026-11-20', null);
        $this->fill($this->medication('Synthetic Drops'), '2026-11-20', 0);

        $this->assertSame([], $this->listed());
    }

    public function test_a_medication_that_has_ended_or_ends_by_the_due_date_yields_nothing(): void
    {
        $this->fill($this->medication('Synthetic Ended', ['ended_on' => '2026-11-20']), '2026-11-10', 21);
        $this->fill($this->medication('Synthetic Completed', ['status' => 'completed']), '2026-11-10', 21);
        $this->fill($this->medication('Synthetic Discontinued', ['status' => 'discontinued']), '2026-11-10', 21);
        $this->fill($this->medication('Synthetic Held', ['status' => 'on_hold']), '2026-11-10', 21);
        // The course ends the day the supply runs out: nothing left to refill.
        $this->fill($this->medication('Synthetic Course', ['ended_on' => '2026-12-01']), '2026-11-10', 21);
        // An end after the supply runs out leaves a refill to get.
        $this->fill($this->medication('Synthetic Long Course', ['ended_on' => '2027-03-01']), '2026-11-10', 21);

        $this->assertSame(['Refill Synthetic Long Course'], array_column($this->listed(), 'title'));
    }

    public function test_a_later_fill_replaces_the_earlier_one(): void
    {
        $refilled = $this->medication('Synthetic Refilled');
        $this->fill($refilled, '2026-11-01', 30);
        $later = $this->fill($refilled, '2026-11-25', 30);

        // A later fill that states no supply decides as well: nothing to remind of.
        $unknown = $this->medication('Synthetic Unknown Supply');
        $this->fill($unknown, '2026-11-01', 30);
        $this->fill($unknown, '2026-11-25', null);

        // Of two fills on one day, the last written decides.
        $sameDay = $this->medication('Synthetic Same Day');
        $this->fill($sameDay, '2026-11-02', 30);
        $sameDayLast = $this->fill($sameDay, '2026-11-02', 90);

        $listed = $this->listed();
        $this->assertSame([], array_values(array_filter($listed, static fn (array $item): bool => $item['medication']['id'] === $unknown->id)));
        $this->assertSame([], array_values(array_filter($listed, static fn (array $item): bool => $item['medication']['id'] === $sameDay->id)));
        $this->assertSame([], array_values(array_filter($listed, static fn (array $item): bool => $item['medication']['id'] === $refilled->id)));

        $this->travelTo(Carbon::parse('2026-12-20 09:00:00'));
        $this->assertSame(['refill-'.$later->id], array_column($this->listed(), 'key'));
        $this->travelTo(Carbon::parse('2027-01-25 09:00:00'));
        $this->assertSame(['refill-'.$sameDayLast->id], array_column($this->listed(), 'key'));
    }

    public function test_only_standing_records_count(): void
    {
        $medication = $this->medication('Synthetic Standing');
        $kept = $this->fill($medication, '2026-11-05', 30);
        // A later fill a person rejected, one deleted and one retracted do not replace it.
        $this->fill($medication, '2026-11-20', null, ['review_status' => PhrReviewStatus::REJECTED]);
        $this->fill($medication, '2026-11-21', null)->delete();
        $this->retract($this->fill($medication, '2026-11-22', null));
        $this->assertSame(['refill-'.$kept->id], array_column($this->listed(), 'key'));

        // Pending review still counts: it is the record as it stands.
        $pending = $this->fill($this->medication('Synthetic Pending', ['review_status' => PhrReviewStatus::PENDING]), '2026-11-05', 30, ['review_status' => PhrReviewStatus::PENDING]);
        $this->fill($this->medication('Synthetic Rejected', ['review_status' => PhrReviewStatus::REJECTED]), '2026-11-05', 30);
        $retracted = $this->medication('Synthetic Retracted');
        $this->fill($retracted, '2026-11-05', 30);
        $this->retract($retracted);
        $deleted = $this->medication('Synthetic Deleted');
        $this->fill($deleted, '2026-11-05', 30);
        $deleted->delete();
        // A fill linked to no medication follows no medication.
        $this->fill(null, '2026-11-05', 30);

        $this->assertEqualsCanonicalizing(['refill-'.$kept->id, 'refill-'.$pending->id], array_column($this->listed(), 'key'));
    }

    public function test_immunizations_and_visits_yield_nothing_since_the_record_states_no_next_date(): void
    {
        PhrImmunization::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'vaccine_name' => 'Synthetic Vaccine',
            'administered_on' => '2026-10-01', 'dose_number' => 1, 'series_doses' => 3,
        ]);
        PhrOfficeVisit::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $this->owner->id, 'visit_date' => '2026-11-01',
            'plan' => 'Synthetic plan: return in two weeks.',
        ]);

        $this->assertSame([], $this->listed());
    }

    public function test_a_snooze_hides_the_item_until_its_date_and_the_response_is_the_item_as_listed(): void
    {
        $medication = $this->medication('Synthetic Snoozed');
        $fill = $this->fill($medication, '2026-11-05', 30);
        $before = $this->rows($medication, $fill);

        $response = $this->actingAs($this->owner)->putJson($this->url('refill-'.$fill->id), ['status' => 'snoozed', 'snoozed_until' => '2026-12-03'])
            ->assertOk()
            ->assertJsonPath('reminder.state', 'snoozed')
            ->assertJsonPath('reminder.snoozed_until', '2026-12-03');
        $this->assertSame([], $this->listed());
        $this->actingAs($this->owner)->getJson($this->url())->assertJsonPath('hidden_count', 1);
        $hidden = $this->actingAs($this->owner)->getJson($this->url().'?include_hidden=1')->assertOk()->json('reminders');
        $this->assertSame([$response->json('reminder')], $hidden);

        // Snoozing never touches the record.
        $this->assertSame($before, $this->rows($medication, $fill));

        $this->travelTo(Carbon::parse('2026-12-03 07:00:00'));
        $this->assertSame([['refill-'.$fill->id, 'open', null]], array_map(static fn (array $item): array => [$item['key'], $item['state'], $item['snoozed_until']], $this->listed()));
    }

    public function test_a_dismissal_hides_the_item_until_it_is_brought_back_and_a_new_fill_starts_over(): void
    {
        $medication = $this->medication('Synthetic Dismissed');
        $fill = $this->fill($medication, '2026-11-05', 30);
        $before = $this->rows($medication, $fill);

        $this->actingAs($this->owner)->putJson($this->url('refill-'.$fill->id), ['status' => 'dismissed'])
            ->assertOk()->assertJsonPath('reminder.state', 'dismissed')->assertJsonPath('reminder.snoozed_until', null);
        $this->assertSame([], $this->listed());
        $this->assertDatabaseHas('phr_reminder_states', ['patient_id' => $this->patient->id, 'item_key' => 'refill-'.$fill->id, 'status' => 'dismissed']);
        $this->assertSame($before, $this->rows($medication, $fill));

        // A snooze replaces the dismissal; showing it again removes the stored state.
        $this->actingAs($this->owner)->putJson($this->url('refill-'.$fill->id), ['status' => 'snoozed', 'snoozed_until' => '2026-12-01'])->assertOk();
        $this->assertSame(1, PhrReminderState::query()->count());
        $this->actingAs($this->owner)->deleteJson($this->url('refill-'.$fill->id))
            ->assertOk()->assertJsonPath('reminder.state', 'open');
        $this->assertSame(0, PhrReminderState::query()->count());
        $this->assertSame(['refill-'.$fill->id], array_column($this->listed(), 'key'));

        // Dismissed again, then refilled: the next fill is a new item.
        $this->actingAs($this->owner)->putJson($this->url('refill-'.$fill->id), ['status' => 'dismissed'])->assertOk();
        $next = $this->fill($medication, '2026-12-04', 30);
        $this->travelTo(Carbon::parse('2026-12-30 09:00:00'));
        $this->assertSame(['refill-'.$next->id], array_column($this->listed(), 'key'));
    }

    public function test_a_decision_is_validated_and_names_a_current_item_of_this_patient(): void
    {
        $fill = $this->fill($this->medication('Synthetic Validated'), '2026-11-05', 30);
        $key = 'refill-'.$fill->id;
        $this->actingAs($this->owner);

        $this->putJson($this->url($key), ['status' => 'snoozed'])->assertUnprocessable()->assertJsonValidationErrors('snoozed_until');
        $this->putJson($this->url($key), ['status' => 'snoozed', 'snoozed_until' => '2026-11-30'])->assertUnprocessable()->assertJsonValidationErrors('snoozed_until');
        $this->putJson($this->url($key), ['status' => 'snoozed', 'snoozed_until' => '2028-01-01'])->assertUnprocessable()->assertJsonValidationErrors('snoozed_until');
        $this->putJson($this->url($key), ['status' => 'dismissed', 'snoozed_until' => '2026-12-10'])->assertUnprocessable()->assertJsonValidationErrors('snoozed_until');
        $this->putJson($this->url($key), ['status' => 'done'])->assertUnprocessable()->assertJsonValidationErrors('status');

        // A key the record does not yield: malformed, an unknown fill, a fill not yet due,
        // and another patient's fill.
        $this->putJson($this->url('refill-0'), ['status' => 'dismissed'])->assertNotFound();
        $this->putJson($this->url('refill-999999'), ['status' => 'dismissed'])->assertNotFound();
        $future = $this->fill($this->medication('Synthetic Not Yet'), '2026-11-29', 90);
        $this->putJson($this->url('refill-'.$future->id), ['status' => 'dismissed'])->assertNotFound();
        $stranger = $this->createUser();
        $other = $this->patientOf($stranger, 'Synthetic Other Patient');
        $theirs = $this->fill($this->medication('Synthetic Theirs', [], $other), '2026-11-05', 30, [], $other);
        $this->putJson($this->url('refill-'.$theirs->id), ['status' => 'dismissed'])->assertNotFound();

        $this->assertSame(0, PhrReminderState::query()->count());
    }

    public function test_a_viewer_reads_the_items_but_only_an_editor_decides_and_a_stranger_sees_nothing(): void
    {
        $fill = $this->fill($this->medication('Synthetic Shared'), '2026-11-05', 30);
        $viewer = $this->createUser();
        $manager = $this->createUser();
        $this->grant($viewer, PhrPatientUserAccess::LEVEL_VIEWER);
        $this->grant($manager, PhrPatientUserAccess::LEVEL_MANAGER);

        $this->actingAs($viewer)->getJson($this->url())->assertOk()->assertJsonPath('can_manage', false)->assertJsonCount(1, 'reminders');
        $this->actingAs($viewer)->putJson($this->url('refill-'.$fill->id), ['status' => 'dismissed'])->assertForbidden();
        $this->actingAs($viewer)->deleteJson($this->url('refill-'.$fill->id))->assertForbidden();

        $this->actingAs($manager)->putJson($this->url('refill-'.$fill->id), ['status' => 'dismissed'])->assertOk();
        // The dismissal is the patient's: everyone sharing it sees it.
        $this->actingAs($viewer)->getJson($this->url())->assertOk()->assertJsonCount(0, 'reminders')->assertJsonPath('hidden_count', 1);

        $stranger = $this->createUser();
        $this->actingAs($stranger)->getJson($this->url())->assertNotFound();
        $this->actingAs($stranger)->putJson($this->url('refill-'.$fill->id), ['status' => 'snoozed', 'snoozed_until' => '2026-12-10'])->assertNotFound();
        $this->assertSame('dismissed', PhrReminderState::query()->sole()->status);
    }

    public function test_a_decision_on_a_fill_deleted_since_it_was_read_is_refused(): void
    {
        $fill = $this->fill($this->medication('Synthetic Raced'), '2026-11-05', 30);
        // Another request deletes the fill right after this one first reads it.
        $done = false;
        PhrMedicationFill::retrieved(static function (Model $model) use (&$done, $fill): void {
            if ($done || (int) $model->getKey() !== $fill->id) {
                return;
            }
            $done = true;
            PhrMedicationFill::query()->whereKey($fill->id)->delete();
        });

        $this->actingAs($this->owner)->putJson($this->url('refill-'.$fill->id), ['status' => 'dismissed'])->assertNotFound();
        $this->assertTrue($done);
        $this->assertSame(0, PhrReminderState::query()->count());
    }

    public function test_a_decision_on_a_medication_ended_since_it_was_read_is_refused(): void
    {
        $medication = $this->medication('Synthetic Ended Meanwhile');
        $fill = $this->fill($medication, '2026-11-05', 30);
        $done = false;
        PhrMedicationFill::retrieved(static function (Model $model) use (&$done, $fill, $medication): void {
            if ($done || (int) $model->getKey() !== $fill->id) {
                return;
            }
            $done = true;
            PhrMedication::query()->whereKey($medication->id)->update(['status' => 'discontinued']);
        });

        $this->actingAs($this->owner)->putJson($this->url('refill-'.$fill->id), ['status' => 'dismissed'])->assertNotFound();
        $this->assertTrue($done);
        $this->assertSame(0, PhrReminderState::query()->count());
    }

    public function test_a_decision_on_a_fill_moved_to_another_medication_since_it_was_read_is_refused(): void
    {
        $medication = $this->medication('Synthetic Before The Move');
        $other = $this->medication('Synthetic After The Move');
        $fill = $this->fill($medication, '2026-11-05', 30);
        // Another request relinks the fill (as the fill form does) right after this one first
        // reads it, before it takes its locks: the medication it would lock is the old one.
        $done = false;
        PhrMedicationFill::retrieved(static function (Model $model) use (&$done, $fill, $other): void {
            if ($done || (int) $model->getKey() !== $fill->id) {
                return;
            }
            $done = true;
            PhrMedicationFill::query()->whereKey($fill->id)->update(['medication_id' => $other->id]);
        });

        $this->actingAs($this->owner)->putJson($this->url('refill-'.$fill->id), ['status' => 'dismissed'])->assertNotFound();
        $this->assertTrue($done);
        $this->assertSame(0, PhrReminderState::query()->count());
    }

    public function test_deleting_the_patient_removes_its_decisions(): void
    {
        $fill = $this->fill($this->medication('Synthetic Cascade'), '2026-11-05', 30);
        $this->actingAs($this->owner)->putJson($this->url('refill-'.$fill->id), ['status' => 'dismissed'])->assertOk();
        $other = $this->patientOf($this->owner, 'Synthetic Kept Patient');
        $kept = $this->fill($this->medication('Synthetic Kept', [], $other), '2026-11-05', 30, [], $other);
        $this->actingAs($this->owner)->putJson("/api/phr/patients/{$other->id}/reminders/refill-{$kept->id}", ['status' => 'dismissed'])->assertOk();

        DB::table('phr_patients')->where('id', $this->patient->id)->delete();

        $this->assertSame([$other->id], PhrReminderState::query()->pluck('patient_id')->all());
    }

    public function test_the_agent_lists_the_items_read_only_under_clinical_read(): void
    {
        $this->configurePassportKeys();
        $medication = $this->medication('Synthetic Agent Statin');
        $fill = $this->fill($medication, '2026-11-05', 30);
        $dismissed = $this->fill($this->medication('Synthetic Agent Dismissed'), '2026-11-06', 30);
        $this->actingAs($this->owner)->putJson($this->url('refill-'.$dismissed->id), ['status' => 'dismissed'])->assertOk();
        $browser = $this->actingAs($this->owner)->getJson($this->url().'?include_hidden=1')->json('reminders');
        $client = Client::query()->create([
            'name' => 'Synthetic Reminder Client', 'secret' => null, 'provider' => 'users',
            'redirect_uris' => ['https://client.example.test/callback'], 'grant_types' => ['authorization_code', 'refresh_token'], 'revoked' => false,
        ]);

        Passport::actingAs($this->owner, [AgentApiScopes::CLINICAL_READ], 'api', $client);
        $this->getJson("/api/v1/patients/{$this->patient->id}/reminders")
            ->assertOk()
            ->assertExactJson([
                'resource_type' => 'reminder',
                'patient_id' => $this->patient->id,
                'as_of' => '2026-11-30',
                'data' => [$browser[0]],
            ]);
        $this->assertSame('refill-'.$fill->id, $browser[0]['key']);
        $this->assertSame($browser, $this->getJson("/api/v1/patients/{$this->patient->id}/reminders?include_hidden=true")->assertOk()->json('data'));

        // Another person's patient is not found; a token without clinical:read is refused.
        $stranger = $this->patientOf($this->createUser(), 'Synthetic Stranger Patient');
        $this->getJson("/api/v1/patients/{$stranger->id}/reminders")->assertNotFound();
        Passport::actingAs($this->owner, [AgentApiScopes::DOCUMENTS_READ], 'api', $client);
        $this->getJson("/api/v1/patients/{$this->patient->id}/reminders")->assertForbidden()->assertJsonPath('operation', 'reminders.list');

        // Over MCP, through the same REST handler.
        Passport::actingAs($this->owner, [AgentApiScopes::MCP_USE, AgentApiScopes::CLINICAL_READ], 'api', $client);
        $session = (string) $this->mcp(null, 'initialize', [
            'protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'Synthetic', 'version' => '1.0.0'],
        ])->headers->get('Mcp-Session-Id');
        $result = $this->mcp($session, 'tools/call', ['name' => 'reminders.list', 'arguments' => ['patient_id' => $this->patient->id]])->json('result');
        $this->assertFalse($result['isError'] ?? false, json_encode($result) ?: '');
        $this->assertSame([$browser[0]], $result['structuredContent']['data']);
        $all = $this->mcp($session, 'tools/call', ['name' => 'reminders.list', 'arguments' => ['patient_id' => $this->patient->id, 'include_hidden' => true]])->json('result');
        $this->assertSame($browser, $all['structuredContent']['data']);
        /** @var list<array<string, mixed>> $tools */
        $tools = $this->mcp($session, 'tools/list', [], '/api/v1/mcp?toolsets=all')->json('result.tools');
        $tool = array_values(array_filter($tools, static fn (array $tool): bool => $tool['name'] === 'reminders.list'))[0];
        $this->assertTrue($tool['annotations']['readOnlyHint']);
    }

    /** @return list<array<string, mixed>> */
    private function listed(): array
    {
        return $this->actingAs($this->owner)->getJson($this->url())->assertOk()->json('reminders');
    }

    /** @return list<array{0: string, 1: int}> */
    private function statuses(): array
    {
        return array_map(static fn (array $item): array => [$item['status'], $item['due_in_days']], $this->listed());
    }

    private function url(?string $key = null): string
    {
        return "/api/phr/patients/{$this->patient->id}/reminders".($key === null ? '' : "/{$key}");
    }

    /** @return array<string, mixed> */
    private function rows(PhrMedication $medication, PhrMedicationFill $fill): array
    {
        return [
            'medication' => (array) DB::table('phr_medications')->where('id', $medication->id)->first(),
            'fill' => (array) DB::table('phr_medication_fills')->where('id', $fill->id)->first(),
        ];
    }

    /** The integration that wrote it withdraws it. */
    private function retract(Model $record): void
    {
        $record->newQuery()->whereKey($record->getKey())->update(['retracted_at' => now()]);
    }

    private function patientOf(User $owner, string $name): PhrPatient
    {
        $patient = PhrPatient::query()->create(['owner_user_id' => $owner->id, 'display_name' => $name, 'relationship' => 'self']);
        PhrPatientUserAccess::query()->create([
            'patient_id' => $patient->id, 'user_id' => $owner->id, 'access_level' => PhrPatientUserAccess::LEVEL_OWNER,
            'granted_by_user_id' => $owner->id, 'granted_at' => now(),
        ]);

        return $patient;
    }

    private function grant(User $user, string $level): void
    {
        PhrPatientUserAccess::query()->create([
            'patient_id' => $this->patient->id, 'user_id' => $user->id, 'access_level' => $level,
            'granted_by_user_id' => $this->owner->id, 'granted_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function medication(string $name, array $attributes = [], ?PhrPatient $patient = null): PhrMedication
    {
        $patient ??= $this->patient;

        return PhrMedication::factory()->create([
            'patient_id' => $patient->id, 'user_id' => $patient->owner_user_id, 'name' => $name,
            'started_on' => '2026-01-01', 'ended_on' => null, 'status' => 'active', 'review_status' => PhrReviewStatus::CONFIRMED,
            ...$attributes,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function fill(?PhrMedication $medication, string $filledOn, ?int $daysSupply, array $attributes = [], ?PhrPatient $patient = null): PhrMedicationFill
    {
        $patient ??= $this->patient;

        return PhrMedicationFill::factory()->create([
            'patient_id' => $patient->id, 'user_id' => $patient->owner_user_id, 'medication_id' => $medication?->id,
            'filled_on' => $filledOn, 'days_supply' => $daysSupply, 'review_status' => PhrReviewStatus::CONFIRMED,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return TestResponse<Response>
     */
    private function mcp(?string $session, string $method, array $params, string $path = '/api/v1/mcp'): TestResponse
    {
        $headers = ['Mcp-Protocol-Version' => '2025-06-18'];
        if ($session !== null) {
            $headers['Mcp-Session-Id'] = $session;
        }

        return $this->postJson($path, ['jsonrpc' => '2.0', 'id' => $this->nextId++, 'method' => $method, 'params' => $params], $headers)->assertOk();
    }
}
