<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Schemas\EmptySchema;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\Enquiry;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\ModelChangeSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Validation\ValidationException;

/**
 * What only some verbs do, and the subject check's messages. That every verb (and not track() or
 * custom()) checks its subject, and runs the same steps as every other entry point, is in
 * EntryPointsTest.
 */
final class VerbMethodsTest extends TrackingTestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_a_subject_for_a_log_name_with_no_subjects_case_throws_naming_the_case_in_strict_mode(): void
    {
        $this->publishEvents();

        try {
            $this->tracker()->created('enquiries', Enquiry::create());
            $this->fail('A subject with no matching subjects case should throw in strict mode.');
        } catch (ValidationException $e) {
            $this->assertSame(['subject' => ['A "enquiries" event takes no subject: the subjects enum has no "enquiry" case.']], $e->errors());
        }
    }

    public function test_any_subject_throws_saying_no_enum_is_configured_when_subjects_is_null_in_strict_mode(): void
    {
        $this->publishEvents(['subjects' => null]);

        try {
            $this->tracker()->created('users', User::create());
            $this->fail('A subject with no subjects enum should throw in strict mode.');
        } catch (ValidationException $e) {
            $this->assertSame(['subject' => ['A "users" event takes no subject: no subjects enum is configured.']], $e->errors());
        }
    }

    public function test_viewed_without_a_subject_is_not_checked(): void
    {
        // viewed() is the only verb whose subject is optional. enquiries names no subjects case,
        // but without a subject there is nothing to check.
        $this->publishEvents();

        $this->assertSame(TrackStatus::Written, $this->tracker()->viewed('enquiries')->status);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_updated_stores_the_before_and_after_values(): void
    {
        $this->publishEvents();

        $this->tracker()->updated('datasets', Dataset::create(), ['title' => 'Old', 'tags' => ['a']], ['title' => 'New', 'tags' => ['a', 'b']]);

        $this->assertSame(
            ['before' => ['title' => 'Old', 'tags' => ['a']], 'after' => ['title' => 'New', 'tags' => ['a', 'b']]],
            json_decode($this->row()->properties, true),
        );
    }

    public function test_viewed_takes_properties(): void
    {
        $this->publishEvents();

        $this->tracker()->viewed('datasets', null, ['after' => ['page' => 2]]);

        $this->assertSame(['after' => ['page' => 2]], json_decode($this->row()->properties, true));
    }

    /**
     * The events these tests send, in strict mode, with the fixture subjects enum.
     *
     * @param  array<string, mixed>  $changes
     */
    private function publishEvents(array $changes = []): void
    {
        $events = [
            'datasets.viewed' => ['schema' => ModelChangeSchema::class],
            'datasets.updated' => ['schema' => ModelChangeSchema::class],
            'enquiries.viewed' => ['schema' => EmptySchema::class],
            'enquiries.created' => ['schema' => EmptySchema::class],
            'users.created' => ['schema' => EmptySchema::class],
        ];

        $this->publishWith(['strict' => true, 'subjects' => TrackingSubject::class, 'events' => $events, ...$changes]);
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
