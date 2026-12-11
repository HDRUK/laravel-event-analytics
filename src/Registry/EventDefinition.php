<?php

namespace Hdruk\EventAnalytics\Registry;

use BackedEnum;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Schemas\Schema;
use InvalidArgumentException;

/**
 * One event in the registry, read from its entry in the published config. Each public property
 * except `key`, `logName` and `event` is a per-event config key, in camelCase (`subjectTypes` is
 * `subject_types`); omitted keys take the defaults below.
 *
 * The property types are what config validation guarantees, so code using a definition can rely
 * on them: for example, `maxPropertiesBytes` is never 0 and `description` is never ''.
 */
final readonly class EventDefinition
{
    /**
     * The event key format, in words, for messages. Keep it in step with KEY_PATTERN.
     */
    public const KEY_FORMAT = 'log_name.event, each part 1 to 64 lowercase letters, digits or _';

    /**
     * Matches KEY_FORMAT. Ends in `$/D` so a trailing newline doesn't match. Config validation uses
     * the same pattern.
     */
    public const KEY_PATTERN = '/^[a-z0-9_]{1,64}\.[a-z0-9_]{1,64}$/D';

    /**
     * The part of the key before the first dot, e.g. `datasets` in `datasets.viewed`.
     *
     * @var non-empty-lowercase-string
     */
    public string $logName;

    /**
     * The part of the key after the first dot, e.g. `viewed` in `datasets.viewed`.
     *
     * @var non-empty-lowercase-string
     */
    public string $event;

    /**
     * @param  non-empty-lowercase-string  $key  in KEY_FORMAT
     * @param  class-string<Schema>  $schema
     * @param  non-empty-lowercase-string|null  $description  lowercase letters, digits and _ only
     * @param  list<TrackableSubject&BackedEnum>  $subjectTypes  cases of the config's `subjects` enum
     * @param  non-empty-string|null  $ability
     * @param  list<non-empty-string>  $routes  route-name patterns, e.g. `datasets.*`
     * @param  positive-int|null  $maxPropertiesBytes
     *
     * @throws InvalidArgumentException when the key isn't in `log_name.event` format
     */
    public function __construct(
        public string $key,
        public string $schema,
        public Channel $channel = Channel::Server,
        public ?string $description = null,
        public array $subjectTypes = [],
        public bool $requiresAuth = false,
        public ?string $ability = null,
        public bool $enabled = true,
        public bool $trackCauser = true,
        public ?WriteMode $writeMode = null,
        public array $routes = [],
        public ?int $maxPropertiesBytes = null,
    ) {
        if (preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw self::invalidKey($key);
        }

        $parts = explode('.', $key, 2);

        // Never fails once the pattern matches: it is here to give logName and event their types.
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw self::invalidKey($key);
        }

        [$this->logName, $this->event] = $parts;
    }

    /**
     * Builds a definition from a validated config entry. A config key is only known to be a
     * string; this check narrows its type to what the constructor takes, which then checks the
     * full format. Validation guarantees both pass.
     *
     * @param  array<string, mixed>  $entry
     *
     * @throws InvalidArgumentException when the key is empty or not lowercase
     */
    public static function fromConfig(string $key, array $entry): self
    {
        if ($key === '' || strtolower($key) !== $key) {
            throw self::invalidKey($key);
        }

        return new self(
            key: $key,
            schema: $entry['schema'],
            channel: $entry['channel'] ?? Channel::Server,
            description: $entry['description'] ?? null,
            subjectTypes: $entry['subject_types'] ?? [],
            requiresAuth: $entry['requires_auth'] ?? false,
            ability: $entry['ability'] ?? null,
            enabled: $entry['enabled'] ?? true,
            trackCauser: $entry['track_causer'] ?? true,
            writeMode: $entry['write_mode'] ?? null,
            routes: $entry['routes'] ?? [],
            maxPropertiesBytes: $entry['max_properties_bytes'] ?? null,
        );
    }

    private static function invalidKey(string $key): InvalidArgumentException
    {
        return new InvalidArgumentException("Event key \"$key\" must be ".self::KEY_FORMAT.'.');
    }
}
