<?php

namespace Hdruk\EventAnalytics\Config;

use BackedEnum;
use Closure;
use Hdruk\EventAnalytics\Config\ConfigMessages as Message;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Export\RulesToJsonSchema;
use Hdruk\EventAnalytics\Gates\PennantTrackingGate;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Schemas\Schema;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;
use ReflectionEnum;
use Throwable;

/**
 * Validates the project's published config.
 *
 * - problems(): every rule the config breaks. Any problem stops tracking: each use of the package
 *   calls ensureValid(), which throws InvalidConfigException.
 * - notices(): findings that never block tracking (missing keys, unknown keys and a config_version
 *   different from the package's), reported only by `event-analytics:list --validate`.
 *
 * Messages name the key and the expected type, never the value, which could be a secret. Their
 * wording is in ConfigMessages. Problems are listed in a fixed order: top-level keys in stub
 * order, then events in config order.
 */
class ConfigValidator
{
    /**
     * The package's current config version. It must equal the stub's `config_version`: raise both
     * together when a release changes the stub (a test fails when they differ).
     */
    public const CONFIG_VERSION = 1;

    /**
     * Every pattern a config value or event key must match, by name. Each ends in `$/D`: without
     * the D, `$` also matches before a final newline, so "api\n" would pass.
     */
    private const PATTERNS = [
        // EventDefinition::KEY_FORMAT. Defined on EventDefinition, which checks its own key with it.
        'event_key' => EventDefinition::KEY_PATTERN,
        // Letters, digits, _, - and /; may be empty (the route is then served from the root).
        'route_prefix' => '/^[A-Za-z0-9_\/-]*$/D',
        // Letters, digits, _, - and /; not empty.
        'route_path' => '/^[A-Za-z0-9_\/-]+$/D',
        // Letters, digits, _, - and .; not empty.
        'route_name' => '/^[A-Za-z0-9_.-]+$/D',
    ];

    /** Whether the query listener is registered: once per validator, so once per process. */
    private bool $listeningForQueries = false;

    /**
     * Queries run since the last schema's rules() started building. Reset just before each build
     * and read just after it, so only the queries made while building count.
     */
    private int $queries = 0;

    /** @var Closure(): bool */
    private readonly Closure $pennantInstalled;

    private bool $validated = false;

    private ?string $failure = null;

    /**
     * brokenCases() results by enum name, kept for one inspect() so each case's modelClass(),
     * which is project code, runs once per validation.
     *
     * @var array<string, list<TrackableSubject&BackedEnum>|null>
     */
    private array $brokenCases = [];

    /**
     * @param  int  $currentVersion  the package's config version; tests set it to build a mismatch
     * @param  (Closure(): bool)|null  $pennantInstalled  whether laravel/pennant is installed; tests simulate it missing
     */
    public function __construct(
        private readonly int $currentVersion = self::CONFIG_VERSION,
        ?Closure $pennantInstalled = null,
    ) {
        $this->pennantInstalled = $pennantInstalled ?? fn (): bool => class_exists(Feature::class);
    }

    /**
     * Validates the runtime config once per process, on first use. Throws on every use while it is
     * unpublished or invalid. The first failure of an invalid config logs one line, at error level,
     * with the same message as the exception.
     *
     * The result is kept only once validation finishes. If validation itself throws (for example,
     * a project class named in the config fails to autoload), nothing is kept: the error is thrown
     * as it is, and the next use validates again, so the config is never treated as valid unchecked.
     *
     * @throws InvalidConfigException
     */
    public function ensureValid(): void
    {
        if (! $this->validated) {
            $config = config('event-analytics');
            // Checked here as well as in problems(): an unpublished config keeps its own message
            // (not the invalid-config summary) and isn't logged, so it must be told apart.
            $problems = $this->isPublished($config) ? $this->problems($config) : null;

            $summary = $problems === null || $problems === [] ? null : $this->summarise($problems);

            $this->failure = $problems === null ? Message::UNPUBLISHED : $summary;
            $this->validated = true;

            // Logged after the result is kept, so a failing log channel can't undo it.
            if ($summary !== null) {
                Log::error($summary);
            }
        }

        if ($this->failure !== null) {
            throw new InvalidConfigException($this->failure);
        }
    }

