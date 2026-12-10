<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Writing;

use Carbon\CarbonImmutable;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\TrackingTestCase;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tracking\PendingEvent;
use Hdruk\EventAnalytics\Writing\ActivityWriter;

/**
 * The writer on its own, for what config validation already rules out before a row reaches it.
 */
final class ActivityWriterTest extends TrackingTestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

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
