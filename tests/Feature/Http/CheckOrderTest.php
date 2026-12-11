<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Http;

use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Hdruk\EventAnalytics\Tests\Fixtures\Auth\NewUserEachCallResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\Auth\ThrowingUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\Http\DisabledMidRequestSettings;
use Hdruk\EventAnalytics\Tests\Fixtures\Http\SwitchedOffMidRequestGate;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The order of the checks after the envelope: `requires_auth` (401), the subject (404),
 * `ability` (404 with a subject, 403 without), then the properties, inside track(). Each step
 * hides what a later one would reveal: a 401 never says whether a record exists, and a caller
 * who may not send the event never sees the schema's messages.
 */
final class CheckOrderTest extends EndpointTestCase
{
    private const ABILITY = 'track-collection-click';

    /** An ID no dataset has. */
    private const MISSING_ID = 999;

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_signed_out_on_a_requires_auth_event_gets_401_even_for_a_missing_subject(): void
    {
        $this->withSubjectEvent(eventChanges: ['requires_auth' => true]);

        $this->sendWithSubject(self::MISSING_ID)->assertUnauthorized();
    }

    public function test_signed_out_on_a_requires_auth_event_gets_401_not_422_for_invalid_properties(): void
    {
        $this->withSubjectEvent(eventChanges: ['requires_auth' => true]);

        $this->sendWithSubject(Dataset::create()->getKey(), ['source_path' => '//evil.example.org'])->assertUnauthorized();
    }

    public function test_signed_in_a_missing_subject_gets_404(): void
    {
        $this->withSubjectEvent(eventChanges: ['requires_auth' => true]);
        $this->actingAs(User::create());

        $this->sendWithSubject(self::MISSING_ID)->assertNotFound();
        $this->assertSame([], $this->rows());
    }

    public function test_a_failed_ability_on_an_existing_subject_gets_the_same_404_as_a_missing_record(): void
    {
        $this->withSubjectEvent(eventChanges: ['requires_auth' => true, 'ability' => self::ABILITY]);
        Gate::define(self::ABILITY, fn (User $user, Dataset $dataset): bool => false);
        $this->actingAs(User::create());

        $forbidden = $this->sendWithSubject(Dataset::create()->getKey());
        $missing = $this->sendWithSubject(self::MISSING_ID);

        $forbidden->assertNotFound();
        $this->assertSame($missing->getContent(), $forbidden->getContent());
        $this->assertSame([], $this->rows());
    }

