<?php

namespace Hdruk\EventAnalytics\Tracking;

use BackedEnum;
use Carbon\CarbonImmutable;
use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Exceptions\UnknownEventException;
use Hdruk\EventAnalytics\Jobs\WriteTrackedEvent;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Settings\EventSettings;
use Hdruk\EventAnalytics\Writing\ActivityWriter;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\ActivityLogStatus;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Tracks events: every entry point runs the same steps, in this order.
 *
 * 1. The config must be published and valid, or InvalidConfigException is thrown whatever the
 *    switches say.
 * 2. The global switches: Spatie's logging (activitylog.enabled, or disabled at runtime), then
 *    the tracking gate.
 * 3. The event must be registered.
 * 4. The event's effective `enabled`, which reads the settings driver.
 * 5. The properties, then (verb methods only) the subject's class.
 * 6. The causer: global attribution, then the event's effective `track_causer`, then the
 *    `causer` option or the user the resolver finds for the current request.
 * 7. The write mode.
 * 8. The write.
 *
 * The switches come before validation, so an event that is switched off never reports or throws
 * for bad input. Bad input (steps 3 and 5) throws in strict mode and is otherwise reported and
 * returned as Failed. A driver error (steps 2, 4 and 6) is Skipped(gate_error) and a write error
 * is Failed(write_error): both are reported, or thrown in strict mode, as a
 * TrackingFailedException, which never holds a value.
 *
 * The tracker is a singleton, so it may outlive the container it was built with: under Octane each
 * request runs in its own copy of the application. What belongs to a request (the gate, the
 * settings repository, the user resolver, the request and the schema) is therefore resolved from
 * the current container on each call, never stored. The validator and the registry are one per
 * process by design, and the writer holds no state.
 */
final class EventTracker
{
    public function __construct(
        private readonly ConfigValidator $validator,
        private readonly EventRegistry $registry,
        private readonly ActivityWriter $writer,
    ) {}

    /**
     * Whether tracking is on for the whole app: Spatie's logging, then the tracking gate.
     * Every tracking call checks it first, and the package's routes before they run.
     *
     * Spatie's logging is off when `activitylog.enabled` is false or `activity()->disableLogging()`
     * was called; Spatie would refuse the write either way. Its status reads the config only when
     * first resolved, so the config is checked too.
     *
     * @throws InvalidConfigException
     * @throws Throwable when the gate's driver fails, for the caller to handle
     */
    public function trackingEnabled(): bool
    {
        $this->validator->ensureValid();

        return config('activitylog.enabled') !== false
            && ! $this->fromCurrentContainer(ActivityLogStatus::class)->disabled()
            && $this->fromCurrentContainer(TrackingGate::class)->trackingEnabled();
    }

    /**
     * Tracks an event by its key.
     *
     * `causer` replaces the user the resolver finds (null: no causer); it is stored only if it is an
     * Eloquent model. `created_at` defaults to now.
     *
     * @param  array<array-key, mixed>  $properties
     * @param  array{causer?: Authenticatable|null, created_at?: CarbonImmutable|null}  $options
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for a driver or write error
     */
    public function track(string $key, array $properties = [], ?Model $subject = null, array $options = []): TrackResult
    {
        return $this->process($key, $properties, $subject, $options, checkSubject: false);
    }

    /**
     * Checks an event and its properties as track() would, without checking any switch or writing
     * anything. The result has no causer.
     *
     * @param  array<array-key, mixed>  $properties
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException
     * @throws ValidationException keyed `properties.<path>`, or `properties` for the size limit
     */
    public function validate(string $key, array $properties = [], ?Model $subject = null): PendingEvent
    {
        // The registry validates the config before it reads an event.
        $definition = $this->registry->get($key);

        return $this->pendingEvent($definition, $this->validProperties($definition, $properties), $subject, null, null);
    }

    /**
     * @param  array<array-key, mixed>  $properties
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for a driver or write error
     */
    public function viewed(string $logName, ?Model $subject = null, array $properties = []): TrackResult
    {
        return $this->process("$logName.viewed", $properties, $subject, [], checkSubject: true);
    }

    /**
     * @param  array<array-key, mixed>  $properties
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for a driver or write error
     */
    public function created(string $logName, Model $subject, array $properties = []): TrackResult
    {
        return $this->process("$logName.created", $properties, $subject, [], checkSubject: true);
    }

    /**
     * Tracks a change, with the values before and after it as the properties.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for a driver or write error
     */
    public function updated(string $logName, Model $subject, array $before, array $after): TrackResult
    {
        return $this->process("$logName.updated", ['before' => $before, 'after' => $after], $subject, [], checkSubject: true);
    }