    /**
     * Every rule the config breaks. An unpublished config is one problem.
     *
     * @param  array<array-key, mixed>|null  $config
     * @return list<string>
     */
    public function problems(?array $config): array
    {
        return $this->isPublished($config) ? $this->inspect($config, $this->rules())['problems'] : [Message::UNPUBLISHED];
    }

    /**
     * Findings that don't block tracking: a config_version mismatch, missing keys and unknown keys.
     *
     * @param  array<array-key, mixed>|null  $config
     * @return list<string>
     */
    public function notices(?array $config): array
    {
        if (! $this->isPublished($config)) {
            return [];
        }

        return [...$this->versionNotices($config['config_version']), ...$this->inspect($config, $this->rules())['notices']];
    }

    /**
     * The problems in the route keys (`http.routes.*`) alone. The provider registers the routes only
     * when there are none, without validating the rest of the config.
     *
     * @param  array<array-key, mixed>  $config
     * @return list<string>
     */
    public function routeProblems(array $config): array
    {
        return $this->inspect($config, ['http' => ['routes' => $this->rules()['http']['routes']]], withEvents: false)['problems'];
    }

    /**
     * @phpstan-assert-if-true array{config_version: mixed} $config
     */
    public function isPublished(mixed $config): bool
    {
        return is_array($config) && array_key_exists('config_version', $config);
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @param  array<string, mixed>  $rules
     * @return array{problems: list<string>, notices: list<string>}
     */
    private function inspect(array $config, array $rules, bool $withEvents = true): array
    {
        $problems = $notices = [];
        $this->brokenCases = [];
        $this->walk($rules, $config, '', $problems, $notices);

        if ($withEvents && is_array($config['events'] ?? null)) {
            $eventRules = $this->eventRules($config['subjects'] ?? null);

            foreach ($config['events'] as $key => $entry) {
                $this->inspectEvent((string) $key, $entry, $eventRules, $problems, $notices);
            }
        }

        return ['problems' => $problems, 'notices' => $notices];
    }

    /**
     * @param  array<string, mixed>  $rules  a rule (Closure) or a nested section (array) per key
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $problems
     * @param  list<string>  $notices
     */
    private function walk(array $rules, array $values, string $prefix, array &$problems, array &$notices): void
    {
        foreach ($rules as $key => $rule) {
            $path = $prefix.$key;

            if (! array_key_exists($key, $values)) {
                $notices[] = $path === 'events'
                    ? Message::MISSING_EVENTS
                    : Message::format(Message::MISSING_KEY, ['key' => $path]);

                continue;
            }

            if (is_array($rule)) {
                if (! is_array($values[$key])) {
                    $problems[] = Message::format(Message::PROBLEM, ['key' => $path, 'expected' => Message::ARRAY]);

                    continue;
                }

                $this->walk($rule, $values[$key], "$path.", $problems, $notices);

                continue;
            }

            // A rule returns what the value must be, or null when it's valid. A rule that can find
            // several problems in one value (the subjects enum's cases) returns a list.
            /** @var Closure(mixed): (string|list<string>|null) $rule */
            $expected = $rule($values[$key]);
            if ($expected === null) {
                continue;
            }

            foreach (is_array($expected) ? $expected : [$expected] as $each) {
                $problems[] = Message::format(Message::PROBLEM, ['key' => $path, 'expected' => $each]);
            }
        }

        foreach (array_diff_key($values, $rules) as $key => $value) {
            $notices[] = Message::format(Message::UNKNOWN_KEY, ['key' => $prefix.$key]);
        }
    }

    /**
     * @param  array<string, Closure(mixed): ?string>  $rules  the per-event rules, built once for all events
     * @param  list<string>  $problems
     * @param  list<string>  $notices
     */
    private function inspectEvent(string $key, mixed $entry, array $rules, array &$problems, array &$notices): void
    {
        if (! $this->matches('event_key', $key)) {
            $problems[] = Message::format(Message::EVENT_KEY_FORMAT, ['event' => $key]);
        }

        if (! is_array($entry)) {
            $problems[] = Message::format(Message::EVENT_NOT_ARRAY, ['event' => $key]);

            return;
        }

        foreach ($rules as $field => $rule) {
            if (! array_key_exists($field, $entry)) {
                if ($field === 'schema') {
                    $problems[] = Message::format(Message::EVENT_SCHEMA_REQUIRED, ['event' => $key]);
                }

                continue;
            }

            $expected = $rule($entry[$field]);
            if ($expected === null) {
                continue;
            }

            $problems[] = Message::format(Message::EVENT_PROBLEM, ['event' => $key, 'field' => $field, 'expected' => $expected]);
        }

        array_push($problems, ...$this->schemaProblems($key, $entry));

        foreach (array_diff_key($entry, $rules) as $field => $value) {
            $notices[] = Message::format(Message::EVENT_UNKNOWN_KEY, ['event' => $key, 'field' => $field]);
        }
    }

    /**
     * Builds every event's schema rules, as config validation must. Whatever the channel, a
     * schema whose rules() throws, or queries the database while building its rules, is a
     * problem (see buildRules()). An interaction event's rules must then also stay within the
     * exportable rule subset. Server schemas may use any rule, including rules that query when
     * they validate a value, such as `exists:`. An invalid schema class is already a problem, so
     * it gets no check here.
     *
     * @param  array<array-key, mixed>  $entry
     * @return list<string>
     */
    private function schemaProblems(string $key, array $entry): array
    {
        $schema = $entry['schema'] ?? null;
        if (! is_string($schema) || ! is_subclass_of($schema, Schema::class)) {
            return [];
        }

        // Outside the try: a failure to listen is the environment's, not the schema's.
        $this->listenForQueries();

        try {
            $rules = $this->buildRules($schema);
        } catch (Throwable $e) {
            // The exception's class only: its message could hold anything.
            return [Message::format(Message::SCHEMA_RULES_THREW, ['event' => $key, 'exception' => $e::class])];
        }

        if ($this->queries > 0) {
            return [Message::format(Message::SCHEMA_RULES_QUERIED, ['event' => $key, 'count' => $this->queries])];
        }

        // A server schema may use any Laravel rule; an interaction schema must stay within the
        // exportable rule subset.
        if (($entry['channel'] ?? Channel::Server) !== Channel::Interaction) {
            return [];
        }

        return array_map(fn (array $problem): string => Message::format(
            $problem['rule'] === null ? Message::SCHEMA_PROPERTY : Message::SCHEMA_RULE,
            ['event' => $key, 'property' => $problem['property'], 'rule' => (string) $problem['rule'], 'reason' => $problem['reason']],
        ), (new RulesToJsonSchema)->problems($rules));
    }

    /**
     * Builds a schema's rules, counting the database queries rules() makes while it runs.
     *
     * This enforces the rule that building the rules runs no database queries. Without it the
     * rule would only be a convention. Why the rule matters is in
     * docs/CONVENTIONS/adding-or-changing-events.md ("Why rules() must not query"); don't remove
     * the check without changing that decision there.
     *
     * @param  class-string<Schema>  $schema
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    private function buildRules(string $schema): array
    {
        $this->queries = 0;

        return Container::getInstance()->make($schema)->rules();
    }

    /**
     * Registers the listener that counts queries: once per validator, so each query counts once.
     * It counts every query, but only the count across a schema's rules() is read (see
     * buildRules()).
     */
    private function listenForQueries(): void
    {
        if ($this->listeningForQueries) {
            return;
        }

        Event::listen(QueryExecuted::class, function (): void {
            $this->queries++;
        });
        $this->listeningForQueries = true;
    }

    /**
     * @return list<string>
     */
    private function versionNotices(mixed $version): array
    {
        $current = $this->currentVersion;

        // An invalid version is already a problem (it must be an integer of 1 or more), and can't
        // be compared as lower or higher, so it gets no notice as well.
        if (! is_int($version) || $version < 1 || $version === $current) {
            return [];
        }

        return [Message::format($version < $current ? Message::VERSION_LOWER : Message::VERSION_HIGHER, ['version' => $current])];
    }

    /**
     * @param  non-empty-list<string>  $problems
     */
    private function summarise(array $problems): string
    {
        $more = count($problems) - 1;

        return Message::format(Message::SUMMARY, [
            'first' => rtrim($problems[0], '.'),
            'more' => match (true) {
                $more === 0 => '',
                $more === 1 => Message::ONE_MORE_PROBLEM,
                default => Message::format(Message::MORE_PROBLEMS, ['count' => $more]),
            },
        ]);
    }

    /**
     * The rule for every top-level key, in stub order. A nested array is a section.
     *
     * These are plain closures rather than Laravel validation rules on purpose. Laravel's rules are
     * built for request input, which arrives as strings, so they accept values the config must
     * reject: `boolean` takes 1 and '0', `integer` takes '60', and Rule::enum() takes 'sync' where
     * the config requires WriteMode::Sync. Several rules (interfaces, enum types, Pennant) would
     * be custom anyway, and the notices, the section handling and the message format have no
     * Laravel equivalent.
     *
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $routeKeys = [
            'enabled' => $this->boolean(),
            'prefix' => $this->pattern('route_prefix', Message::ROUTE_PREFIX),
            'path' => $this->pattern('route_path', Message::ROUTE_PATH),
            'name' => $this->pattern('route_name', Message::ROUTE_NAME),
            'middleware' => $this->stringList(),
        ];

        return [
            'config_version' => $this->integer(1),
            'global' => [
                'driver' => $this->trackingGate(),
                'tracking_enabled' => $this->boolean(),
                'attribution_enabled' => $this->boolean(),
                'pennant' => [
                    'tracking_flag' => $this->string(),
                    'attribution_flag' => $this->string(),
                ],
            ],
            'settings' => [
                'driver' => $this->implementing(EventSettingsRepository::class),
                'cache_store' => $this->string(nullable: true),
                'cache_ttl' => $this->integer(0),
            ],
            'strict' => fn (mixed $v): ?string => $v === null || is_bool($v) ? null : Message::NULLABLE_BOOLEAN,
            'write_mode' => $this->enumCase(WriteMode::class),
            'queue' => [
                'connection' => $this->string(nullable: true),
                'name' => $this->string(nullable: true),
            ],
            'max_properties_bytes' => $this->integer(1),
            'http' => [
                'guard' => $this->string(nullable: true),
                'user_resolver' => $this->implementing(ResolvesTrackingUser::class, nullable: true),
                'rate_limit_per_minute' => $this->integer(1),
                'max_body_bytes' => $this->integer(1),
                'max_json_depth' => $this->integer(1),
                'sanitiser' => $this->implementing(SanitisesInput::class, nullable: true),
                'routes' => [
                    'tracked_events' => $routeKeys,
                    'schemas' => $routeKeys + [
                        'token' => fn (mixed $v): ?string => $v === null || is_string($v) ? null : Message::NULLABLE_ANY_STRING,
                    ],
                ],
            ],
            'subjects' => $this->subjectsEnum(),
            'events' => $this->array(),
        ];
    }

    /**
     * The rule for every per-event key. Only `schema` is required. See rules() for why these are
     * closures rather than Laravel validation rules.
     *
     * @param  mixed  $subjects  the config's `subjects` setting, which `subject_types` entries must be cases of
     * @return array<string, Closure(mixed): ?string>
     */
    private function eventRules(mixed $subjects): array
    {
        return [
            'schema' => fn (mixed $v): ?string => is_string($v) && is_subclass_of($v, Schema::class)
                ? null
                : Message::format(Message::SUBCLASS, ['class' => Schema::class]),
            'channel' => $this->enumCase(Channel::class),
            'description' => $this->string(nullable: true),
            'subject_types' => $this->subjectTypes($subjects),
            'requires_auth' => $this->boolean(),
            'ability' => $this->string(nullable: true),
            'enabled' => $this->boolean(),
            'track_causer' => $this->boolean(),
            'write_mode' => $this->enumCase(WriteMode::class, nullable: true),
            'routes' => $this->stringList(),
            'max_properties_bytes' => $this->integer(1, nullable: true),
        ];
    }

    /** @return Closure(mixed): ?string */
    private function array(): Closure
    {
        return fn (mixed $v): ?string => is_array($v) ? null : Message::ARRAY;
    }

    /** @return Closure(mixed): ?string */
    private function boolean(): Closure
    {
        return fn (mixed $v): ?string => is_bool($v) ? null : Message::BOOLEAN;
    }

    /** @return Closure(mixed): ?string */
    private function integer(int $minimum, bool $nullable = false): Closure
    {
        return fn (mixed $v): ?string => ($nullable && $v === null) || (is_int($v) && $v >= $minimum)
            ? null
            : Message::format($nullable ? Message::NULLABLE_INTEGER : Message::INTEGER, ['minimum' => $minimum]);
    }

    /** @return Closure(mixed): ?string */
    private function string(bool $nullable = false): Closure
    {
        return fn (mixed $v): ?string => ($nullable && $v === null) || (is_string($v) && $v !== '')
            ? null
            : ($nullable ? Message::NULLABLE_STRING : Message::STRING);
    }

    /**
     * @param  key-of<self::PATTERNS>  $name
     * @return Closure(mixed): ?string
     */
    private function pattern(string $name, string $expected): Closure
    {
        return fn (mixed $v): ?string => $this->matches($name, $v) ? null : $expected;
    }

    /**
     * Whether a value is a string matching the named pattern in PATTERNS.
     *
     * @param  key-of<self::PATTERNS>  $name
     */
    private function matches(string $name, mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERNS[$name], $value) === 1;
    }

