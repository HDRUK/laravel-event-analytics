<?php

namespace Hdruk\EventAnalytics\Writing;

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Jobs\WriteTrackedEvent;
use Hdruk\EventAnalytics\Tracking\PendingEvent;
use Hdruk\EventAnalytics\Tracking\TrackResult;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Spatie\Activitylog\Contracts\Activity;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Writes rows in their write mode (now, after the response, or on the queue), each through
 * Spatie's activity() builder: the only code that touches Spatie.
 *
 * The row is exactly the PendingEvent. The writer sets the subject and causer columns from it
 * (even when null, replacing the causer Spatie adds by default) without loading either model, and
 * clears the batch UUID Spatie copies from any LogBatch the host has open. Because neither model
 * is loaded, a subject's tapActivity() hook doesn't run and description placeholders such as
 * `:causer.name` are left as they are.
 */
final class ActivityWriter
{
    /**
     * Writes the row in the event's own write mode, or the configured one when it has none.
     * Once the response has been sent (from middleware), `defer` writes at once: there is
     * nothing left to wait for.
     *
     * @throws Throwable when a `sync` write or a `queue` dispatch fails, for the caller to handle
     */
    public function writeWithMode(PendingEvent $event, ?WriteMode $mode, bool $responseSent): TrackResult
    {
        return match ($mode ?? ConfigDefaults::read('write_mode')) {
            WriteMode::Defer => $responseSent ? $this->writeNow($event) : $this->defer($event),
            WriteMode::Queue => $this->queue($event),
            default => $this->writeNow($event),
        };
    }

    /**
     * @return int the new row's ID
     *
     * @throws RuntimeException when no row is written
     */
    public function write(PendingEvent $event): int
    {
        $activity = activity($event->logName)
            ->event($event->event)
            ->tap(function (Activity $activity) use ($event): void {
                if (! $activity instanceof Model) {
                    throw new RuntimeException('The activitylog activity model must be an Eloquent model.');
                }

                // Checked before the insert: a row written and then failed would be written again
                // by each retry of a queued write.
                if (! $activity->getIncrementing() || $activity->getKeyType() !== 'int') {
                    throw new RuntimeException('The activitylog activity model must have auto-incrementing integer keys.');
                }

                // Stored in the app's timezone, as the host's other timestamps are.
                $createdAt = $event->createdAt->setTimezone(config('app.timezone'));

                $activity->forceFill([
                    'subject_type' => $event->subjectType,
                    'subject_id' => $event->subjectId,
                    'causer_type' => $event->causerType,
                    'causer_id' => $event->causerId,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                    'batch_uuid' => null,
                ]);
                $activity->setRelation('subject', null);
                $activity->setRelation('causer', null);
            })
            ->withProperties($event->properties)
            ->log($event->description);

        $id = $activity instanceof Model ? $activity->getKey() : null;
        if (! is_int($id)) {
            throw new RuntimeException('Spatie activitylog wrote no row.');
        }

        return $id;
    }

    private function writeNow(PendingEvent $event): TrackResult
    {
        return new TrackResult(TrackStatus::Written, activityId: $this->write($event));
    }

    /**
     * Writes the row after the response is sent, even a 4xx or 5xx one, or once a command or job
     * finishes. A write error then has no caller to go to, so it is reported, even in strict mode.
     */
    private function defer(PendingEvent $event): TrackResult
    {
        defer(function () use ($event): void {
            try {
                $this->write($event);
            } catch (Throwable $e) {
                report(new TrackingFailedException($event->key(), TrackStatus::Failed, TrackReason::WriteError, $e::class));
            }
        })->always();

        return new TrackResult(TrackStatus::Deferred);
    }

    /**
     * Dispatches the job on the configured connection and queue (null: the host's defaults), from
     * the current container, as the writer may outlive the one it was built with under Octane.
     */
    private function queue(PendingEvent $event): TrackResult
    {
        $connection = ConfigDefaults::read('queue.connection');
        $queue = ConfigDefaults::read('queue.name');

        app(Dispatcher::class)->dispatch(
            (new WriteTrackedEvent($event))
                ->onConnection(is_string($connection) ? $connection : null)
                ->onQueue(is_string($queue) ? $queue : null),
        );

        return new TrackResult(TrackStatus::Queued);
    }
}