    /**
     * @param  array<array-key, mixed>  $properties
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for a driver or write error
     */
    public function deleted(string $logName, Model $subject, array $properties = []): TrackResult
    {
        return $this->process("$logName.deleted", $properties, $subject, [], checkSubject: true);
    }

    /**
     * @param  array<array-key, mixed>  $properties
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for a driver or write error
     */
    public function restored(string $logName, Model $subject, array $properties = []): TrackResult
    {
        return $this->process("$logName.restored", $properties, $subject, [], checkSubject: true);
    }

    /**
     * Tracks any other server event. Its subject isn't checked against the log name.
     *
     * @param  array<array-key, mixed>  $properties
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for a driver or write error
     */
    public function custom(string $logName, string $event, ?Model $subject = null, array $properties = []): TrackResult
    {
        return $this->process("$logName.$event", $properties, $subject, [], checkSubject: false);
    }

    /**
     * @param  array<array-key, mixed>  $properties
     * @param  array{causer?: Authenticatable|null, created_at?: CarbonImmutable|null}  $options
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for a driver or write error
     */
    private function process(string $key, array $properties, ?Model $subject, array $options, bool $checkSubject): TrackResult
    {
        $this->validator->ensureValid();

        try {
            if (! $this->trackingEnabled()) {
                return new TrackResult(TrackStatus::Skipped, TrackReason::DisabledGlobally);
            }
        } catch (Throwable $e) {
            return $this->failure($key, TrackStatus::Skipped, TrackReason::GateError, $e);
        }

        try {
            $definition = $this->registry->get($key);
        } catch (UnknownEventException $e) {
            return $this->invalidInput($key, TrackReason::UnknownEvent, $e);
        }

        try {
            $settings = $this->fromCurrentContainer(EventSettingsRepository::class)->get($definition->key);
        } catch (Throwable $e) {
            return $this->failure($key, TrackStatus::Skipped, TrackReason::GateError, $e);
        }

        if (! $settings->enabledFor($definition)) {
            return new TrackResult(TrackStatus::Skipped, TrackReason::DisabledEvent);
        }

        try {
            $validated = $this->validProperties($definition, $properties);
        } catch (ValidationException $e) {
            return $this->invalidInput($key, TrackReason::InvalidProperties, $e);
        }

        $subjectProblem = $checkSubject && $subject !== null ? $this->subjectProblem($definition->logName, $subject) : null;
        if ($subjectProblem !== null) {
            return $this->invalidInput($key, TrackReason::InvalidSubject, ValidationException::withMessages(['subject' => $subjectProblem]));
        }

        try {
            $causer = $this->causer($definition, $settings, $options);
        } catch (Throwable $e) {
            return $this->failure($key, TrackStatus::Skipped, TrackReason::GateError, $e);
        }

        $pending = $this->pendingEvent($definition, $validated, $subject, $causer, $options['created_at'] ?? null);

        try {
            return match ($definition->writeMode ?? ConfigDefaults::read('write_mode')) {
                WriteMode::Defer => $this->defer($key, $pending),
                WriteMode::Queue => $this->queue($pending),
                default => new TrackResult(TrackStatus::Written, activityId: $this->writer->write($pending)),
            };
        } catch (Throwable $e) {
            return $this->failure($key, TrackStatus::Failed, TrackReason::WriteError, $e);
        }
    }

    /**
     * Writes the row after the response is sent, even a 4xx or 5xx one, or once a command or job
     * finishes. A write error then has no caller to go to, so it is reported, even in strict mode.
     */
    private function defer(string $key, PendingEvent $pending): TrackResult
    {
        defer(function () use ($key, $pending): void {
            try {
                $this->writer->write($pending);
            } catch (Throwable $e) {
                report(new TrackingFailedException($key, TrackStatus::Failed, TrackReason::WriteError, $e::class));
            }
        })->always();

        return new TrackResult(TrackStatus::Deferred);
    }

    /**
     * Dispatches the job on the configured connection and queue (null: the host's defaults).
     */
    private function queue(PendingEvent $pending): TrackResult
    {
        $connection = ConfigDefaults::read('queue.connection');
        $queue = ConfigDefaults::read('queue.name');

        $this->fromCurrentContainer(Dispatcher::class)->dispatch(
            (new WriteTrackedEvent($pending))
                ->onConnection(is_string($connection) ? $connection : null)
                ->onQueue(is_string($queue) ? $queue : null),
        );

        return new TrackResult(TrackStatus::Queued);
    }

    /**
     * The properties the event's schema validates, with its errors keyed as the result holds them.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     *
     * @throws ValidationException keyed `properties.<path>`, or `properties` for the size limit
     */
    private function validProperties(EventDefinition $definition, array $properties): array
    {
        $maxBytes = $definition->maxPropertiesBytes ?? ConfigDefaults::positiveInt('max_properties_bytes');

        try {
            return $this->fromCurrentContainer($definition->schema)->validate($properties, $maxBytes);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            if ($errors === ['properties' => [strtr(Schema::TOO_LARGE, [':max' => $maxBytes])]]) {
                throw $e;
            }

            $keyed = [];
            foreach ($errors as $path => $messages) {
                $keyed["properties.$path"] = $messages;
            }

            throw ValidationException::withMessages($keyed);
        }
    }

