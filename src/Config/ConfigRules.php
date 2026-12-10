<?php

namespace Hdruk\EventAnalytics\Config;

use Closure;
use Hdruk\EventAnalytics\Config\ConfigMessages as Message;
use Hdruk\EventAnalytics\Contracts\EventSettingsRepository;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Gates\PennantTrackingGate;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Hdruk\EventAnalytics\Schemas\Schema;
use UnitEnum;

/**
 * The rule for every config key and every per-event key.
 *
 * A rule is a closure that returns what the value must be, or null when it's valid. They are plain
 * closures rather than Laravel validation rules on purpose. Laravel's rules are built for request
 * input, which arrives as strings, so they accept values the config must reject: `boolean` takes 1
 * and '0', `integer` takes '60', and Rule::enum() takes 'sync' where the config requires
 * WriteMode::Sync. Several rules (interfaces, enum types, Pennant) would be custom anyway, and the
 * notices, the section handling and the message format have no Laravel equivalent.
 *
 * @phpstan-type Rule Closure(mixed): (non-empty-string|list<non-empty-string>|null)
 * @phpstan-type Rules array<string, Rule|array<string, Rule|array<string, Rule|array<string, Rule>>>>
 *
 * @internal
 */
final class ConfigRules
{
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
        // An event's description: an identifier, like the default (`page_viewed`), so it is the
        // same on every row. 129 is the longest default: two 64-character key parts and the _.
        'description' => '/^[a-z0-9_]{1,129}$/D',
    ];

    /**
     * @param  Closure(): bool  $pennantInstalled  whether laravel/pennant is installed
     * @param  SubjectRules  $subjects  the subject rules for this validation
     */
    public function __construct(
        private readonly Closure $pennantInstalled,
        private readonly SubjectRules $subjects,
    ) {}

    /**
     * The rule for every top-level key, in stub order. A nested array is a section.
     *
     * @return Rules
     */
    public function rules(): array
    {
        return [
            'config_version' => self::integer(1),
            'global' => [
                'driver' => $this->trackingGate(),
                'tracking_enabled' => self::boolean(),
                'attribution_enabled' => self::boolean(),
                'pennant' => [
                    'tracking_flag' => self::string(),
                    'attribution_flag' => self::string(),
                ],
            ],
            'settings' => [
                'driver' => self::implementing(EventSettingsRepository::class),
                'cache_store' => self::string(nullable: true),
                'cache_ttl' => self::integer(0),
            ],
            'strict' => fn (mixed $v): ?string => $v === null || is_bool($v) ? null : Message::NULLABLE_BOOLEAN,
            'write_mode' => self::enumCase(WriteMode::class),
            'queue' => [
                'connection' => self::string(nullable: true),
                'name' => self::string(nullable: true),
            ],
            'max_properties_bytes' => self::integer(1),
            'http' => [
                'guard' => self::string(nullable: true),
                'user_resolver' => self::implementing(ResolvesTrackingUser::class, nullable: true),
                'rate_limit_per_minute' => self::integer(1),
                'max_body_bytes' => self::integer(1),
                'max_json_depth' => self::integer(1),
                'sanitiser' => self::implementing(SanitisesInput::class, nullable: true),
                'routes' => self::routeRules(),
            ],
            'subjects' => $this->subjects->subjects(),
            'events' => fn (mixed $v): ?string => is_array($v) ? null : Message::ARRAY,
        ];
    }

    /**
     * The rules for the route keys (`http.routes`), which the provider also checks on their own.
     *
     * @return array<string, array<string, Rule>>
     */
    public static function routeRules(): array
    {
        $routeKeys = [
            'enabled' => self::boolean(),
            'prefix' => self::pattern('route_prefix', Message::ROUTE_PREFIX),
            'path' => self::pattern('route_path', Message::ROUTE_PATH),
            'name' => self::pattern('route_name', Message::ROUTE_NAME),
            'middleware' => self::stringList(),
        ];

        return [
            'tracked_events' => $routeKeys,
            'schemas' => $routeKeys + [
                'token' => fn (mixed $v): ?string => $v === null || is_string($v) ? null : Message::NULLABLE_ANY_STRING,
            ],
        ];
    }

    /**
     * The rule for every per-event key. Only `schema` is required.
     *
     * @param  mixed  $subjects  the config's `subjects` setting, which `subject_types` entries must be cases of
     * @return array<string, Closure(mixed): (non-empty-string|null)>
     */
    public function eventRules(mixed $subjects): array
    {
        return [
            'schema' => fn (mixed $v): ?string => is_string($v) && is_subclass_of($v, Schema::class)
                ? null
                : Message::format(Message::SUBCLASS, ['class' => Schema::class]),
            'channel' => self::enumCase(Channel::class),
            'description' => fn (mixed $v): ?string => $v === null || self::matches('description', $v) ? null : Message::DESCRIPTION,
            'subject_types' => $this->subjects->subjectTypes($subjects),
            'requires_auth' => self::boolean(),
            'ability' => self::string(nullable: true),
            'enabled' => self::boolean(),
            'track_causer' => self::boolean(),
            'write_mode' => self::enumCase(WriteMode::class, nullable: true),
            'routes' => self::stringList(),
            'max_properties_bytes' => self::integer(1, nullable: true),
        ];
    }

    /**
     * Whether an event key has the `log_name.event` format.
     */
    public static function isEventKey(string $key): bool
    {
        return self::matches('event_key', $key);
    }

    /** @return Closure(mixed): (non-empty-string|null) */
    private static function boolean(): Closure
    {
        return fn (mixed $v): ?string => is_bool($v) ? null : Message::BOOLEAN;
    }

    /** @return Closure(mixed): (non-empty-string|null) */
    private static function integer(int $minimum, bool $nullable = false): Closure
    {
        return fn (mixed $v): ?string => ($nullable && $v === null) || (is_int($v) && $v >= $minimum)
            ? null
            : Message::format($nullable ? Message::NULLABLE_INTEGER : Message::INTEGER, ['minimum' => $minimum]);
    }

    /** @return Closure(mixed): (non-empty-string|null) */
    private static function string(bool $nullable = false): Closure
    {
        return fn (mixed $v): ?string => ($nullable && $v === null) || (is_string($v) && $v !== '')
            ? null
            : ($nullable ? Message::NULLABLE_STRING : Message::STRING);
    }

    /**
     * @param  key-of<self::PATTERNS>  $name
     * @param  non-empty-string  $expected
     * @return Closure(mixed): (non-empty-string|null)
     */
    private static function pattern(string $name, string $expected): Closure
    {
        return fn (mixed $v): ?string => self::matches($name, $v) ? null : $expected;
    }

    /**
     * Whether a value is a string matching the named pattern in PATTERNS.
     *
     * @param  key-of<self::PATTERNS>  $name
     */
    private static function matches(string $name, mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERNS[$name], $value) === 1;
    }

    /** @return Closure(mixed): (non-empty-string|null) */
    private static function stringList(): Closure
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
     * @param  class-string<UnitEnum>  $enum
     * @return Closure(mixed): (non-empty-string|null)
     */
    private static function enumCase(string $enum, bool $nullable = false): Closure
    {
        return fn (mixed $v): ?string => ($nullable && $v === null) || $v instanceof $enum
            ? null
            : Message::format($nullable ? Message::NULLABLE_ENUM_CASE : Message::ENUM_CASE, ['enum' => class_basename($enum)]);
    }

    /**
     * @param  class-string  $interface
     * @return Closure(mixed): (non-empty-string|null)
     */
    private static function implementing(string $interface, bool $nullable = false): Closure
    {
        return fn (mixed $v): ?string => ($nullable && $v === null) || (is_string($v) && is_subclass_of($v, $interface))
            ? null
            : Message::format($nullable ? Message::NULLABLE_IMPLEMENTING : Message::IMPLEMENTING, ['interface' => $interface]);
    }

    /**
     * `global.driver`: a TrackingGate class, and laravel/pennant installed if it is
     * PennantTrackingGate or a subclass.
     *
     * @return Closure(mixed): (non-empty-string|null)
     */
    private function trackingGate(): Closure
    {
        $implementsGate = self::implementing(TrackingGate::class);

        return function (mixed $v) use ($implementsGate): ?string {
            $expected = $implementsGate($v);

            if ($expected === null && is_a($v, PennantTrackingGate::class, true) && ! ($this->pennantInstalled)()) {
                return Message::PENNANT_MISSING;
            }

            return $expected;
        };
    }
}
