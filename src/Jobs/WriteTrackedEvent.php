<?php

namespace Hdruk\EventAnalytics\Jobs;

use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Tracking\PendingEvent;
use Hdruk\EventAnalytics\Writing\ActivityWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Throwable;

/**
 * Writes a queued event's row from the scalars captured when the call was made, so the row is the
 * same whenever the job runs, even if the subject has since been deleted.
 *
 * A failed write is retried after the backoff without being reported. Only the last failure is
 * reported, once, as a TrackingFailedException that names the cause's class but holds no values:
 * the worker would otherwise report every attempt's exception, whose SQL bindings hold the
 * properties. The job is then failed with that same exception.
 *
 * On Laravel's sync connection the job runs inside the call and a release does nothing, so its
 * first failure is its last: it is reported and failed at once.
 */
final class WriteTrackedEvent implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /** @var list<positive-int> seconds before the second and third attempts, read by retryOrFail() */
    public array $backoff = [5, 30];

    public function __construct(public readonly PendingEvent $event) {}

    public function handle(ActivityWriter $writer): void
    {
        try {
            $writer->write($this->event);
        } catch (Throwable $e) {
            $this->retryOrFail($e);
        }
    }

    /**
     * Releases the job for its next attempt after the backoff, or, after the last attempt or on
     * the sync connection, reports the failure and fails the job.
     */
    private function retryOrFail(Throwable $e): void
    {
        if ($this->attempts() < $this->tries && ! $this->job instanceof SyncJob) {
            // Not releaseUsingBackoff(), which Laravel 12 doesn't have. $tries is one more than the
            // delays, so every retry has one.
            $this->release($this->backoff[$this->attempts() - 1] ?? 0);

            return;
        }

        $failure = new TrackingFailedException("{$this->event->logName}.{$this->event->event}", TrackStatus::Failed, TrackReason::WriteError, $e::class);
        report($failure);
        $this->fail($failure);
    }
}
