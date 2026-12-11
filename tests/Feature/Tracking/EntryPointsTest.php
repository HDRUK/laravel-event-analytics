<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Closure;
use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Exceptions\UnknownEventException;
use Hdruk\EventAnalytics\Settings\DatabaseEventSettingsRepository;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\Enquiry;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\RequiredChangeSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Hdruk\EventAnalytics\Tracking\TrackResult;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every entry point (track(), custom() and the five verbs) runs the same steps, in the same order,
 * with the same outcomes. Each test runs once per entry point, so one that drifts from the others
 * fails on its own. The steps' details are tested once, through one entry point, in the other
 * tracking tests.
 *
 * Only the verbs check the subject against the log name; track() and custom() never do.
 */
final class EntryPointsTest extends TrackingTestCase
{
    /** The log name whose `subjects` case is `user`, mapping to Fixtures\User. */
    private const USERS = 'users';

    /** A log name with no `subjects` case. */
    private const ENQUIRIES = 'enquiries';

    /** A log name with no events. */
    private const UNKNOWN = 'unknowns';

    /** The event track() and custom() send. */
    private const CUSTOM_EVENT = 'exported';

    private const VERBS = ['viewed', 'created', 'updated', 'deleted', 'restored'];

    private const VALID_CHANGE = ['name' => 'new'];