    public function test_a_failed_ability_with_no_subject_gets_403(): void
    {
        $this->withSubjectEvent(eventChanges: ['ability' => self::ABILITY]);
        Gate::define(self::ABILITY, fn (User $user, ?Dataset $dataset = null): bool => false);
        $this->actingAs(User::create());

        $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'properties' => self::SUBJECT_PROPERTIES])->assertForbidden();
        $this->assertSame([], $this->rows());
    }

    public function test_a_failed_ability_on_an_existing_subject_hides_invalid_properties(): void
    {
        $this->withSubjectEvent(eventChanges: ['ability' => self::ABILITY]);
        Gate::define(self::ABILITY, fn (User $user, Dataset $dataset): bool => false);
        $this->actingAs(User::create());

        $this->sendWithSubject(Dataset::create()->getKey(), ['source_path' => '//evil.example.org'])->assertNotFound();
    }

    #[DataProvider('strictModes')]
    public function test_invalid_properties_from_an_allowed_caller_get_the_same_422_in_both_modes(bool $strict): void
    {
        $this->publishWith(['strict' => $strict]);

        $this->assertRejected(
            $this->sendEnvelope(['event' => self::EVENT, 'properties' => ['path' => '//evil.example.org']]),
            ['properties.path' => ['The path must be a path starting with a single /, with no query string, fragment or spaces, of at most 2048 characters.']],
        );
    }

    #[DataProvider('strictModes')]
    public function test_a_settings_driver_error_gets_404_and_is_reported(bool $strict): void
    {
        // No tracked_event_settings table exists, so every lookup fails.
        $this->publishWith(['strict' => $strict, 'settings.driver' => DatabaseEventSettingsRepository::class]);

        $this->assertHidden($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]));
        $this->assertReportedOnce('Tracking "'.self::EVENT.'" ended Skipped(gate_error), caused by '.QueryException::class.'.');
    }

    #[DataProvider('strictModes')]
    public function test_a_sync_write_error_gets_404_and_is_reported(bool $strict): void
    {
        $this->publishWith(['strict' => $strict]);
        Schema::drop('activity_log');

        $this->assertHidden($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]));
        $this->createActivityLogTable();
        $this->assertReportedOnce('Tracking "'.self::EVENT.'" ended Failed(write_error), caused by '.QueryException::class.'.');
    }

    #[DataProvider('strictModes')]
    public function test_a_subject_lookup_error_gets_404_and_is_reported(bool $strict): void
    {
        // Stands in for an ID the database rejects for the key column, as PostgreSQL does for
        // text on an integer key, or for the database being unavailable.
        $this->withSubjectEvent(['strict' => $strict]);
        Schema::drop('datasets');

        $this->assertHidden($this->sendWithSubject(self::MISSING_ID));
        $this->assertReportedOnce('Tracking "'.self::SUBJECT_EVENT.'" ended Failed(invalid_subject), caused by '.QueryException::class.'.');
    }

    #[DataProvider('strictModes')]
    public function test_a_user_resolver_error_gets_404_and_is_reported_without_a_key(bool $strict): void
    {
        $this->publishWith(['strict' => $strict, 'http.user_resolver' => ThrowingUserResolver::class]);

        $this->assertHidden($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]));
        $this->assertReportedOnce('Tracking over HTTP ended Skipped(gate_error), caused by RuntimeException.');
    }

    public function test_tracking_switched_off_during_the_request_gets_404(): void
    {
        $this->publishWith(['global.driver' => SwitchedOffMidRequestGate::class]);

        $this->assertHidden($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]));
        $this->assertSame(2, SwitchedOffMidRequestGate::$checks);
    }

    public function test_an_event_disabled_during_the_request_gets_the_unknown_event_422(): void
    {
        $this->publishWith(['settings.driver' => DisabledMidRequestSettings::class]);

        $this->assertRejected($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]), ['event' => ['The selected event is invalid.']]);
        $this->assertSame(2, DisabledMidRequestSettings::$lookups);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_a_signed_in_caller_passing_the_ability_on_a_subject_writes_the_row(): void
    {
        $this->withSubjectEvent(eventChanges: ['requires_auth' => true, 'ability' => self::ABILITY]);
        Gate::define(self::ABILITY, fn (User $user, Dataset $dataset): bool => true);
        $user = User::create();
        $this->actingAs($user);
        $dataset = Dataset::create();

        $this->sendWithSubject($dataset->getKey())->assertCreated();

        $row = $this->row();
        $this->assertSame([Dataset::class, $dataset->getKey(), User::class, $user->getKey()], [$row->subject_type, $row->subject_id, $row->causer_type, $row->causer_id]);
    }

    public function test_the_causer_is_the_user_the_checks_ran_for(): void
    {
        // The tracker must store the user the endpoint resolved, not resolve one again.
        $this->publishWith(['http.user_resolver' => NewUserEachCallResolver::class]);

        $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES])->assertCreated();

        $this->assertSame(User::query()->min('id'), $this->row()->causer_id);
    }

    public function test_an_anonymous_caller_may_send_an_event_without_requires_auth(): void
    {
        $this->withSubjectEvent();

        $this->sendWithSubject(Dataset::create()->getKey())->assertCreated();

        $this->assertNull($this->row()->causer_id);
    }

    /**
     * Sends SUBJECT_EVENT about the dataset with this ID.
     *
     * @param  array<string, mixed>  $properties
     */
    private function sendWithSubject(int $id, array $properties = self::SUBJECT_PROPERTIES): TestResponse
    {
        return $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'subject' => ['type' => 'dataset', 'id' => $id], 'properties' => $properties]);
    }
}
