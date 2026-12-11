<?php

namespace Hdruk\EventAnalytics\Http\Controllers;

use BackedEnum;
use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Export\SchemaExporter;
use Hdruk\EventAnalytics\Http\Requests\TrackedEventRequest;
use Hdruk\EventAnalytics\Http\UndefinedRoute;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Hdruk\EventAnalytics\Tracking\TrackResult;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use JsonException;
use Throwable;

/**
 * `POST tracked_events`: interaction events sent by front-end servers. After
 * EnsureTrackingEnabled, each request goes through these steps in order, and the first that
 * fails decides the response:
 *
 * 1. the body cap (413), before anything reads the body;
 * 2. the user, from the ResolvesTrackingUser class;
 * 3. the rate limit, keyed by that user, else the client IP (429);
 * 4. decoding, with the depth limit, and sanitising (422);
 * 5. the envelope (422);
 * 6. `requires_auth` (401);
 * 7. the subject, by its route key (404);
 * 8. `ability` (404 with a subject, the same as a missing record; 403 without);
 * 9. the tracker, which validates the properties (422) and writes the row (201, or 202 for a
 *    deferred or queued write).
 *
 * Each check hides what a later one would reveal: a 401 never says whether a record exists, and
 * a caller who may not send the event never sees the schema's messages. Every 404 is the host's
 * undefined-route response, and a tracking failure is reported, never a 500, in strict mode too.
 * Per-request objects (the registry, exporter, resolver, sanitiser, limiter and gate) come from
 * the current container, as Laravel keeps a controller instance on its route, which under Octane
 * outlives the request.
 */
final class TrackedEventController
{
    public function __construct(
        private readonly TrackedEventRequest $envelope,
        private readonly EventTracker $tracker,
    ) {}

    /**
     * Tracks one interaction event sent over HTTP.
     */
    public function httpTrack(Request $request): JsonResponse
    {
        $this->ensureWithinBodyCap($request);
        $user = $this->resolveTrackingUser($request);
        $this->enforceRateLimit($request, $user);
        $input = $this->decodeAndSanitiseBody($request);

        try {
            $sendable = $this->findEventSendableOverHttp($input['event'] ?? null);
        } catch (TrackingFailedException $e) {
            UndefinedRoute::afterFailure($request, $e);
        }

        ['definition' => $definition, 'subject' => $subject, 'properties' => $properties] = $this->envelope->validate($input, $sendable);

        $this->ensureSignedInIfRequired($definition, $user);
        $record = $this->findSubjectRecord($request, $definition, $subject);
        $this->ensureAbilityAllows($request, $definition, $user, $record);

        try {
            $result = $this->tracker->track($definition->key, $properties, $record, ['causer' => $user]);
        } catch (TrackingFailedException $e) {
            UndefinedRoute::afterFailure($request, $e);
        }

        return $this->responseForResult($request, $result);
    }

    /**
     * 413 when the body is over `http.max_body_bytes`: checked on Content-Length first, so an
     * oversize body is never read, then on the body itself.
     */
    private function ensureWithinBodyCap(Request $request): void
    {
        $max = ConfigDefaults::positiveInt('http.max_body_bytes');
        $length = $request->headers->get('Content-Length');

        if (is_numeric($length) && $length > $max || strlen($request->getContent()) > $max) {
            abort(413);
        }
    }

    /**
     * The resolver's user. A resolver error is a driver error: reported (with no event key, as
     * the body hasn't been read) and answered with the undefined-route 404.
     */
    private function resolveTrackingUser(Request $request): ?Authenticatable
    {
        try {
            return app(ResolvesTrackingUser::class)->user($request);
        } catch (Throwable $e) {
            UndefinedRoute::afterFailure($request, new TrackingFailedException(null, TrackStatus::Skipped, TrackReason::GateError, $e::class));
        }
    }

    /**
     * 429 once the user (or, for no user, the client IP) has made `http.rate_limit_per_minute`
     * requests in the last minute.
     */
    private function enforceRateLimit(Request $request, ?Authenticatable $user): void
    {
        $limiter = app(RateLimiter::class);
        $key = 'event-analytics:tracked_events:'.($user === null ? 'ip:'.$request->ip() : 'user:'.$user->getAuthIdentifier());

        if ($limiter->tooManyAttempts($key, ConfigDefaults::positiveInt('http.rate_limit_per_minute'))) {
            throw new ThrottleRequestsException('Too Many Attempts.', headers: ['Retry-After' => $limiter->availableIn($key)]);
        }

        $limiter->hit($key);
    }

