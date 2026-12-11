<?php

namespace Hdruk\EventAnalytics\Tracking;

use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Exceptions\UnknownEventException;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Registry\EventRegistry;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Settings\EventSettings;
use Hdruk\EventAnalytics\Writing\ActivityWriter;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\ActivityLogStatus;
use Throwable;

/**
 * Tracks events: every entry point runs the same steps, in this order (see process()).
 *
 * 1. The config must be published and valid, or InvalidConfigException is thrown whatever the
 *    switches say.
 * 2. The global switches: Spatie's logging (activitylog.enabled, or disabled at runtime), then
 *    the tracking gate.
 * 3. The event must be registered.
 * 4. The event's effective `enabled`, which reads the settings driver.
 * 5. The properties (from middleware: extracted first; untrusted ones are sanitised before
 *    they are validated), then (verb methods only) the subject's class.
 * 6. The causer: global attribution, then the event's effective `track_causer`, then the
 *    `causer` option or the user the resolver finds for the request.
 * 7. The write, in the event's write mode (ActivityWriter).
 *
 * The switches come before validation, so an event that is switched off never reports or throws
 * for bad input. Each reason has one status (TrackReason::status()). Bad input (an unknown event,
 * invalid properties or subject) throws as it is in strict mode. Anything else that goes wrong (a
 * driver, an extractor or the write) throws a TrackingFailedException, which never holds a value.
 * Otherwise both are reported and returned.
 *
 * The tracker is a singleton, so it may outlive the container it was built with: under Octane each
 * request runs in its own copy of the application. What belongs to a request (the gate, the
 * settings repository, the user resolver, the request and the schema) is therefore resolved with
 * app() on each call, never stored. The validator and the registry are one per process by design,
 * and the writer holds no state.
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
            && ! app(ActivityLogStatus::class)->disabled()
            && app(TrackingGate::class)->trackingEnabled();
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
        return $this->process($key, $properties, $subject, $options);
    }

    /**
     * Tracks an event for a request to a tracked route, after its response has been sent: what
     * the package's middleware calls from terminate(). The same steps as track(), with the
     * properties and subject taken from the event schema's fromHttp() and subjectFromHttp() once
     * both switches allow the event, and sanitised before they are validated. The causer is the
     * user the resolver finds for the context's request; the row's time is when it was served.
     *
     * An extractor's ValidationException (or the sanitiser's) is bad input. Anything else an
     * extractor throws is Failed(invalid_properties) from fromHttp() or Failed(invalid_subject)
     * from subjectFromHttp().
     *
     * @internal for the package's middleware
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for an extractor, driver or write error
     */
    public function trackFromHttp(string $key, TrackingContext $context, CarbonImmutable $servedAt): TrackResult
    {
        return $this->process($key, options: ['created_at' => $servedAt], sanitise: true, http: $context);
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

        return PendingEvent::for($definition, $this->validProperties($definition, $properties, sanitise: false), $subject, null);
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
        return $this->process("$logName.viewed", $properties, $subject, checkSubject: true);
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
        return $this->process("$logName.created", $properties, $subject, checkSubject: true);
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
        return $this->process("$logName.updated", ['before' => $before, 'after' => $after], $subject, checkSubject: true);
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
        return $this->process("$logName.deleted", $properties, $subject, checkSubject: true);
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
        return $this->process("$logName.restored", $properties, $subject, checkSubject: true);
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
        return $this->process("$logName.$event", $properties, $subject);
    }

    /**
     * Whether tracking failures throw: `strict`, or (when null) whether the app runs in local or
     * testing.
     *
     * @internal for the package's middleware, which throws a setup error only in strict mode
     */
    public function strict(): bool
    {
        $strict = ConfigDefaults::read('strict');

        return is_bool($strict) ? $strict : $this->debugEnvironment();
    }

    /**
     * Handles an error raised before any event was known, such as while validating the config to
     * find a route's events, as a failed step: reported without its message, or thrown in strict
     * mode.
     *
     * @internal for the package's middleware
     *
     * @throws TrackingFailedException in strict mode
     */
    public function failedBeforeEvent(Throwable $e): void
    {
        $this->failed(new TrackingFailedException(null, TrackReason::GateError->status(), TrackReason::GateError, $e::class, $e));
    }

    /**
     * The steps in the class docblock, for every entry point. Each step that can fail runs through
     * step(), which gives its errors their reason; failed() turns them into the result.
     *
     * @param  array<array-key, mixed>  $properties  ignored with $http: the schema extracts them
     * @param  array{causer?: Authenticatable|null, created_at?: CarbonImmutable|null}  $options
     * @param  bool  $checkSubject  whether the subject must fit the log name (verb methods)
     * @param  bool  $sanitise  whether the properties are untrusted, so sanitised before they are
     *                          validated: true for HTTP input, false for server code
     * @param  TrackingContext|null  $http  the request and response, when called from middleware
     *
     * @throws InvalidConfigException
     * @throws UnknownEventException|ValidationException in strict mode, for bad input
     * @throws TrackingFailedException in strict mode, for an extractor, driver or write error
     */
    private function process(string $key, array $properties = [], ?Model $subject = null, array $options = [], bool $checkSubject = false, bool $sanitise = false, ?TrackingContext $http = null): TrackResult
    {
        try {
            // 1 and 2. The config (a setup error passes through step()), then the global switches.
            if (! $this->step($key, TrackReason::GateError, fn (): bool => $this->trackingEnabled())) {
                return new TrackResult(TrackStatus::Skipped, TrackReason::DisabledGlobally);
            }

            // 3. The event must be registered.
            $definition = $this->step($key, TrackReason::UnknownEvent, fn (): EventDefinition => $this->registry->get($key));

            // 4. The event's effective `enabled`, from the settings driver.
            $settings = $this->step($key, TrackReason::GateError, fn (): EventSettings => app(EventSettingsRepository::class)->get($definition->key));
            if (! $settings->enabledFor($definition)) {
                return new TrackResult(TrackStatus::Skipped, TrackReason::DisabledEvent);
            }

            // 5. From middleware, the properties and subject are extracted first. Then the
            //    properties are validated (sanitised first when untrusted), and a verb method's
            //    subject must fit its log name.
            if ($http !== null) {
                $schema = app($definition->schema);
                $properties = $this->step($key, TrackReason::InvalidProperties, fn (): array => $schema->fromHttp($http));
                $subject = $this->step($key, TrackReason::InvalidSubject, fn (): ?Model => $schema->subjectFromHttp($http));
            }

            $validated = $this->step($key, TrackReason::InvalidProperties, fn (): array => $this->validProperties($definition, $properties, $sanitise));
            if ($checkSubject && $subject !== null) {
                $this->step($key, TrackReason::InvalidSubject, fn () => $this->ensureSubjectFits($definition->logName, $subject));
            }

            // 6. The causer, if the attribution switches allow one.
            $causer = $this->step($key, TrackReason::GateError, fn (): ?Model => $this->causer($definition, $settings, $options, $http?->request()));

            // 7. The write, in the event's write mode.
            $pending = PendingEvent::for($definition, $validated, $subject, $causer, $options['created_at'] ?? null);

            return $this->step($key, TrackReason::WriteError, fn (): TrackResult => $this->writer->writeWithMode($pending, $definition->writeMode, responseSent: $http !== null));
        } catch (TrackingFailedException $failure) {
            return $this->failed($failure);
        }
    }

    /**
     * Runs one step, giving anything it throws the step's reason. A setup error passes through:
     * it throws whatever the switches say.
     *
     * @template T
     *
     * @param  Closure(): T  $step
     * @return T
     *
     * @throws InvalidConfigException
     * @throws TrackingFailedException for anything else, with the cause chained
     */
    private function step(string $key, TrackReason $reason, Closure $step): mixed
    {
        try {
            return $step();
        } catch (InvalidConfigException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new TrackingFailedException($key, $reason->status(), $reason, $e::class, $e);
        }
    }

    /**
     * The result of a failed step, reported without its cause's message, which can hold input or
     * SQL bindings. In strict mode, bad input is thrown as it is; anything else as a
     * TrackingFailedException, which chains its cause only in local or testing.
     *
     * @throws UnknownEventException|ValidationException|TrackingFailedException in strict mode
     */
    private function failed(TrackingFailedException $failure): TrackResult
    {
        $cause = $failure->getPrevious();
        $unchained = new TrackingFailedException($failure->key, $failure->status, $failure->reason, $failure->causeClass);

        if ($this->strict()) {
            throw match (true) {
                $cause instanceof UnknownEventException, $cause instanceof ValidationException => $cause,
                $this->debugEnvironment() => $failure,
                default => $unchained,
            };
        }

        report($unchained);

        $errors = $cause instanceof ValidationException && $failure->reason === TrackReason::InvalidProperties ? $cause->errors() : null;

        return new TrackResult($failure->status, $failure->reason, errors: $errors);
    }

    /**
     * The properties the event's schema validates, sanitised first when they are untrusted, with
     * the errors keyed as the result holds them: `properties.<path>`, or `properties` alone for the
     * size limit.
     *
     * @param  array<array-key, mixed>  $properties
     * @return array<array-key, mixed>
     *
     * @throws ValidationException
     */
    private function validProperties(EventDefinition $definition, array $properties, bool $sanitise): array
    {
        $maxBytes = $definition->maxPropertiesBytes ?? ConfigDefaults::positiveInt('max_properties_bytes');

        try {
            $properties = $sanitise ? app(SanitisesInput::class)->sanitise($properties) : $properties;

            return app($definition->schema)->validate($properties, $maxBytes);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            // The size limit is already keyed `properties`.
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
     * A verb method's subject must be an instance of the model that the `subjects` case named by
     * the singular log name maps to.
     *
     * @throws ValidationException on the `subject` key, when it doesn't fit
     */
    private function ensureSubjectFits(string $logName, Model $subject): void
    {
        $subjects = ConfigDefaults::read('subjects');
        $enumConfigured = is_a($subjects, BackedEnum::class, true);
        $singular = Str::singular($logName);
        $case = $enumConfigured ? $subjects::tryFrom($singular) : null;
        $model = $case instanceof TrackableSubject ? $case->modelClass() : null;

        $problem = match (true) {
            ! $enumConfigured => "A \"$logName\" event takes no subject: no subjects enum is configured.",
            $model === null => "A \"$logName\" event takes no subject: the subjects enum has no \"$singular\" case.",
            ! $subject instanceof $model => "The subject of a \"$logName\" event must be a $model.",
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['subject' => $problem]);
        }
    }

    /**
     * The causer to store, if the switches allow one: the `causer` option if given, otherwise the
     * user the resolver finds for the request (the middleware's, or the current one); and only if
     * it is an Eloquent model.
     *
     * @param  array{causer?: Authenticatable|null, created_at?: CarbonImmutable|null}  $options
     */
    private function causer(EventDefinition $definition, EventSettings $settings, array $options, ?Request $request): ?Model
    {
        if (! app(TrackingGate::class)->attributionEnabled() || ! $settings->trackCauserFor($definition)) {
            return null;
        }

        $user = array_key_exists('causer', $options)
            ? $options['causer']
            : app(ResolvesTrackingUser::class)->user($request ?? app(Request::class));

        return $user instanceof Model ? $user : null;
    }

    /**
     * Whether the app runs in local or testing, where errors may carry debugging detail.
     */
    private function debugEnvironment(): bool
    {
        return app()->environment('local', 'testing');
    }
}
