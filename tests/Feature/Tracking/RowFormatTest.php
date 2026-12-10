<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Carbon\CarbonImmutable;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\Enquiry;
use Hdruk\EventAnalytics\Tests\Fixtures\TappingDataset;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tests\Fixtures\UuidDataset;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Facades\LogBatch;

/**
 * Every activity_log column, for each default event: the row format reports depend on. A change
 * here changes what reports see.
 */
final class RowFormatTest extends TrackingTestCase
{
    private const NOW = '2026-06-01 12:00:00';

    /** The default events the stub ships disabled, switched on for these tests. */
    private const DISABLED_BY_DEFAULT = ['clicks.clicked_internal_link', 'forms.submitted', 'searches.filtered'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::NOW);
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_a_subjects_tap_activity_hook_neither_runs_nor_reloads_the_subject(): void
    {
        $this->publishDefaults();
        $dataset = TappingDataset::create();
        $selects = 0;
        DB::listen(function (QueryExecuted $query) use (&$selects): void {
            $selects += str_starts_with(strtolower($query->sql), 'select') ? 1 : 0;
        });

        $this->tracker()->custom('enquiries', 'submitted', $dataset);
        $selectsWhileTracking = $selects;

        $this->assertSame(['enquiry_submitted', 0], [$this->row()->description, $selectsWhileTracking]);
    }

    public function test_a_host_batch_never_reaches_the_packages_rows(): void
    {
        $this->publishDefaults();

        LogBatch::startBatch();
        activity()->log('host_row');
        $this->tracker()->track('pages.viewed', ['path' => '/']);
        LogBatch::endBatch();

        [$hostRow, $packageRow] = $this->rows();
        $this->assertNotNull($hostRow->batch_uuid);
        $this->assertNull($packageRow->batch_uuid);
    }

    public function test_the_signed_in_user_is_never_added_by_spatie_when_the_causer_is_off(): void
    {
        $this->publishDefaults(['global.attribution_enabled' => false]);
        $this->actingAs(User::create());

        $this->tracker()->track('pages.viewed', ['path' => '/']);

        $this->assertSame([null, null], [$this->row()->causer_type, $this->row()->causer_id]);
    }

    public function test_created_at_is_stored_in_the_apps_timezone(): void
    {
        // In summer London is UTC+1, so 11:00 UTC is stored as 12:00, matching the host's rows.
        config(['app.timezone' => 'Europe/London']);
        $this->publishDefaults();

        $this->tracker()->track('pages.viewed', ['path' => '/'], null, ['created_at' => CarbonImmutable::parse('2026-06-01 11:00:00', 'UTC')]);

        $this->assertSame(['2026-06-01 12:00:00', '2026-06-01 12:00:00'], [$this->row()->created_at, $this->row()->updated_at]);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_pages_viewed(): void
    {
        $this->publishDefaults();
        $user = $this->signIn();

        $this->tracker()->track('pages.viewed', ['path' => '/datasets']);

        $this->assertRow('pages', 'viewed', 'page_viewed', null, $user, ['path' => '/datasets']);
    }

    public function test_clicks_clicked_referral_link(): void
    {
        $this->publishDefaults();
        $user = $this->signIn();
        $properties = ['destination' => 'gateway', 'destination_url' => 'https://example.org/dataset/1', 'source_path' => '/about'];

        $this->tracker()->track('clicks.clicked_referral_link', $properties);

        $this->assertRow('clicks', 'clicked_referral_link', 'click_clicked_referral_link', null, $user, $properties);
    }

    public function test_users_created(): void
    {
        $this->publishDefaults();
        $user = User::create();

        $this->tracker()->created('users', $user);

        $this->assertRow('users', 'created', 'user_created', $user, null, []);
    }

    public function test_enquiries_submitted(): void
    {
        $this->publishDefaults();
        $user = $this->signIn();
        $enquiry = Enquiry::create();

        $this->tracker()->custom('enquiries', 'submitted', $enquiry);

        $this->assertRow('enquiries', 'submitted', 'enquiry_submitted', $enquiry, $user, []);
    }

    public function test_clicks_clicked_internal_link(): void
    {
        $this->publishDefaults();
        $user = $this->signIn();
        $properties = ['destination_path' => '/datasets/1', 'source_path' => '/'];

        $this->tracker()->track('clicks.clicked_internal_link', $properties);

        $this->assertRow('clicks', 'clicked_internal_link', 'click_clicked_internal_link', null, $user, $properties);
    }

    public function test_forms_submitted(): void
    {
        $this->publishDefaults();
        $user = $this->signIn();

        $this->tracker()->track('forms.submitted', ['form' => 'data_access_request']);

        $this->assertRow('forms', 'submitted', 'form_submitted', null, $user, ['form' => 'data_access_request']);
    }

    public function test_searches_filtered(): void
    {
        $this->publishDefaults();
        $user = $this->signIn();

        $this->tracker()->track('searches.filtered', ['filter_keys' => ['publisher', 'year']]);

        $this->assertRow('searches', 'filtered', 'search_filtered', null, $user, ['filter_keys' => ['publisher', 'year']]);
    }

    public function test_an_events_own_description_replaces_the_rule(): void
    {
        $this->publishDefaults([], ['pages.viewed' => ['description' => 'dataset_page_viewed']]);

        $this->tracker()->track('pages.viewed', ['path' => '/']);

        $this->assertSame('dataset_page_viewed', $this->row()->description);
    }

    public function test_a_created_at_option_is_stored_as_given(): void
    {
        $this->publishDefaults();

        $this->tracker()->track('pages.viewed', ['path' => '/'], null, ['created_at' => CarbonImmutable::parse('2026-05-31 08:30:15', 'UTC')]);

        $this->assertSame(['2026-05-31 08:30:15', '2026-05-31 08:30:15'], [$this->row()->created_at, $this->row()->updated_at]);
    }

    public function test_a_subject_with_a_string_key_is_stored_by_that_key(): void
    {
        Schema::create('uuid_datasets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->timestamps();
        });
        $this->publishDefaults();
        $dataset = UuidDataset::create();

        $this->tracker()->custom('enquiries', 'submitted', $dataset);

        $this->assertSame([$dataset->getMorphClass(), $dataset->getKey()], [$this->row()->subject_type, $this->row()->subject_id]);
    }

    public function test_the_result_holds_the_written_rows_id(): void
    {
        $this->publishDefaults();

        $result = $this->tracker()->track('pages.viewed', ['path' => '/']);

        $this->assertSame($this->row()->id, $result->activityId);
    }

    /**
     * The stub's events, every one switched on, with the fixture subjects enum.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<string, array<string, mixed>>  $eventChanges
     */
    private function publishDefaults(array $changes = [], array $eventChanges = []): void
    {
        $enabled = array_fill_keys(self::DISABLED_BY_DEFAULT, ['enabled' => true]);

        $this->publishWith(['strict' => true, 'subjects' => TrackingSubject::class, ...$changes], [...$enabled, ...$eventChanges]);
    }

    private function signIn(): User
    {
        $user = User::create();
        $this->actingAs($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function assertRow(string $logName, string $event, string $description, User|Dataset|Enquiry|null $subject, ?User $causer, array $properties): void
    {
        $row = (array) $this->row();
        unset($row['id']);

        $this->assertSame([
            'log_name' => $logName,
            'description' => $description,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'causer_type' => $causer?->getMorphClass(),
            'causer_id' => $causer?->getKey(),
            'properties' => json_encode($properties),
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'event' => $event,
            'batch_uuid' => null,
        ], $row);
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
