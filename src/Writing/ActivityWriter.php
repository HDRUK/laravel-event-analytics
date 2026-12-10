<?php

namespace Hdruk\EventAnalytics\Writing;

use Hdruk\EventAnalytics\Tracking\PendingEvent;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Spatie\Activitylog\Contracts\Activity;

/**
 * Writes one row through Spatie's activity() builder: the only code that touches Spatie.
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
}
