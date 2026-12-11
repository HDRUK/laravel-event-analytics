# Configuration

The package's config is **publish-only**. Publish it once:

```bash
php artisan vendor:publish --tag=event-analytics-config
```

This copies `config/event-analytics.php` into the project. From then on the project's copy is
the only source of settings: the package never merges its own copy into it, and package upgrades
never change it. Each key is explained by the comments in the file.

## Unpublished config

Until the config is published, the package registers no routes, and any use of it throws an
`InvalidConfigException` naming the `vendor:publish` command. The application still boots.
A config counts as published when it has a `config_version` key.

## Validation

The config is validated on first use, **once per process**, not when the application boots.
(Under Octane a worker validates once and keeps the result until it restarts.)

If the config breaks a rule, every use of the package throws an `InvalidConfigException`, in
every environment and whatever `strict` says. The first failure writes one line to the log, at
error level, with the same message as the exception: the first problem, how many more there
are, and a pointer to `php artisan event-analytics:list --validate`, which lists them all.
Messages name the key and the expected type, never the value, which could be a secret.

The rules:

| Kind of key | Accepted |
|---|---|
| Switches (`tracking_enabled`, `enabled`, …) | `true` or `false` only. An empty env value is invalid. |
| `strict` | `true`, `false` or `null` |
| Sizes, limits and `config_version` | Whole numbers of 1 or more (`settings.cache_ttl`: 0 or more) |
| `write_mode`, `channel` | Enum cases (`WriteMode::Sync`, `Channel::Server`), never strings |
| Class names (`driver`, `user_resolver`, `sanitiser`) | A class implementing the named interface |
| `subjects` | `null`, or a string-backed enum implementing `TrackableSubject` |
| Route `prefix` | Letters, digits, `_`, `-` and `/`; it may be empty |
| Route `path` | Letters, digits, `_`, `-` and `/`; not empty |
| Route `name` | Letters, digits, `_`, `-` and `.`; not empty |
| Route `middleware`, event `routes` | Arrays of non-empty strings |
| Schema `token` | `null` or any string (empty means the schema route answers 404) |
| Event entries | Arrays with a `schema` naming a `Schema` subclass; every other key is optional |

`PennantTrackingGate` (or a subclass) as `global.driver` also needs `laravel/pennant` installed.

These never block tracking and are reported only by `--validate`:

- **Missing keys** take the package defaults (`ConfigDefaults`). A missing `events` key means no
  events are tracked.
- **Unknown keys** are ignored, so a typo in a key name silently has no effect until you run
  `--validate`.
- **A `config_version` mismatch**: see [Upgrading](upgrading.md).

## Routes

The routes are registered when the application boots, only if the config is published and every
`http.routes.*` key is valid; other keys are not checked at boot. A disabled route
(`enabled => false`) is not registered. The schema route is disabled by default.

Removing a route's section doesn't disable it: its keys take their defaults. Set `enabled` to
`false` instead. A missing key always means "use the default", so that a config published for an
older release keeps working after an upgrade that adds keys. The package can't tell a key you
removed from one your config never had.

## Environment variables

Only switches and the schema token come from env by default; class names never do. See
[`.env.example`](.env.example).

`write_mode` and `channel` take enum cases, never strings. To set one from env, convert it in
your published config with `tryFrom()`:

    'write_mode' => WriteMode::tryFrom(env('EVENT_ANALYTICS_WRITE_MODE', 'sync')),

An unrecognised value becomes `null`, which validation reports as an invalid `write_mode`.
`from()` would throw while the config loads and stop the application booting.

A per-event `write_mode` is the exception: there `null` means "use the global write mode", so a
mistyped value falls back to it silently. Use `from()` for a per-event value, or set it from env
only at the global level.
