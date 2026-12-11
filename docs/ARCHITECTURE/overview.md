# Architecture overview

How a tracked event becomes a row in Spatie's `activity_log` table, and the rules every path
follows.

## Components

```text
GET tracked_events/schemas
  └─ EnsureTrackingEnabled ─► VerifyServerToken ─► your route middleware ─► SchemaController
                                                                     └─► SchemaExporter
POST tracked_events
  └─ EnsureTrackingEnabled ─► your route middleware ─► TrackedEventController
       (off: the undefined-route 404)                     │ size, user, rate limit, envelope,
                                                          │ requires_auth, subject, ability
                                                          ▼
route hit ──► track-event: / TrackRegisteredRoutes        │
                handle(): the time; terminate(), after    │
                the response: status, route name ─────────┤ trackFromHttp(): extraction
                                                          ▼ after step 4, then sanitising
server code ──► EventTracker (facade: EventAnalytics)
                 │  1. config valid?           ConfigValidator
                 │  2. tracking on?            Spatie's logging, TrackingGate
                 │  3. event registered?       EventRegistry
                 │  4. event enabled?          EventSettingsRepository
                 │  5. properties valid?       the event's Schema (and a verb's subject),
                 │                             then PropertyNormaliser for storage
                 │  6. causer?                 TrackingGate, EventSettingsRepository, ResolvesTrackingUser
                 │  7. write mode              ActivityWriter::writeWithMode()
                 ├─ sync ─────────────────────────────────┐
                 ├─ defer ─► after the response ──────────┤
                 └─ queue ─► WriteTrackedEvent (a worker) ┤
                                                          ▼
                      ActivityWriter::write() ──► activity() ──► activity_log
```