    /** @return Closure(mixed): ?string */
    private function stringList(): Closure
    {
        return function (mixed $v): ?string {
            if (! is_array($v)) {
                return Message::STRING_LIST;
            }

            foreach ($v as $item) {
                if (! is_string($item) || $item === '') {
                    return Message::STRING_LIST;
                }
            }

            return null;
        };
    }

    /**
     * @param  class-string<\UnitEnum>  $enum
     * @return Closure(mixed): ?string
     */
    private function enumCase(string $enum, bool $nullable = false): Closure
    {
        return fn (mixed $v): ?string => ($nullable && $v === null) || $v instanceof $enum
            ? null
            : Message::format($nullable ? Message::NULLABLE_ENUM_CASE : Message::ENUM_CASE, ['enum' => class_basename($enum)]);
    }

    /**
     * @param  class-string  $interface
     * @return Closure(mixed): ?string
     */
    private function implementing(string $interface, bool $nullable = false): Closure
    {
        return fn (mixed $v): ?string => ($nullable && $v === null) || (is_string($v) && is_subclass_of($v, $interface))
            ? null
            : Message::format($nullable ? Message::NULLABLE_IMPLEMENTING : Message::IMPLEMENTING, ['interface' => $interface]);
    }

    /** @return Closure(mixed): ?string */
    private function trackingGate(): Closure
    {
        $implementsGate = $this->implementing(TrackingGate::class);

        return function (mixed $v) use ($implementsGate): ?string {
            $expected = $implementsGate($v);

            if ($expected === null && is_a((string) $v, PennantTrackingGate::class, true) && ! ($this->pennantInstalled)()) {
                return Message::PENNANT_MISSING;
            }

            return $expected;
        };
    }

