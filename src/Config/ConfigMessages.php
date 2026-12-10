<?php

namespace Hdruk\EventAnalytics\Config;

use Hdruk\EventAnalytics\Registry\EventDefinition;
use InvalidArgumentException;

/**
 * Every message the config validator produces, in one place.
 *
 * `:name` placeholders are filled by format(). Messages may name keys, classes and numbers, but
 * never a config value, which could be a secret: no placeholder takes one.
 *
 * @internal
 */
final class ConfigMessages
{
    // ── Thrown on use, and logged once for an invalid config ─────────────────

    public const UNPUBLISHED = 'The event-analytics config is not published: run php artisan vendor:publish --tag=event-analytics-config.';

    public const SUMMARY = 'Invalid event-analytics config: :first:more; run php artisan event-analytics:list --validate.';

    public const ONE_MORE_PROBLEM = ', and 1 more problem';

    public const MORE_PROBLEMS = ', and :count more problems';

    // ── Problems: a key, or an event's field, and what it must be ────────────

    public const PROBLEM = ':key :expected';

    public const EVENT_PROBLEM = 'event ":event": :field :expected';

    public const EVENT_NOT_ARRAY = 'event ":event" must be an array.';

    public const EVENT_SCHEMA_REQUIRED = 'event ":event": schema is required.';

    public const SCHEMA_RULE = 'event ":event": property ":property": rule ":rule" is outside the exportable rule subset: :reason.';

    public const SCHEMA_PROPERTY = 'event ":event": property ":property": :reason.';

    public const SCHEMA_RULES_THREW = 'event ":event": building the schema\'s rules threw :exception; rules() must build its rules without side effects or database queries.';

    public const SCHEMA_RULES_QUERIED = 'event ":event": the schema\'s rules() queried the database (queries run: :count); rules() must build its rules without side effects or database queries.';

    public const EVENT_KEY_FORMAT = 'event ":event": the key must be '.EventDefinition::KEY_FORMAT.'.';

    // ── What a value must be (the :expected part of a problem) ───────────────

    public const ARRAY = 'must be an array.';

    public const BOOLEAN = 'must be true or false.';

    public const NULLABLE_BOOLEAN = 'must be true, false or null.';

    public const INTEGER = 'must be an integer of :minimum or more.';

    public const NULLABLE_INTEGER = 'must be null or an integer of :minimum or more.';

    public const STRING = 'must be a non-empty string.';

    public const NULLABLE_STRING = 'must be null or a non-empty string.';

    public const NULLABLE_ANY_STRING = 'must be null or a string.';

    public const STRING_LIST = 'must be an array of non-empty strings.';

    public const ROUTE_PREFIX = 'must be a string of letters, digits, _, - and / only (it may be empty).';

    public const ROUTE_PATH = 'must be a non-empty string of letters, digits, _, - and / only.';

    public const ROUTE_NAME = 'must be a non-empty string of letters, digits, _, - and . only.';

    public const DESCRIPTION = 'must be null or 1 to 129 lowercase letters, digits or _.';

    public const ENUM_CASE = 'must be a :enum case.';

    public const NULLABLE_ENUM_CASE = 'must be null or a :enum case.';

    public const IMPLEMENTING = 'must name a class implementing :interface.';

    public const NULLABLE_IMPLEMENTING = 'must be null or name a class implementing :interface.';

    public const SUBCLASS = 'must name a subclass of :class.';

    public const SUBJECTS_ENUM = 'must be null or name a string-backed enum implementing :interface.';

    public const SUBJECT_CASE = 'case :case must return an existing Eloquent model class from modelClass().';

    public const SUBJECT_TYPES = 'must be an array of :enum cases.';

    public const SUBJECT_TYPES_BROKEN_CASES = 'lists :cases, whose modelClass() must return an existing Eloquent model class.';

    public const SUBJECT_TYPES_WITHOUT_SUBJECTS = 'must be empty while subjects is null.';

    public const PENNANT_MISSING = 'needs laravel/pennant, which is not installed.';

    // ── Notices: reported by --validate, never blocking ──────────────────────

    public const MISSING_KEY = ':key is missing: the package default is used.';

    public const MISSING_EVENTS = 'events is missing: no events are tracked.';

    public const UNKNOWN_KEY = 'Unknown key :key: it is ignored.';

    public const EVENT_UNKNOWN_KEY = 'event ":event": unknown key :field: it is ignored.';

    public const VERSION_LOWER = 'config_version is lower than the package\'s config version (:version): copy in the changes listed under "Upgrading: config changes" in the CHANGELOG, then set config_version to :version.';

    public const VERSION_HIGHER = 'config_version is higher than the package\'s config version (:version), for example after a rollback: remove the changes made for the newer release, then set config_version to :version.';

    /**
     * Fills a message's placeholders in one pass, so placeholder-like text in a key is never
     * itself replaced.
     *
     * Every problem and notice must say something, so a message that formats to nothing (one made
     * only of placeholders, all filled with empty text) throws.
     *
     * @param  non-empty-string  $message
     * @param  array<string, string|int>  $replace  placeholder name (without the colon) => text
     * @return non-empty-string
     *
     * @throws InvalidArgumentException when the message formats to an empty string
     */
    public static function format(string $message, array $replace = []): string
    {
        $pairs = [];
        foreach ($replace as $name => $text) {
            $pairs[":$name"] = $text;
        }

        $formatted = strtr($message, $pairs);
        if ($formatted === '') {
            throw new InvalidArgumentException("The message \"$message\" formats to an empty string.");
        }

        return $formatted;
    }
}