    /**
     * Why a verb method's subject doesn't fit its log name, or null if it does: it must be an
     * instance of the model that the `subjects` case named by the singular log name maps to.
     *
     * @return non-empty-string|null
     */
    private function subjectProblem(string $logName, Model $subject): ?string
    {
        $subjects = ConfigDefaults::read('subjects');
        if (! is_a($subjects, BackedEnum::class, true)) {
            return "A \"$logName\" event takes no subject: no subjects enum is configured.";
        }

        $singular = Str::singular($logName);
        $case = $subjects::tryFrom($singular);
        if (! $case instanceof TrackableSubject) {
            return "A \"$logName\" event takes no subject: the subjects enum has no \"$singular\" case.";
        }

        $model = $case->modelClass();

        return $subject instanceof $model ? null : "The subject of a \"$logName\" event must be a $model.";
    }

    /**
     * The causer to store, if the switches allow one: the `causer` option if given, otherwise the
     * user the resolver finds for the current request; and only if it is an Eloquent model.
     *
     * @param  array{causer?: Authenticatable|null, created_at?: CarbonImmutable|null}  $options
     */
    private function causer(EventDefinition $definition, EventSettings $settings, array $options): ?Model
    {
        if (! $this->fromCurrentContainer(TrackingGate::class)->attributionEnabled() || ! $settings->trackCauserFor($definition)) {
            return null;
        }

        $user = array_key_exists('causer', $options)
            ? $options['causer']
            : $this->fromCurrentContainer(ResolvesTrackingUser::class)->user($this->fromCurrentContainer(Request::class));

        return $user instanceof Model ? $user : null;
    }

    /**
     * @param  array<array-key, mixed>  $properties
     */
    private function pendingEvent(EventDefinition $definition, array $properties, ?Model $subject, ?Model $causer, ?CarbonImmutable $createdAt): PendingEvent
    {
        return new PendingEvent(
            logName: $definition->logName,
            event: $definition->event,
            description: $definition->description ?? Str::singular($definition->logName).'_'.$definition->event,
            properties: $properties,
            subjectType: $subject?->getMorphClass(),
            subjectId: $this->morphKey($subject),
            causerType: $causer?->getMorphClass(),
            causerId: $this->morphKey($causer),
            createdAt: ($createdAt ?? CarbonImmutable::now())->utc(),
        );
    }

    private function morphKey(?Model $model): int|string|null
    {
        $key = $model?->getKey();

        return is_int($key) || is_string($key) ? $key : null;
    }

    /**
     * Bad input: thrown as it is in strict mode, otherwise reported (without its message, which
     * can hold input) and returned as Failed.
     *
     * @throws UnknownEventException|ValidationException in strict mode
     */
    private function invalidInput(string $key, TrackReason $reason, UnknownEventException|ValidationException $e): TrackResult
    {
        if ($this->strict()) {
            throw $e;
        }

        report(new TrackingFailedException($key, TrackStatus::Failed, $reason, $e::class));

        return new TrackResult(TrackStatus::Failed, $reason, errors: $e instanceof ValidationException && $reason === TrackReason::InvalidProperties ? $e->errors() : null);
    }

    /**
     * A driver or write error: reported, or thrown in strict mode, as a TrackingFailedException.
     * Only a strict-mode exception in local or testing chains the cause, whose message can hold SQL
     * bindings or input.
     *
     * @throws TrackingFailedException in strict mode
     */
    private function failure(string $key, TrackStatus $status, TrackReason $reason, Throwable $e): TrackResult
    {
        if ($this->strict()) {
            throw new TrackingFailedException($key, $status, $reason, $e::class, $this->debugEnvironment() ? $e : null);
        }

        report(new TrackingFailedException($key, $status, $reason, $e::class));

        return new TrackResult($status, $reason);
    }

    /**
     * `strict`, or (when null) whether the app runs in local or testing.
     */
    private function strict(): bool
    {
        $strict = ConfigDefaults::read('strict');

        return is_bool($strict) ? $strict : $this->debugEnvironment();
    }

    /**
     * A class from the current container: the request's own copy of the application under Octane,
     * never the container the tracker was built with.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    private function fromCurrentContainer(string $class): object
    {
        return Container::getInstance()->make($class);
    }

    /**
     * Whether the app runs in local or testing, where errors may carry debugging detail.
     */
    private function debugEnvironment(): bool
    {
        return app()->environment('local', 'testing');
    }
}