    /**
     * The `subjects` rule: null, or a string-backed enum implementing TrackableSubject whose every
     * case names an existing Eloquent model. Every case is checked, not only the ones events list,
     * so a broken case is found before an event starts using it.
     *
     * @return Closure(mixed): (string|list<string>|null)
     */
    private function subjectsEnum(): Closure
    {
        return function (mixed $v): string|array|null {
            if ($v === null) {
                return null;
            }

            $broken = $this->brokenCases($v);

            if ($broken === null) {
                return Message::format(Message::SUBJECTS_ENUM, ['interface' => TrackableSubject::class]);
            }

            return $broken === [] ? null : array_map(
                fn (BackedEnum $case): string => Message::format(Message::SUBJECT_CASE, ['case' => $this->caseName($case)]),
                $broken,
            );
        };
    }

    /**
     * The `subject_types` rule. Its entries must be cases of the `subjects` enum, so there must be
     * none while `subjects` is null. When `subjects` is invalid, that is the problem reported, and
     * the entries are only checked to be an array. An entry that is a broken case (see
     * subjectsEnum()) is a problem here too, naming the case, so the events it affects are named.
     *
     * @return Closure(mixed): ?string
     */
    private function subjectTypes(mixed $subjects): Closure
    {
        if ($subjects === null) {
            return fn (mixed $v): ?string => $v === [] ? null : Message::SUBJECT_TYPES_WITHOUT_SUBJECTS;
        }

        $broken = is_string($subjects) ? $this->brokenCases($subjects) : null;

        if (! is_string($subjects) || $broken === null) {
            return $this->array();
        }

        // Built once for all events.
        $expected = Message::format(Message::SUBJECT_TYPES, ['enum' => class_basename($subjects)]);

        return function (mixed $v) use ($subjects, $broken, $expected): ?string {
            if (! is_array($v)) {
                return $expected;
            }

            foreach ($v as $item) {
                if (! $item instanceof $subjects) {
                    return $expected;
                }
            }

            $listed = array_filter($broken, fn (TrackableSubject $case): bool => in_array($case, $v, true));

            return $listed === [] ? null : Message::format(Message::SUBJECT_TYPES_BROKEN_CASES, [
                'cases' => implode(', ', array_map(fn (BackedEnum $case): string => $this->caseName($case), $listed)),
            ]);
        };
    }

