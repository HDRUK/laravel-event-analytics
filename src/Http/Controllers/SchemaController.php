<?php

namespace Hdruk\EventAnalytics\Http\Controllers;

use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Export\SchemaExporter;
use Hdruk\EventAnalytics\Http\Concerns\HandlesTrackedEventRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GET {prefix}/tracked_events/schemas`: the exported events' schemas, for front-end servers.
 * EnsureTrackingEnabled and VerifyServerToken have run by the time it is reached. The
 * `event-analytics:export` command prints the same body.
 */
final class SchemaController
{
    use HandlesTrackedEventRequests;

    /**
     * Lists the interaction events that may be sent, with their exported schemas, encoded as
     * their version was. A settings-driver error is reported, and answered with the
     * undefined-route 404.
     */
    public function exportedSchemas(Request $request, SchemaExporter $exporter): JsonResponse
    {
        try {
            $payload = $exporter->payload();
        } catch (TrackingFailedException $e) {
            $this->reportFailureAsNotFound($request, $e);
        }

        return new JsonResponse($payload, options: SchemaExporter::JSON_FLAGS);
    }
}
