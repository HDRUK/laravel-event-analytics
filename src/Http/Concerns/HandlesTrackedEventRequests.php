<?php

namespace Hdruk\EventAnalytics\Http\Concerns;

use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Http\UndefinedRoute;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Illuminate\Http\Request;
use Throwable;

/**
 * What the package's two routes share: which events may be sent over HTTP, and how a tracking
 * failure is answered. Everything is resolved from the current container on each call, as
 * Laravel keeps a controller instance on its route, which under Octane outlives the request.
 */
trait HandlesTrackedEventRequests
{
    /**
     * The event, if it may be sent over HTTP: registered, an interaction event, and enabled
     * (the settings repository's override if it has one, otherwise the config's value).
     *
     * @throws TrackingFailedException when the settings repository fails
     */
    private function findEventSendableOverHttp(mixed $key): ?EventDefinition
    {
        $registry = app(EventRegistry::class);
        if (! is_string($key) || ! $registry->has($key)) {
            return null;
        }

        $definition = $registry->get($key);
        if ($definition->channel !== Channel::Interaction) {
            return null;
        }

        try {
            $enabled = app(EventSettingsRepository::class)->get($definition->key)->enabledFor($definition);
        } catch (Throwable $e) {
            throw new TrackingFailedException($definition->key, TrackStatus::Skipped, TrackReason::GateError, $e::class);
        }

        return $enabled ? $definition : null;
    }

    /**
     * Reports a tracking failure, never with its cause (whose message can hold input), and
     * answers with the undefined-route 404.
     */
    private function reportFailureAsNotFound(Request $request, TrackingFailedException $e): never
    {
        report(new TrackingFailedException($e->key, $e->status, $e->reason, $e->causeClass));

        UndefinedRoute::abort($request);
    }
}
