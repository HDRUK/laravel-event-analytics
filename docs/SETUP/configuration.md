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
are, and a pointer to `php artisan event-analytics:list --validate`, which lists them all (see
[commands](commands.md)). Messages name the key and the expected type, never the value, which
could be a secret.

The rules:

| Kind of key | Accepted |
|---|---|
| Switches (`tracking_enabled`, `enabled`, …) | `true` or `false` only. An empty env value is invalid. |
| `strict` | `true`, `false` or `null` |
| Sizes, limits and `config_version` | Whole numbers of 1 or more (`settings.cache_ttl`: 0 or more) |
| `write_mode`, `channel` | Enum cases (`WriteMode::Sync`, `Channel::Server`), never strings |
| Class names (`driver`, `user_resolver`, `sanitiser`) | A class implementing the named interface |
| `subjects` | `null`, or a string-backed enum implementing `TrackableSubject` whose every case's `modelClass()` returns an existing Eloquent model class |
| Event `subject_types` | Cases of the `subjects` enum (never strings, not even the backing value); empty while `subjects` is `null` |
| Route `prefix` | Letters, digits, `_`, `-` and `/`; it may be empty |
| Route `path` | Letters, digits, `_`, `-` and `/`; not empty |
| Route `name` | Letters, digits, `_`, `-` and `.`; not empty |
| Route `middleware`, event `routes` | Arrays of non-empty strings |
| Schema `token` | `null` or any string (empty means the schema route answers 404) |
| Event keys | `log_name.event`: two parts of 1 to 64 lowercase letters, digits or `_`, joined by one `.` |
| Event `description` | `null`, or 1 to 129 lowercase letters, digits or `_`, like the default (`page_viewed`). No spaces or placeholders, so every row of the event has the same description |
| Event entries | Arrays with a `schema` naming a `Schema` subclass; every other key is optional |
| Interaction event schemas | Rules within the exportable rule subset: flat properties, one type rule each (see [the exportable rule subset](../CONVENTIONS/adding-or-changing-events.md#interaction-schemas-the-exportable-rule-subset)). Server event schemas may use any Laravel rule, including rules that query when they validate, such as `exists:` |
| Every schema's `rules()` | Must build its rules without side effects or database queries: `exists:datasets,id` is fine on a server schema (it queries only when a value is checked), `Rule::in(Dataset::pluck('slug'))` never is (it queries while the rules are built). `rules()` runs during config validation for every event; if it throws or queries the database, the event is invalid (see [why](../CONVENTIONS/adding-or-changing-events.md#why-rules-must-not-query)) |

`PennantTrackingGate` (or a subclass) as `global.driver` also needs `laravel/pennant` installed.

Every case of the `subjects` enum is checked, including cases no event lists yet, so a broken
case is found before an event starts using it. Each broken case is one problem naming the case
(`subjects case TrackingSubject::Dataset …`), and each event listing broken cases is one more,
naming the event and those cases, so you can see which events it affects.

### Example

A published config with these mistakes (the rest of the file is the stub's defaults):

```php
'global' => [
    'tracking_enabled' => 'false',                // a string, not false
    // …
],
// 'max_properties_bytes' => 2048,                // removed…
'max_propertes_bytes' => 2048,                    // …and re-added with a typo
'http' => [
    'routes' => [
        'tracked_events' => [
            'path' => 'tracked events',           // a space
            // …
        ],
    ],
    // …
],
'subjects' => App\Enums\TrackingSubject::class,  // Dataset::modelClass() returns 'App\Models\Datset'
'events' => [
    'Datasets.viewed' => [                        // uppercase in the key
        'schema' => Schemas\EmptySchema::class,
        'channel' => 'interaction',               // a string, not Channel::Interaction
    ],
    'datasets.downloaded' => [
        'schema' => Schemas\EmptySchema::class,
        'subject_types' => ['dataset'],           // a string, not TrackingSubject::Dataset
        'requires_login' => true,                 // not a per-event key
    ],
    'datasets.shared' => [
        'schema' => Schemas\EmptySchema::class,
        'subject_types' => [TrackingSubject::Dataset, TrackingSubject::User],
    ],
    'links.clicked' => [
        'schema' => App\Tracking\Schemas\LinkClickedSchema::class, // rules(): ['url' => ['required', 'url']]
        'channel' => Channel::Interaction,
    ],
],
```

The first use of the package throws an `InvalidConfigException`, and logs one error line, with
this message:

```text
Invalid event-analytics config: global.tracking_enabled must be true or false, and 8 more problems; run php artisan event-analytics:list --validate.
```

`--validate` then lists everything it finds. The problems, which stop tracking:

```text
global.tracking_enabled must be true or false.
http.routes.tracked_events.path must be a non-empty string of letters, digits, _, - and / only.
subjects case TrackingSubject::Dataset must return an existing Eloquent model class from modelClass().
event "Datasets.viewed": the key must be log_name.event, each part 1 to 64 lowercase letters, digits or _.
event "Datasets.viewed": channel must be a Channel case.
event "datasets.downloaded": subject_types must be an array of TrackingSubject cases.
event "datasets.shared": subject_types lists TrackingSubject::Dataset, whose modelClass() must return an existing Eloquent model class.
event "links.clicked": property "url": rule "url" is outside the exportable rule subset: it accepts javascript: and data: URLs; use SafeUrl.
event "links.clicked": property "url": it needs exactly one type rule (string, integer, boolean, list, uuid, Rule::enum or a rule class such as SafePath), and has none.
```

Replacing `url` with `new SafeUrl` fixes both `links.clicked` problems: it is the type rule, and
it is in the exportable rule subset.

And the notices, which don't stop tracking but are easy to miss: the typo means the
`max_properties_bytes` you set is ignored and the default is used instead.

```text
max_properties_bytes is missing: the package default is used.
Unknown key max_propertes_bytes: it is ignored.
event "datasets.downloaded": unknown key requires_login: it is ignored.
```

## Events

The events in your published config are the full set the package tracks: they are never merged
with the stub's defaults, so an event you delete is no longer tracked. An event key is split on
its `.` into the activity log's `log_name` and `event`: `datasets.viewed` is logged with
`log_name` `datasets` and `event` `viewed`.

Each entry's `routes` lists route-name patterns for `TrackRegisteredRoutes` (see
[Tracking routes with middleware](../CONVENTIONS/adding-or-changing-events.md#tracking-routes-with-middleware)),
where `*` matches any characters, dots included: `datasets.*` matches `datasets.index` and
`datasets.files.show`. A pattern without `*` matches that route name only.

These never block tracking and are reported only by `--validate`:

- **Missing keys** take the package defaults (`ConfigDefaults`). A missing `events` key means no
  events are tracked.
- **Unknown keys** are ignored, so a typo in a key name silently has no effect until you run
  `--validate`.
- **A `config_version` mismatch**: see [Upgrading](upgrading.md).

## Global switches and per-event settings

Two classes named in the config decide whether an event is tracked. Each is resolved from the
container on use, so it can take constructor dependencies, and a project can bind it. Class
names go in the published config only, never in env.

### The global switches: `global.driver`

A `TrackingGate` gives the two global switches: event tracking, and attribution (whether the
signed-in user is stored as the causer).

- **`ConfigTrackingGate`** (the default) reads `global.tracking_enabled` and
  `global.attribution_enabled`, which the stub takes from env.
- **`PennantTrackingGate`** reads two Pennant flags in the null scope, named by
  `global.pennant.tracking_flag` and `global.pennant.attribution_flag`. It needs
  `laravel/pennant`. Seed both flags in your own way (a seeder that inserts missing flags, a
  deployment step or a migration), or define them in code. A flag that is neither defined nor
  stored is an error, not "off": the package stops tracking and reports it, and the routes
  answer 404, until the flag exists. A flag created during a request or queue job is read from
  the next one. If your flag seeder deletes flags it doesn't know, add the
  two names to its list.
- **Your own class**, implementing `Hdruk\EventAnalytics\Contracts\TrackingGate`, for another
  flag system.

### Per-event overrides: `settings.driver`

An `EventSettingsRepository` can override an event's `enabled` and `track_causer`. An override
wins over the event's value in the config; with no override, the config's value applies.

- **`ConfigEventSettingsRepository`** (the default) has no overrides, and is read-only.
- **`DatabaseEventSettingsRepository`** stores overrides in a `tracked_event_settings` table.
  Publish its migration and run it:

  ```bash
  php artisan vendor:publish --tag=event-analytics-migrations
  php artisan migrate
  ```

  The table is created on the activity log's connection (`activitylog.database_connection`),
  beside `activity_log`. Publishing again doesn't add a second copy of the migration. Reads are
  cached in `settings.cache_store` (`null` for the default store) for `settings.cache_ttl`
  seconds; `0` turns the cache off. Changing or removing an override clears that event's cached
  read, on every server that shares the cache store. With a cache store each server keeps to
  itself, such as `array` or `file` on several servers, the others see a change only once their
  cache expires.
- **Your own class**, implementing `Hdruk\EventAnalytics\Contracts\EventSettingsRepository`.
  Make `set()` and `reset()` throw `LogicException` if it is read-only.

`php artisan event-analytics:toggle` sets and clears overrides in a writable repository, and
`event-analytics:list` shows each event's effective values and where they come from (see
[commands](commands.md)).

If a driver throws (the database is down, or a Pennant flag is missing), nothing is written: the
package fails closed and reports the error.

## Strict mode, write mode and size limits

- **`strict`**: whether tracking failures throw instead of being reported. `null` (the default)
  means on in the `local` and `testing` environments and off elsewhere. Strict mode throws for
  bad input (an unknown event, invalid properties, a verb's subject that doesn't fit) and for
  driver and write errors; see [the error table](../ARCHITECTURE/overview.md#errors).
- **`write_mode`**: when rows are written. `WriteMode::Sync` (the default) writes during the
  call, `WriteMode::Defer` after the response is sent, and `WriteMode::Queue` from a queue job.
  An event can set its own `write_mode`, which replaces the global one; there is no per-call
  choice. See [Write modes](../ARCHITECTURE/overview.md#write-modes).
- **`queue.connection`** and **`queue.name`**: where `Queue` mode dispatches its job; `null`
  uses your app's default connection and that connection's default queue.
- **`max_properties_bytes`**: the largest an event's properties may be, measured as the stored
  JSON. An event can set its own, which replaces the global value.

## The causer

When attribution is on (see [the switch precedence](../ARCHITECTURE/overview.md#switch-precedence)),
the causer is the user a `ResolvesTrackingUser` class finds for the current request, unless the
call passes a `causer` option.

- **`http.guard`**: the auth guard the default resolver reads; `null` for the default guard.
- **`http.user_resolver`**: a class implementing
  `Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser`, replacing the default. Use one for
  users who authenticate with a token your auth middleware doesn't check on every route, or to
  return `null` for users who have declined attribution (see
  [Personal data](../CONVENTIONS/security.md#personal-data)). A resolver that throws is a driver
  error: nothing is written and the error is reported.

A user is stored only if it is an Eloquent model; any other `Authenticatable` gives no causer.

## The tracking endpoint

These keys apply to `POST {prefix}/tracked_events` only. Why each check exists, and the order
they run in, is in [Security](../CONVENTIONS/security.md#the-tracking-endpoint).

- **`http.max_body_bytes`** (default 8,192): the largest request body, in bytes, checked from
  `Content-Length` and from the body itself before the JSON is decoded. Larger bodies get 413.
  Cap the body size at your web server too: your app's global middleware may decode the body
  first.
- **`http.max_json_depth`** (default 8): how deeply the JSON may nest. The body object is the
  first level, so the default allows the body, `properties` and six more levels. Deeper JSON
  gets 422.
- **`http.rate_limit_per_minute`** (default 60): requests a minute per signed-in user, or per
  client IP for anonymous requests. A front-end that sends events through its own server shares
  one count for all its anonymous visitors: see
  [the rate limit and the IP it sees](../CONVENTIONS/security.md#rate-limiting-and-the-ip-it-sees).
- **`http.sanitiser`**: a class implementing `Hdruk\EventAnalytics\Contracts\SanitisesInput`,
  replacing `DefaultInputSanitiser`. It can't be switched off. See
  [replacing it](../CONVENTIONS/security.md#the-sanitiser).
- **`http.routes.tracked_events.middleware`** (default `['api']`): your middleware for the route,
  such as authentication. The package's `EnsureTrackingEnabled` always runs before it, so while
  tracking is off, your middleware doesn't run and the route answers an undefined route's 404,
  never a 401. The same applies to the schema route.
- **`http.routes.schemas.token`** (default: `EVENT_ANALYTICS_SCHEMA_TOKEN` from env): the token
  front-end servers send in the `X-Event-Analytics-Token` header. Unset or empty, the schema
  route answers 404 to every request. See [the schema route](../CONVENTIONS/security.md#the-schema-route).
- **`http.routes.schemas.middleware`** (default `['api']`): your middleware for the schema
  route, such as an IP allow-list. It runs after `EnsureTrackingEnabled` and the token check, so
  a caller without the token never reaches it.

An event's own keys decide who may send it over HTTP. All three are ignored for server calls and
middleware:

- **`subject_types`** (default `[]`): the cases of the `subjects` enum a request may name as the
  subject, for example `[TrackingSubject::Dataset]`. A request names one as
  `{"type": "dataset", "id": 123}`: the case's backing value, and the record's route key, an
  integer or a string of at most 64 characters. With `[]`, a request that sends a subject
  gets 422.
- **`requires_auth`** (default `false`): with `true`, a request with no user gets 401.
- **`ability`** (default `null`): a gate ability the user must pass, given the subject's record
  if the request names one. A failure gets 404 when the request names a subject, the same as a
  missing record, and 403 when it doesn't. For an anonymous request the gate is asked with no
  user, which Laravel denies unless the ability's callback accepts a `null` user.

Only `interaction` events are accepted. An unknown event, a `server` event, and an event
switched off for this event only all get the same 422.

## Routes

The routes are registered when the application boots, only if the config is published and every
`http.routes.*` key is valid; other keys are not checked at boot. A disabled route
(`enabled => false`) is not registered. The schema route is disabled by default.

Both routes check that the config is valid and tracking is on before anything else. While it is
invalid, or tracking is off, they answer exactly as an undefined route would.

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
