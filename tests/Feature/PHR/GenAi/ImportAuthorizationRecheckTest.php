<?php

namespace Tests\Feature\PHR\GenAi;

use App\GenAiProcessor\Jobs\ParseImportJob;
use App\GenAiProcessor\Mail\GenAiJobCompleteMail;
use App\GenAiProcessor\Mail\GenAiJobDeferredMail;
use App\GenAiProcessor\Models\GenAiImportJob;
use App\Models\PhrDocument;
use App\Models\PhrPatient;
use App\Models\PhrPatientUserAccess;
use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsApiImports;
use Tests\TestCase;

/**
 * An import on the built-in AI path runs after it was requested, up to a day after when the
 * quota is spent. What allowed it is asked again before the document is sent to the
 * provider, and again before the results are kept and mailed.
 */
final class ImportAuthorizationRecheckTest extends TestCase
{
    use BuildsApiImports;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        Bus::fake();
        Mail::fake();
    }

    /** @return array<string, array{Closure(User, PhrPatient, PhrDocument): mixed}> */
    public static function losses(): array
    {
        $grant = static fn (User $uploader, PhrPatient $patient) => PhrPatientUserAccess::query()
            ->where('patient_id', $patient->id)->where('user_id', $uploader->id);

        return [
            'the uploader can no longer sign in' => [static fn (User $uploader) => $uploader->fresh()?->forceFill(['user_role' => ''])->save()],
            'the grant is revoked' => [static fn (User $uploader, PhrPatient $patient) => $grant($uploader, $patient)->delete()],
            'the grant is lowered to viewing' => [static fn (User $uploader, PhrPatient $patient) => $grant($uploader, $patient)->update(['access_level' => PhrPatientUserAccess::LEVEL_VIEWER])],
            'the document is deleted' => [static fn (User $uploader, PhrPatient $patient, PhrDocument $document) => $document->fresh()?->delete()],
        ];
    }

    /** @param  Closure(User, PhrPatient, PhrDocument): mixed  $lose */
    #[DataProvider('losses')]
    public function test_an_import_deferred_to_the_next_day_is_not_sent_once_access_ended(Closure $lose): void
    {
        [$uploader, $patient, $document, $job] = $this->sharedApiImport();
        $this->fakeImportProvider();
        config()->set('genai.daily_request_limit', 0);
        (new ParseImportJob($job->id))->handle();
        $this->assertSame('queued_tomorrow', $job->refresh()->status);
        Mail::assertSent(GenAiJobDeferredMail::class, 1);
        Http::assertNothingSent();

        $lose($uploader, $patient, $document);
        config()->set('genai.daily_request_limit', 500);
        $this->travel(1)->days();
        $this->artisan('genai:requeue-stale')->assertSuccessful();
        $this->assertSame('pending', $job->refresh()->status);
        (new ParseImportJob($job->id))->handle();

        Http::assertNothingSent();
        $this->assertCancelled($job);
        Mail::assertSentCount(1);
    }

    /** @param  Closure(User, PhrPatient, PhrDocument): mixed  $lose */
    #[DataProvider('losses')]
    public function test_results_are_neither_kept_nor_mailed_when_access_ends_while_the_provider_works(Closure $lose): void
    {
        [$uploader, $patient, $document, $job] = $this->sharedApiImport();
        $this->fakeImportProvider(static fn () => $lose($uploader, $patient, $document));

        (new ParseImportJob($job->id))->handle();

        Http::assertSent(static fn (Request $request): bool => str_ends_with($request->url(), '/v1/messages'));
        $this->assertCancelled($job);
        Mail::assertNothingSent();
    }

    /** @param  Closure(User, PhrPatient, PhrDocument): mixed  $lose */
    #[DataProvider('losses')]
    public function test_an_unreadable_answer_is_not_kept_when_access_ended_while_the_provider_worked(Closure $lose): void
    {
        [$uploader, $patient, $document, $job] = $this->sharedApiImport();
        $this->fakeImportProvider(static fn () => $lose($uploader, $patient, $document), 'Synthetic unreadable answer');

        (new ParseImportJob($job->id))->handle();

        $this->assertCancelled($job);
        Mail::assertNothingSent();
    }

    /** Access ends after the answer was accepted, so only the check under locks can see it. */
    public function test_results_are_not_kept_when_access_ends_just_before_they_are_written(): void
    {
        [$uploader, $patient, , $job] = $this->sharedApiImport();
        $this->fakeImportProvider();
        $revoked = false;
        DB::listen(static function (QueryExecuted $query) use ($uploader, $patient, &$revoked): void {
            if (! $revoked && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'raw_response')) {
                $revoked = true;
                PhrPatientUserAccess::query()->where('patient_id', $patient->id)->where('user_id', $uploader->id)->delete();
            }
        });

        (new ParseImportJob($job->id))->handle();

        $this->assertTrue($revoked);
        $this->assertCancelled($job);
        Mail::assertNothingSent();
    }

    public function test_an_import_by_someone_who_still_has_access_is_processed_and_mailed(): void
    {
        [$uploader, , , $job] = $this->sharedApiImport();
        $this->fakeImportProvider();

        (new ParseImportJob($job->id))->handle();

        $this->assertSame('parsed', $job->refresh()->status);
        $this->assertSame(1, $job->results()->count());
        Mail::assertSent(GenAiJobCompleteMail::class, static fn (GenAiJobCompleteMail $mail): bool => $mail->hasTo($uploader->email));
    }

    private function assertCancelled(GenAiImportJob $job): void
    {
        $job->refresh();
        $this->assertSame('failed', $job->status);
        $this->assertSame('Processing was cancelled because access or source state changed.', $job->error_message);
        $this->assertNull($job->raw_response);
        $this->assertSame(0, (int) $job->retry_count, 'Someone who still has access can run it again.');
        $this->assertSame(0, $job->results()->count());
        Mail::assertNotSent(GenAiJobCompleteMail::class);
    }
}
