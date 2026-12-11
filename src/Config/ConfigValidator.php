<?php

namespace Hdruk\EventAnalytics\Config;

use Closure;
use Hdruk\EventAnalytics\Config\ConfigMessages as Message;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Illuminate\Support\Facades\Log;
use Laravel\Pennant\Feature;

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
 *
 * The rules themselves are in ConfigRules (each key), SubjectRules (`subjects` and
 * `subject_types`) and SchemaRules (each event's schema). This class walks the config with them.
 *
 * @phpstan-import-type Rules from ConfigRules
 */
class ConfigValidator
{
    /**
     * The package's current config version. It must equal the stub's `config_version`: raise both
     * together when a release changes the stub (a test fails when they differ).
     */
    public const CONFIG_VERSION = 1;

    /** @var Closure(): bool */
    private readonly Closure $pennantInstalled;

    /** Kept for the validator's lifetime, so its query listener is registered once. */
    private readonly SchemaRules $schemaRules;

    private bool $validated = false;

    private ?string $failure = null;

    /**
     * @param  int  $currentVersion  the package's config version; tests set it to build a mismatch
     * @param  (Closure(): bool)|null  $pennantInstalled  whether laravel/pennant is installed; tests simulate it missing
     */
    public function __construct(
        private readonly int $currentVersion = self::CONFIG_VERSION,
        ?Closure $pennantInstalled = null,
    ) {
        $this->pennantInstalled = $pennantInstalled ?? fn (): bool => class_exists(Feature::class);
        $this->schemaRules = new SchemaRules;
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
            $this->failure = $this->failureMessage(config('event-analytics'));
            $this->validated = true;

            // Logged after the result is kept, so a failing log channel can't undo it. An
            // unpublished config isn't logged; failureMessage() gives Message::UNPUBLISHED for it
            // alone (a published config's failure is always a summary).
            if ($this->failure !== null && $this->failure !== Message::UNPUBLISHED) {
                Log::error($this->failure);
            }
        }

        if ($this->failure !== null) {
            throw new InvalidConfigException($this->failure);
        }
    }

    /**
     * Why the config can't be used, as ensureValid() throws it, or null when it is valid: the
     * unpublished-config message, or a summary of the problems. Checks the config given, every
     * time, and never logs; the artisan commands print it.
     *
     * @return non-empty-string|null
     */
    public function failureMessage(mixed $config): ?string
    {
        // An unpublished config keeps its own message, not the invalid-config summary.
        if (! $this->isPublished($config)) {
            return Message::UNPUBLISHED;
        }

        // Through problems(), not inspect(), so a subclass that overrides it is used here too.
        $problems = $this->problems($config);

        return $problems === [] ? null : $this->summarise($problems);
    }

    /**
     * Every rule the config breaks. An unpublished config is one problem.
     *
     * @param  array<array-key, mixed>|null  $config
     * @return list<non-empty-string>
     */
    public function problems(?array $config): array
    {
        return $this->isPublished($config) ? $this->inspect($config)['problems'] : [Message::UNPUBLISHED];
    }

    /**
     * Findings that don't block tracking: a config_version mismatch, missing keys and unknown keys.
     *
     * @param  array<array-key, mixed>|null  $config
     * @return list<non-empty-string>
     */
    public function notices(?array $config): array
    {
        if (! $this->isPublished($config)) {
            return [];
        }

        return [...$this->versionNotices($config['config_version']), ...$this->inspect($config)['notices']];
    }

    /**
     * The problems in the route keys (`http.routes.*`) alone. The provider registers the routes only
     * when there are none, without validating the rest of the config.
     *
     * @param  array<array-key, mixed>  $config
     * @return list<non-empty-string>
     */
    public function routeProblems(array $config): array
    {
        return $this->inspect($config, routesOnly: true)['problems'];
    }

    /**
     * @phpstan-assert-if-true array{config_version: mixed} $config
     */
    public function isPublished(mixed $config): bool
    {
        return is_array($config) && array_key_exists('config_version', $config);
    }

    /**
     * Checks the config against the rules: every key, then each event, or the route keys alone.
     * The subject rules are new for each inspection, so each subjects case is checked once per
     * validation.
     *
     * @param  array<array-key, mixed>  $config
     * @return array{problems: list<non-empty-string>, notices: list<non-empty-string>}
     */
    private function inspect(array $config, bool $routesOnly = false): array
    {
        $problems = $notices = [];
        if ($routesOnly) {
            $this->walk(['http' => ['routes' => ConfigRules::routeRules()]], $config, '', $problems, $notices);

            return ['problems' => $problems, 'notices' => $notices];
        }

        $configRules = new ConfigRules($this->pennantInstalled, new SubjectRules);
        $this->walk($configRules->rules(), $config, '', $problems, $notices);

        if (is_array($config['events'] ?? null)) {
            $eventRules = $configRules->eventRules($config['subjects'] ?? null);

            foreach ($config['events'] as $key => $entry) {
                $this->inspectEvent((string) $key, $entry, $eventRules, $problems, $notices);
            }
        }

        return ['problems' => $problems, 'notices' => $notices];
    }

    /**
     * @param  Rules  $rules  a rule (Closure) or a nested section (array) per key
     * @param  array<array-key, mixed>  $values
     * @param  list<non-empty-string>  $problems
     * @param  list<non-empty-string>  $notices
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
            $expected = $rule($values[$key]);
            if ($expected === null) {
                continue;
            }

            foreach (is_array($expected) ? $expected : [$expected] as $each) {
                $problems[] = Message::format(Message::PROBLEM, ['key' => $path, 'expected' => $each]);
            }
        }

        foreach (array_keys(array_diff_key($values, $rules)) as $key) {
            $notices[] = Message::format(Message::UNKNOWN_KEY, ['key' => $prefix.$key]);
        }
    }

    /**
     * @param  array<string, Closure(mixed): (non-empty-string|null)>  $rules  the per-event rules, built once for all events
     * @param  list<non-empty-string>  $problems
     * @param  list<non-empty-string>  $notices
     */
    private function inspectEvent(string $key, mixed $entry, array $rules, array &$problems, array &$notices): void
    {
        if (! ConfigRules::isEventKey($key)) {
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

        array_push($problems, ...$this->schemaRules->problems($key, $entry));

        foreach (array_keys(array_diff_key($entry, $rules)) as $field) {
            $notices[] = Message::format(Message::EVENT_UNKNOWN_KEY, ['event' => $key, 'field' => $field]);
        }
    }

    /**
     * @return list<non-empty-string>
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
     * @param  non-empty-list<non-empty-string>  $problems
     * @return non-empty-string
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
}
