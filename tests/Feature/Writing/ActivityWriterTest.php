<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Writing;

use Carbon\CarbonImmutable;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\TrackingTestCase;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tests\Fixtures\UuidActivity;
use Hdruk\EventAnalytics\Tracking\PendingEvent;
use Hdruk\EventAnalytics\Writing\ActivityWriter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The writer on its own, for what config validation already rules out before a row reaches it.
 */
final class ActivityWriterTest extends TrackingTestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_an_activity_model_without_integer_keys_is_a_write_error_before_any_row_is_written(): void
    {
        // A row written and then failed would be written again by each retry of a queued write.
        $this->publishWith(['strict' => false]);
        config(['activitylog.activity_model' => UuidActivity::class]);
        Schema::drop('activity_log');
        Schema::create('activity_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->nullableMorphs('subject', 'subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer', 'causer');
            $table->json('properties')->nullable();
            $table->uuid('batch_uuid')->nullable();
            $table->timestamps();
        });

        $result = $this->tracker()->track('pages.viewed', ['path' => '/datasets']);

        $this->assertResult(TrackStatus::Failed, TrackReason::WriteError, $result);
        $this->assertSame([], $this->rows());
    }

    public function test_spatie_placeholders_never_read_the_signed_in_user_or_the_subject(): void
    {
        // Config validation rejects such a description; the writer still never loads either model,
        // so Spatie can't fill :causer.* from the user it adds by default, or :subject.* at all.
        $this->actingAs(User::create());
        $dataset = Dataset::create();

        (new ActivityWriter)->write(new PendingEvent(
            logName: 'datasets',
            event: 'viewed',
            description: ':causer.id :subject.id',
            properties: [],
            subjectType: $dataset->getMorphClass(),
            subjectId: $dataset->getKey(),
            causerType: null,
            causerId: null,
            createdAt: CarbonImmutable::now(),
        ));

        $this->assertSame([':causer.id :subject.id', null], [$this->row()->description, $this->row()->causer_id]);
    }
}
