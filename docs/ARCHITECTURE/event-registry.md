# Event registry

`Hdruk\EventAnalytics\Registry\EventRegistry` is the package's list of tracked events. It is a
singleton, built on first use from the published config's `events` only: the stub's default
events are never merged in.

## API

| Method | Returns |
|---|---|
| `all()` | Every `EventDefinition`, keyed by event key, in config order |
| `has($key)` | Whether the event is registered |
| `get($key)` | The `EventDefinition`; throws `UnknownEventException` for an unknown key |
| `forChannel($channel)` | The channel's events, keyed by event key, in config order |
| `forRouteName($name)` | A list of the events whose `routes` patterns match the route name, in config order, each once |

## Validation

Reading the events validates the config first (once per process, through `ConfigValidator`),
so every method throws `InvalidConfigException` while the config is unpublished or invalid,
whether or not tracking is switched on. The registry never builds a definition from an invalid
entry.

The validator alone records whether the config is valid. The registry asks it every time it reads the
events, which costs a property check once validated, and caches only the built definitions.

The exception is `forRouteName()` for a route no event tracks. It answers from an index of the
route patterns, read without validating, so a middleware that runs on every route costs nothing
on untracked ones. A route that an event does track validates the config as any other use does.

## `EventDefinition`

A readonly value object. `key` is the event key; `logName` and `event` are its two parts, split
on the `.`. Every other public property is a per-event config key in camelCase (`subject_types`
is `subjectTypes`) and takes the stub's documented default when the entry leaves it out.
`ConfigCoverageTest` fails if the properties and the stub's reference entry list different
fields.

The property types (in docblocks, checked by Larastan) are what config validation guarantees:
`key`, `logName` and `event` are non-empty lowercase strings, `description` is `null` or 1 to 129
lowercase letters, digits or `_`, `ability` is `null` or non-empty, `routes` holds non-empty
strings, `subjectTypes` holds cases of a
string-backed enum, and `maxPropertiesBytes` is `null` or 1 or more. Code using a definition can
rely on them.

A definition checks its own key too: the constructor throws an `InvalidArgumentException` unless
the key matches `EventDefinition::KEY_PATTERN` (`log_name.event`, each part 1 to 64 lowercase
letters, digits or `_`), so an invalid definition can't exist. Config validation uses the same
pattern. A validated config never fails this check; it protects code that builds a definition
directly.
