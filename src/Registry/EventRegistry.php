<?php

namespace Hdruk\EventAnalytics\Registry;

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Exceptions\UnknownEventException;
use Illuminate\Support\Str;

/**
 * The events the project tracks, built only from its published config: the events there are the
 * full set, never merged with the package's defaults.
 *
 * Reading the events validates the config first (once per process), so every method throws
 * InvalidConfigException while the config is unpublished or invalid. The one exception is
 * forRouteName() for a route no event tracks: it answers from an index of the route patterns
 * without validating, so a middleware on every route costs nothing on untracked ones.
 *
 * Every read of the events asks the validator first (cheap once validated); the registry caches
 * only the built definitions, never whether the config is valid.
 */
final class EventRegistry
{
    /** @var array<non-empty-lowercase-string, EventDefinition>|null keyed by event key, in config order */
    private ?array $definitions = null;

    /** @var array{exact: array<non-empty-string, list<string>>, wildcards: list<array{0: non-empty-string, 1: string}>}|null */
    private ?array $routeIndex = null;

    /** @var array<string, list<string>> route name => keys of the events that track it */
    private array $routeMatches = [];

    public function __construct(private readonly ConfigValidator $validator) {}

    /**
     * @return array<non-empty-lowercase-string, EventDefinition> keyed by event key, in config order
     *
     * @throws InvalidConfigException
     */
    public function all(): array
    {
        $this->validator->ensureValid();

        if ($this->definitions !== null) {
            return $this->definitions;
        }

        $events = ConfigDefaults::read('events');
        $this->definitions = [];

        // Validation guarantees string keys and array entries; the checks only narrow types.
        foreach (is_array($events) ? $events : [] as $key => $entry) {
            if (! is_string($key) || ! is_array($entry)) {
                continue;
            }

            // Keyed by the definition's key, which carries its checked type.
            $definition = EventDefinition::fromConfig($key, $entry);
            $this->definitions[$definition->key] = $definition;
        }

        return $this->definitions;
    }

    /**
     * @throws InvalidConfigException
     */
    public function has(string $key): bool
    {
        return array_key_exists($key, $this->all());
    }

    /**
     * @throws InvalidConfigException
     * @throws UnknownEventException
     */
    public function get(string $key): EventDefinition
    {
        return $this->all()[$key] ?? throw UnknownEventException::forKey($key);
    }

    /**
     * @return array<non-empty-lowercase-string, EventDefinition> keyed by event key, in config order
     *
     * @throws InvalidConfigException
     */
    public function forChannel(Channel $channel): array
    {
        return array_filter($this->all(), fn (EventDefinition $definition): bool => $definition->channel === $channel);
    }

    /**
     * The events whose `routes` patterns match a route name, in config order, each once.
     * Patterns use Str::is(), so `*` matches any characters, dots included.
     *
     * @return list<EventDefinition>
     *
     * @throws InvalidConfigException only when an event tracks the route
     */
    public function forRouteName(string $routeName): array
    {
        $keys = $this->routeMatches[$routeName] ??= $this->matchRoute($routeName);

        if ($keys === []) {
            return [];
        }

        return array_values(array_filter(
            $this->all(),
            fn (EventDefinition $definition): bool => in_array($definition->key, $keys, true),
        ));
    }

    /**
     * The keys of the events whose patterns match a route name: exact names first, then
     * wildcards, each in config order. A key repeats when more than one of its event's patterns
     * match (an exact name and a wildcard, two wildcards, or the same name listed twice);
     * forRouteName() returns each event once regardless.
     *
     * The keys come from the unvalidated route index, so forRouteName() validates the config
     * before it uses them.
     *
     * @return list<string>
     */
    private function matchRoute(string $routeName): array
    {
        $index = $this->routeIndex ??= $this->buildRouteIndex();
        $keys = $index['exact'][$routeName] ?? [];

        foreach ($index['wildcards'] as [$pattern, $key]) {
            if (Str::is($pattern, $routeName)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Indexes every event's route patterns, read straight from the config without validating it.
     * Entries that aren't well formed are skipped here; validation reports them when an event is
     * read. The event keys here are unvalidated, so they are only known to be strings.
     *
     * @return array{exact: array<non-empty-string, list<string>>, wildcards: list<array{0: non-empty-string, 1: string}>}
     */
    private function buildRouteIndex(): array
    {
        $index = ['exact' => [], 'wildcards' => []];
        $events = ConfigDefaults::read('events');

        foreach (is_array($events) ? $events : [] as $key => $entry) {
            $patterns = is_array($entry) && is_array($entry['routes'] ?? null) ? $entry['routes'] : [];

            foreach ($patterns as $pattern) {
                if (! is_string($pattern) || $pattern === '') {
                    continue;
                }

                if (str_contains($pattern, '*')) {
                    $index['wildcards'][] = [$pattern, (string) $key];

                    continue;
                }

                $index['exact'][$pattern][] = (string) $key;
            }
        }

        return $index;
    }
}