    /**
     * The cases of a `subjects` enum whose modelClass() doesn't name an existing Eloquent model, or
     * null when the value isn't a valid subjects enum. Worked out once per inspect().
     *
     * @return list<TrackableSubject&BackedEnum>|null
     */
    private function brokenCases(mixed $subjects): ?array
    {
        if (! is_string($subjects)) {
            return null;
        }

        if (array_key_exists($subjects, $this->brokenCases)) {
            return $this->brokenCases[$subjects];
        }

        return $this->brokenCases[$subjects] = $this->isSubjectsEnum($subjects)
            ? array_values(array_filter($subjects::cases(), fn (TrackableSubject $case): bool => ! $this->namesAModel($case)))
            : null;
    }

    /**
     * Cheapest and most telling checks first; the reflection check, the only costly one, last.
     * There is no enum_exists() check: only an enum can implement BackedEnum, so the BackedEnum
     * check already proves the value is an enum.
     *
     * @phpstan-assert-if-true class-string<TrackableSubject&BackedEnum> $value
     */
    private function isSubjectsEnum(string $value): bool
    {
        return is_subclass_of($value, TrackableSubject::class)
            && is_subclass_of($value, BackedEnum::class)
            && (string) (new ReflectionEnum($value))->getBackingType() === 'string';
    }

    /** A case as `Enum::Case`, for messages. */
    private function caseName(BackedEnum $case): string
    {
        return class_basename($case).'::'.$case->name;
    }

    /**
     * Whether a subjects case's modelClass() returns an existing Eloquent model class. A case
     * whose modelClass() throws doesn't.
     */
    private function namesAModel(TrackableSubject $case): bool
    {
        try {
            $class = $case->modelClass();
        } catch (Throwable) {
            return false;
        }

        return class_exists($class) && is_subclass_of($class, Model::class);
    }
}