| Component | Role |
|---|---|
| `Tracking\EventTracker` | The engine. A singleton, used through the `EventAnalytics` facade or injected. Every entry point runs the steps above, in that order. |
| `Writing\ActivityWriter` | Writes each row in its write mode (now, after the response, or by dispatching `WriteTrackedEvent`), through Spatie's `activity()` builder. The only code that touches Spatie. |
| `Jobs\WriteTrackedEvent` | The `queue` write mode's job: writes a `PendingEvent`, retrying a failed write. |
| `Registry\EventRegistry` | The events in the published config. See [Event registry](event-registry.md). |
| `Contracts\TrackingGate` | The two global switches: tracking and attribution. |
| `Contracts\EventSettingsRepository` | Per-event overrides of `enabled` and `track_causer`. |
| `Contracts\ResolvesTrackingUser` | Finds the user for a request; `Auth\DefaultTrackingUserResolver` reads the guard in `http.guard`. |
| `Schemas\Schema` | Each event's property rules. `validate()` checks the properties against them. |
| `Schemas\PropertyNormaliser` | Stores each validated `integer` or `boolean` value as that type, and leaves out empty text, so every row of an event has the same shape. See [how properties are stored](../CONVENTIONS/adding-or-changing-events.md#how-properties-are-stored). |
| `Http\Middleware\EnsureTrackingEnabled` | First on both routes: answers an undefined route's 404 while tracking is off or the config is invalid. |
| `Http\Controllers\TrackedEventController` | The tracked-events endpoint (`httpTrack()`). Runs the request checks, then `track()` with the user it resolved as the causer. See [the HTTP endpoint](#the-http-endpoint). |
| `Http\Middleware\VerifyServerToken` | Second on the schema route: answers an undefined route's 404 unless the request holds the configured token. |
| `Http\Controllers\SchemaController` | The schema route (`exportedSchemas()`). See [the schema route](#the-schema-route). |
| `Export\SchemaExporter` | The exported events and their version, for the schema route and the `export` command. Also decides which events may be sent over HTTP: exactly the ones it exports. |
| `Console\Commands\ListCommand`, `ToggleCommand`, `ExportCommand` | The `event-analytics:list`, `toggle` and `export` commands. Each checks the config first, through `Console\Concerns\ChecksConfig`. See [commands](../SETUP/commands.md). |
| `Export\RulesToJsonSchema` | Converts a schema's rules to JSON Schema, and lists the rules it can't. |
| `Http\Middleware\TrackEvent` | `track-event:{key}` or `track-event:{key},{key}`: tracks the listed events on a route, after the response. See [the middleware](#the-middleware). |
| `Http\Middleware\TrackRegisteredRoutes` | Tracks the events whose `routes` match the route's name, after the response. |
| `Http\Concerns\TracksAfterResponse` | What both middleware share: the time in `handle()`, the status check and the calls to the tracker in `terminate()`. |
| `Tracking\TrackingContext` | What a schema's extractors read: the request, and the response with its JSON decoded once. |
| `Http\UndefinedRoute` | Every 404 the package's routes give: the host's own undefined-route response, made by Laravel's router. `afterFailure()` reports a tracking failure first, without its cause. |
| `Http\Requests\TrackedEventRequest` | The body's rules: `event`, `subject` and `properties`, and nothing else. A plain class, not a `FormRequest`, so nothing decodes the body before the size check. |
| `Contracts\SanitisesInput` | Cleans untrusted strings before validation; `Security\DefaultInputSanitiser` by default (`http.sanitiser`). |

## Rules every path follows

- **One insert path.** Every row is written by `ActivityWriter::write()`: now or after the
  response through `writeWithMode()`, which only `EventTracker` calls, after the switches and
  validation; or by the queued job.
- **The row is exactly what was validated.** The writer sets the subject and causer columns
  from the captured type and ID, without loading either model, so a model's `tapActivity()`
  hook never runs, and Spatie can't fill a description placeholder such as `:causer.name` from
  either model.
  The causer columns are set even when they are empty, replacing the user Spatie adds by
  default, and `batch_uuid` is always empty, even inside a host's `LogBatch`.
- **Timestamps** are stored in the app's timezone (`app.timezone`), like the host's other rows.
- **Nothing belonging to a request is kept between calls.** `EventTracker` is a singleton, and
  under Octane each request runs in its own copy of the application, so the tracker resolves the
  gate, the settings repository, the user resolver, the request and the schema from the current
  container on every call. Only the config validator and the registry (one per process by
  design) and the stateless writer are held.
- **The description** is the event's `description` if the config sets one, otherwise the
  singular log name, an underscore and the event (`pages.viewed` → `page_viewed`). No caller can
  set it. A configured description is an identifier too (lowercase letters, digits and `_`), so
  it can't hold a Spatie placeholder such as `:properties.path`, and is the same on every row.

## Write modes

Everything up to the write runs during the call, in every mode: the switches, validation and
the causer, so the row holds what was true then. The mode only changes when the row is written,
never whether it is or what it holds.

| Mode | Written | Result |
|---|---|---|
| `sync` (default) | During the call | `Written`, with the row's `activityId` |
| `defer` | After the response is sent, through Laravel's `defer()`, even for a 4xx or 5xx response; in a command or job, when it finishes | `Deferred` |
| `queue` | By a queue worker, from a `WriteTrackedEvent` job dispatched during the call on `queue.connection` and `queue.name` | `Queued` |

- **`defer` needs Laravel's `InvokeDeferredCallbacks` middleware**, which Laravel 11 and later
  register by default.
- **The job holds only scalars**: the `PendingEvent`, with the subject's and causer's type and
  ID, and the time of the call. A subject deleted before the job runs is still written, and
  the row's `created_at` is when the call was made, however long the job waited.
- **The job tries three times**, waiting 5 seconds before the second attempt and 30 before the
  third. A retry follows only a failed insert, so a duplicate row is unlikely but possible. On
  Laravel's `sync` queue connection, often used locally and in tests, the job runs inside the
  call and can't be retried, so its first failure is reported at once.
- **Database transactions:** a `sync` row written inside a transaction that is rolled back is
  removed with it. A `defer` row is written after the response, outside the transaction, so it
  stays. A `queue` job stays dispatched, unless your queue stores jobs in the same database
  connection, or the connection's `after_commit` is on: then the rollback removes the job too.
  Track after the operation succeeds and outside the transaction, and every mode gives the same
  rows.

## Unsuccessful responses

What is tracked when a request doesn't succeed depends on the entry point:

- **Middleware** (`track-event:` and `TrackRegisteredRoutes`) track only a 2xx or 3xx response.
  A 4xx or 5xx response, including a 500 from an exception in the controller, tracks nothing,
  reports nothing and logs nothing.
- **Service calls** are recorded if they are reached, whatever the response later turns out to
  be: a call made before the controller fails still writes its row. Track after the operation
  has succeeded, and record a failure as its own `server` event if reports need it.
- **The endpoint** stores nothing for a request it answers with a 4xx.

Outside a database transaction, the write mode never changes which rows are written: a request
that ends in a 4xx or 5xx after a service call gives the same rows in `sync`, `defer` and
`queue`.

## The HTTP endpoint

`POST {prefix}/tracked_events` accepts `interaction` events only. The request checks, and why
they run in that order, are in [Security](../CONVENTIONS/security.md#the-tracking-endpoint).

| Status | When | Body |
|---|---|---|
| 201 | Written (`sync`) | `{"status":"written"}` |
| 202 | Accepted (`defer` or `queue`) | `{"status":"accepted"}` |
| 401 | The event has `requires_auth` and there is no user | Laravel's standard |
| 403 | The event's `ability` failed and the body names no subject | Laravel's standard |
| 404 | Tracking is off or the config is invalid; the user resolver, gate or settings repository threw; a `sync` write failed; the subject doesn't exist; or the `ability` failed for a subject. Always the router's 404 for an undefined route | Laravel's standard |
| 413 | The body is over `http.max_body_bytes` | Laravel's standard |
| 422 | Malformed JSON, JSON nested too deep or invalid UTF-8 (all on `body`); an unknown, switched-off or `server` event (the same message for all three); a bad `subject`; invalid properties; any other top-level key | Laravel's validation format |
| 429 | Over `http.rate_limit_per_minute` | Laravel's standard, with `Retry-After` |

A response never holds the activity ID, the reason a request was refused, or whether tracking
is on. The 422 is the same in strict and non-strict mode, and an error that strict mode would
throw from a server call gives the 404 instead. A request that ends in a 4xx stores nothing.

## The schema route

`GET {prefix}/tracked_events/schemas` is off by default (`http.routes.schemas.enabled`). It is
for front-end servers, which fetch it at build or start time, or on a timer, and cache it. Only
a request with the configured token gets past `VerifyServerToken`; see
[Security](../CONVENTIONS/security.md#the-schema-route).

It answers 200 with the `interaction` events that are enabled (the settings repository's
override if there is one), in config order. These are exactly the events the endpoint accepts.

```json
{
  "version": "<64 lowercase hex characters>",
  "events": {
    "pages.viewed": {
      "log_name": "pages", "event": "viewed",
      "requires_auth": false, "subject_types": [],
      "properties": {"type": "object", "additionalProperties": false,
                     "properties": {"path": {"type": "string", "maxLength": 2048, "pattern": "…"}},
                     "required": ["path"]}
    }
  }
}
```

- `subject_types` lists the backing values of the event's subject types.
- `version` is the SHA-256 of `events` encoded without escaped slashes or unicode, as the body
  is. It changes whenever an event is added, removed, switched on or off, or its schema
  changes, so a client can compare it to tell when to refresh. `events` is always an object:
  with no events it is `{}`, not a 404.
- The package sets no cache or CORS headers of its own.

Anything else gets an undefined route's 404: tracking off, the config invalid, a missing or
wrong token, or the gate or settings repository throwing (reported).

## The middleware

`track-event:{key}` and `TrackRegisteredRoutes` do their work after the response has been sent.
`handle()` passes the request on and records the time (`track-event:` also collects the
route's keys, each once, as `terminate()` doesn't get the middleware's parameters);
`terminate()` does the rest:

1. returns at once for a 4xx or 5xx response, or if `handle()` never ran;
2. finds the events: the collected keys (all taken by the first `terminate()`), or the events
   matching the route's name. An unnamed or untracked route stops here, without a query or
   config validation;
3. calls `EventTracker::trackFromHttp()` for each, which runs the tracker's steps with the
   schema's `fromHttp()` and `subjectFromHttp()` after both switches, then the sanitiser, then
   validation. The causer is the user the resolver finds for the request, and the time is the
   one `handle()` recorded.

From middleware, `sync` and `defer` both write at once, as the response has gone; `queue`
dispatches the job. A `sync` row isn't part of any transaction the controller opened, which has
finished by then. In non-strict mode the middleware never throws; with an unpublished or invalid
config it writes nothing and logs nothing of its own.

The client doesn't wait for `terminate()` on PHP-FPM, FrankenPHP or Octane. On other servers it
may.

## Switch precedence

The switches are checked before anything about the call's input, so an event that is switched
off never reports or throws for bad input, even in strict mode. An invalid config still throws
first, whatever the switches say.

| Global tracking | Global attribution | Event `enabled` | Event `track_causer` | Result |
|---|---|---|---|---|
| off (or Spatie's logging off) | any | any | any | `Skipped(disabled_globally)` |
| on | any | off | any | `Skipped(disabled_event)` |
| on | off | on | any | row, no causer |
| on | on | on | off | row, no causer |
| on | on | on | on | row with the causer |

Spatie's logging is off when `activitylog.enabled` is `false`, or after
`activity()->disableLogging()`, which hosts often call in seeders and imports. Spatie won't write
then anyway, so the package skips quietly rather than reporting a failed write. A deferred or
queued write that finds Spatie's logging switched off after the call is reported as a write
error: the row was expected.

An event's `enabled` and `track_causer` are the settings repository's override if it has one,
otherwise the config's value.

## The causer

The causer is the `causer` option if the call passes one (`null` means no causer), otherwise
the user the `ResolvesTrackingUser` class finds for the current request. Code with no signed-in
user, such as a queued job, gets no causer unless it passes one. A user is stored only if it is
an Eloquent model. The resolver isn't called when attribution is off for the event.

## Errors

| Error | Result | Non-strict | Strict |
|---|---|---|---|
| The config is unpublished or invalid | — | throws `InvalidConfigException` | the same |
| The event isn't registered | `Failed(unknown_event)` | reported | throws `UnknownEventException` |
| The properties fail the schema or the size limit | `Failed(invalid_properties)`, with `errors` | reported | throws `ValidationException` |
| A verb's subject doesn't match its log name | `Failed(invalid_subject)` | reported | throws `ValidationException` on `subject` |
| The gate, settings repository or user resolver throws | `Skipped(gate_error)` | reported; nothing written | throws `TrackingFailedException` |
| The row can't be written (`sync`), or the job can't be dispatched (`queue`) | `Failed(write_error)` | reported | throws `TrackingFailedException` |
| A deferred write fails | — (the call returned `Deferred`) | reported | reported: the response has gone, so there is no caller to throw to |
| A queued job's write fails | — (the call returned `Queued`) | retried; only the third failure is reported, once, and the job then fails with that same exception (on the `sync` connection, the first, as it can't be retried) | the same |
| Any of the errors above, over HTTP | — | see [the HTTP endpoint](#the-http-endpoint) | the same: a 422 for bad input; a 404 for an invalid config, a driver error or a write error |

Strict mode is `strict` in the config; `null` means on in the `local` and `testing`
environments and off elsewhere.

**Reports never carry values.** The package reports a `TrackingFailedException` holding only the
event key (none, when the endpoint fails before it reads the body), the status, the reason and
the class of the exception that caused it, never the exception itself: a database error's message holds the SQL bindings, and a validation error can
echo input. In strict mode, a `TrackingFailedException` chains its cause only in the `local` and
`testing` environments, so forcing `strict` on in production never logs values either.

A `Failed(invalid_properties)` result's `errors` are the validation messages, keyed
`properties.<path>`, or `properties` for the size limit. They never hold the values, as long as
the schema's own messages don't (see
[Adding or changing events](../CONVENTIONS/adding-or-changing-events.md#messages)).