    /** Fails RequiredChangeSchema: `after` is required and must not be empty. */
    private const INVALID_CHANGE = [];

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
    }

    /**
     * Each entry point as a call taking the log name, the subject and the `after` change.
     *
     * @return iterable<string, array{0: Closure(EventTracker, string, Model, array<string, mixed>): TrackResult}>
     */
    public static function entryPoints(): iterable
    {
        foreach (self::calls() as $name => [$call]) {
            yield $name => [$call];
        }
    }

    /**
     * Each entry point's call, and whether it checks the subject (the verbs only).
     *
     * @return iterable<string, array{0: Closure(EventTracker, string, Model, array<string, mixed>): TrackResult, 1: bool}>
     */
    public static function subjectChecks(): iterable
    {
        yield from self::calls();
    }

    /**
     * @return array<string, array{0: Closure(EventTracker, string, Model, array<string, mixed>): TrackResult, 1: bool}>
     */
    private static function calls(): array
    {
        return [
            'track' => [fn (EventTracker $tracker, string $logName, Model $subject, array $after): TrackResult => $tracker->track("$logName.".self::CUSTOM_EVENT, ['after' => $after], $subject), false],
            'custom' => [fn (EventTracker $tracker, string $logName, Model $subject, array $after): TrackResult => $tracker->custom($logName, self::CUSTOM_EVENT, $subject, ['after' => $after]), false],
            'viewed' => [fn (EventTracker $tracker, string $logName, Model $subject, array $after): TrackResult => $tracker->viewed($logName, $subject, ['after' => $after]), true],
            'created' => [fn (EventTracker $tracker, string $logName, Model $subject, array $after): TrackResult => $tracker->created($logName, $subject, ['after' => $after]), true],
            'updated' => [fn (EventTracker $tracker, string $logName, Model $subject, array $after): TrackResult => $tracker->updated($logName, $subject, [], $after), true],
            'deleted' => [fn (EventTracker $tracker, string $logName, Model $subject, array $after): TrackResult => $tracker->deleted($logName, $subject, ['after' => $after]), true],
            'restored' => [fn (EventTracker $tracker, string $logName, Model $subject, array $after): TrackResult => $tracker->restored($logName, $subject, ['after' => $after]), true],
        ];
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    #[DataProvider('entryPoints')]
    public function test_an_invalid_config_throws_even_when_tracking_is_off(Closure $call): void
    {
        $this->publishEvents(['global.tracking_enabled' => false, 'write_mode' => 'sync']);

        $this->expectException(InvalidConfigException::class);

        $call($this->tracker(), self::USERS, User::create(), self::VALID_CHANGE);
    }

    #[DataProvider('entryPoints')]
    public function test_tracking_off_skips_before_checking_the_event_properties_or_subject(Closure $call): void
    {
        $this->publishEvents(['strict' => true, 'global.tracking_enabled' => false]);

        $this->assertResult(TrackStatus::Skipped, TrackReason::DisabledGlobally, $call($this->tracker(), self::USERS, Dataset::create(), self::INVALID_CHANGE));
        $this->assertResult(TrackStatus::Skipped, TrackReason::DisabledGlobally, $call($this->tracker(), self::UNKNOWN, Dataset::create(), self::VALID_CHANGE));
        Exceptions::assertNothingReported();
    }

    #[DataProvider('entryPoints')]
    public function test_an_unknown_event_fails_and_is_reported(Closure $call): void
    {
        $this->publishEvents(['strict' => false]);

        $this->assertResult(TrackStatus::Failed, TrackReason::UnknownEvent, $call($this->tracker(), self::UNKNOWN, User::create(), self::VALID_CHANGE));
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->reason === TrackReason::UnknownEvent);
    }

    #[DataProvider('entryPoints')]
    public function test_an_unknown_event_throws_in_strict_mode(Closure $call): void
    {
        $this->publishEvents(['strict' => true]);

        $this->expectException(UnknownEventException::class);

        $call($this->tracker(), self::UNKNOWN, User::create(), self::VALID_CHANGE);
    }

    #[DataProvider('entryPoints')]
    public function test_a_disabled_event_skips_before_checking_the_properties_or_subject(Closure $call): void
    {
        $this->publishEvents(['strict' => true], array_fill_keys(self::keys(self::USERS), ['enabled' => false]));

        $this->assertResult(TrackStatus::Skipped, TrackReason::DisabledEvent, $call($this->tracker(), self::USERS, Dataset::create(), self::INVALID_CHANGE));
        Exceptions::assertNothingReported();
    }

    #[DataProvider('entryPoints')]
    public function test_invalid_properties_fail_with_their_errors_and_are_reported(Closure $call): void
    {
        $this->publishEvents(['strict' => false]);

        $result = $call($this->tracker(), self::USERS, User::create(), self::INVALID_CHANGE);

        $this->assertResult(TrackStatus::Failed, TrackReason::InvalidProperties, $result);
        $this->assertSame(['properties.after'], array_keys($result->errors ?? []));
        $this->assertSame([], $this->rows());
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->reason === TrackReason::InvalidProperties);
    }

    #[DataProvider('entryPoints')]
    public function test_invalid_properties_throw_in_strict_mode(Closure $call): void
    {
        $this->publishEvents(['strict' => true]);

        $this->expectException(ValidationException::class);

        $call($this->tracker(), self::USERS, User::create(), self::INVALID_CHANGE);
    }

    #[DataProvider('subjectChecks')]
    public function test_a_subject_of_the_wrong_class_fails_for_a_verb_only(Closure $call, bool $checksSubject): void
    {
        $this->publishEvents(['strict' => false]);

        $result = $call($this->tracker(), self::USERS, Dataset::create(), self::VALID_CHANGE);

        $this->assertSubjectChecked($checksSubject, $result);
    }

    #[DataProvider('subjectChecks')]
    public function test_a_subject_of_the_wrong_class_throws_on_the_subject_key_in_strict_mode_for_a_verb_only(Closure $call, bool $checksSubject): void
    {
        $this->publishEvents(['strict' => true]);

        try {
            $result = $call($this->tracker(), self::USERS, Dataset::create(), self::VALID_CHANGE);
            $this->assertFalse($checksSubject, 'A verb given a subject of the wrong class should throw in strict mode.');
            $this->assertSame(TrackStatus::Written, $result->status);
        } catch (ValidationException $e) {
            $this->assertTrue($checksSubject, 'Only a verb checks its subject.');
            $this->assertSame(['subject' => ['The subject of a "users" event must be a '.User::class.'.']], $e->errors());
        }
    }

    #[DataProvider('subjectChecks')]
    public function test_a_subject_for_a_log_name_with_no_subjects_case_fails_for_a_verb_only(Closure $call, bool $checksSubject): void
    {
        $this->publishEvents(['strict' => false]);

        $this->assertSubjectChecked($checksSubject, $call($this->tracker(), self::ENQUIRIES, Enquiry::create(), self::VALID_CHANGE));
    }

    #[DataProvider('subjectChecks')]
    public function test_any_subject_fails_for_a_verb_only_when_subjects_is_null(Closure $call, bool $checksSubject): void
    {
        $this->publishEvents(['strict' => false, 'subjects' => null]);

        $this->assertSubjectChecked($checksSubject, $call($this->tracker(), self::USERS, User::create(), self::VALID_CHANGE));
    }

    #[DataProvider('entryPoints')]
    public function test_a_settings_driver_error_skips_the_event_and_is_reported(Closure $call): void
    {
        $this->publishEvents(['strict' => false, 'settings.driver' => DatabaseEventSettingsRepository::class]);

        $this->assertResult(TrackStatus::Skipped, TrackReason::GateError, $call($this->tracker(), self::USERS, User::create(), self::VALID_CHANGE));
        $this->assertSame([], $this->rows());
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->reason === TrackReason::GateError);
    }

    #[DataProvider('entryPoints')]
    public function test_a_write_error_fails_and_is_reported(Closure $call): void
    {
        $this->publishEvents(['strict' => false]);
        Schema::drop('activity_log');

        $this->assertResult(TrackStatus::Failed, TrackReason::WriteError, $call($this->tracker(), self::USERS, User::create(), self::VALID_CHANGE));
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->reason === TrackReason::WriteError);
    }

    #[DataProvider('entryPoints')]
    public function test_attribution_off_writes_no_causer(Closure $call): void
    {
        $this->publishEvents(['global.attribution_enabled' => false]);
        $this->actingAs(User::create());

        $call($this->tracker(), self::USERS, User::create(), self::VALID_CHANGE);

        $this->assertSame([null, null], [$this->row()->causer_type, $this->row()->causer_id]);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    #[DataProvider('entryPoints')]
    public function test_properties_from_server_code_are_never_sanitised(Closure $call): void
    {
        // Server code is trusted: its properties are validated, not sanitised. Only HTTP input is.
        $this->publishEvents(['strict' => true]);
        $sanitiser = Mockery::spy(SanitisesInput::class);
        $this->app->instance(SanitisesInput::class, $sanitiser);

        $result = $call($this->tracker(), self::USERS, User::create(), self::VALID_CHANGE);

        $this->assertSame(TrackStatus::Written, $result->status);
        $sanitiser->shouldNotHaveReceived('sanitise');
    }

    #[DataProvider('entryPoints')]
    public function test_a_valid_call_writes_its_event_with_the_subject_and_the_signed_in_causer(Closure $call): void
    {
        $this->publishEvents(['strict' => true]);
        $causer = User::create();
        $this->actingAs($causer);
        $subject = User::create();

        $result = $call($this->tracker(), self::USERS, $subject, self::VALID_CHANGE);

        $this->assertSame([TrackStatus::Written, $this->row()->id], [$result->status, $result->activityId]);
        $row = $this->row();
        $event = $row->event;
        $this->assertContains($event, [...self::VERBS, self::CUSTOM_EVENT]);
        $this->assertSame(
            [self::USERS, 'user_'.$event, $subject->getMorphClass(), $subject->getKey(), $causer->getMorphClass(), $causer->getKey()],
            [$row->log_name, $row->description, $row->subject_type, $row->subject_id, $row->causer_type, $row->causer_id],
        );
        $this->assertSame(self::VALID_CHANGE, json_decode($row->properties, true)['after']);
    }

    /**
     * Every verb and the custom event, for the users and enquiries log names, with
     * RequiredChangeSchema and the fixture subjects enum.
     *
     * @param  array<string, mixed>  $changes
     * @param  array<string, array<string, mixed>>  $eventChanges
     */
    private function publishEvents(array $changes = [], array $eventChanges = []): void
    {
        $events = array_fill_keys([...self::keys(self::USERS), ...self::keys(self::ENQUIRIES)], ['schema' => RequiredChangeSchema::class]);

        $this->publishWith(['subjects' => TrackingSubject::class, 'events' => $events, ...$changes], $eventChanges);
    }

    /**
     * The event keys of a log name: one per verb, and the custom event.
     *
     * @return list<string>
     */
    private static function keys(string $logName): array
    {
        return array_map(fn (string $event): string => "$logName.$event", [...self::VERBS, self::CUSTOM_EVENT]);
    }

    /**
     * A verb fails on the subject, with no `errors` (they are only for invalid properties); any
     * other entry point writes the row.
     */
    private function assertSubjectChecked(bool $checksSubject, TrackResult $result): void
    {
        if (! $checksSubject) {
            $this->assertResult(TrackStatus::Written, null, $result);

            return;
        }

        $this->assertResult(TrackStatus::Failed, TrackReason::InvalidSubject, $result);
        $this->assertNull($result->errors);
    }

    private function assertResult(TrackStatus $status, ?TrackReason $reason, TrackResult $result): void
    {
        $this->assertSame([$status, $reason], [$result->status, $result->reason]);
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