    /**
     * The body decoded and sanitised. Anything other than a JSON object within the depth limit is
     * a 422; malformed JSON is also logged at debug level, without the body.
     *
     * @return array<array-key, mixed>
     *
     * @throws ValidationException
     */
    private function decodeAndSanitiseBody(Request $request): array
    {
        $depth = ConfigDefaults::positiveInt('http.max_json_depth');

        try {
            // PHP counts the values inside the deepest object as a level of their own.
            $body = json_decode($request->getContent(), true, $depth + 1, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            $message = match ($e->getCode()) {
                JSON_ERROR_DEPTH => "The request body must be nested at most $depth levels deep.",
                JSON_ERROR_UTF8 => 'The request body must be valid UTF-8.',
                default => 'The request body must be valid JSON.',
            };
            Log::debug('Rejected a tracked event: '.lcfirst($message));

            throw ValidationException::withMessages(['body' => $message]);
        }

        if (! TrackedEventRequest::isJsonObject($body)) {
            throw ValidationException::withMessages(['body' => 'The request body must be a JSON object.']);
        }

        $envelope = array_intersect_key($body, array_flip(TrackedEventRequest::KEYS));

        return array_replace($body, app(SanitisesInput::class)->sanitise($envelope));
    }

    /**
     * The event, if it may be sent over HTTP: registered, and listed by the schema route (an
     * interaction event that is enabled).
     *
     * @throws TrackingFailedException when the settings repository fails
     */
    private function findEventSendableOverHttp(mixed $key): ?EventDefinition
    {
        $definition = is_string($key) ? app(EventRegistry::class)->all()[$key] ?? null : null;

        return $definition !== null && app(SchemaExporter::class)->eventShouldBeExported($definition) ? $definition : null;
    }

    /**
     * 401 when the event has `requires_auth` and no user was resolved.
     */
    private function ensureSignedInIfRequired(EventDefinition $definition, ?Authenticatable $user): void
    {
        if ($definition->requiresAuth && $user === null) {
            abort(401);
        }
    }

    /**
     * The subject's record, looked up by its route key; null when the request names no subject,
     * and the undefined-route 404 when the record doesn't exist. A query error, such as an ID the
     * database rejects for the key column's type, is reported without its message, which holds
     * the ID, and gets the same 404.
     *
     * @param  array{type: TrackableSubject&BackedEnum, id: int|string}|null  $subject
     */
    private function findSubjectRecord(Request $request, EventDefinition $definition, ?array $subject): ?Model
    {
        if ($subject === null) {
            return null;
        }

        $model = $subject['type']->modelClass();

        try {
            $record = (new $model)->resolveRouteBinding($subject['id']);
        } catch (QueryException $e) {
            UndefinedRoute::afterFailure($request, new TrackingFailedException($definition->key, TrackReason::InvalidSubject->status(), TrackReason::InvalidSubject, $e::class));
        }

        return $record instanceof Model ? $record : UndefinedRoute::abort($request);
    }

    /**
     * 404 (the same as a missing record) when the event's ability fails for a subject; 403 when
     * it fails with none.
     */
    private function ensureAbilityAllows(Request $request, EventDefinition $definition, ?Authenticatable $user, ?Model $record): void
    {
        if ($definition->ability === null || app(Gate::class)->forUser($user)->allows($definition->ability, $record)) {
            return;
        }

        $record === null ? abort(403) : UndefinedRoute::abort($request);
    }

    /**
     * @throws ValidationException
     */
    private function responseForResult(Request $request, TrackResult $result): JsonResponse
    {
        return match (true) {
            $result->status === TrackStatus::Written => new JsonResponse(['status' => 'written'], 201),
            $result->status === TrackStatus::Deferred, $result->status === TrackStatus::Queued => new JsonResponse(['status' => 'accepted'], 202),
            $result->reason === TrackReason::InvalidProperties => throw ValidationException::withMessages($result->errors ?? []),
            $result->reason === TrackReason::DisabledEvent => throw TrackedEventRequest::noSuchEvent(),
            default => UndefinedRoute::abort($request),
        };
    }
}
