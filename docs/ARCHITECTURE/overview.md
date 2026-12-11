# Architecture overview

How a tracked event becomes a row in Spatie's `activity_log` table, and the rules every path
follows.

## Components

```text
server code ──► EventTracker (facade: EventAnalytics)
                 │  1. config valid?           ConfigValidator
                 │  2. tracking on?            activitylog.enabled, TrackingGate
                 │  3. event registered?       EventRegistry
                 │  4. event enabled?          EventSettingsRepository
                 │  5. properties valid?       the event's Schema (and a verb's subject)
                 │  6. causer?                 TrackingGate, EventSettingsRepository, ResolvesTrackingUser
                 │  7. write mode
                 ├─ sync ─────────────────────────────────┐
                 ├─ defer ─► after the response ──────────┤
                 └─ queue ─► WriteTrackedEvent (a worker) ┤
                                                          ▼
                              ActivityWriter ──► activity() ──► activity_log
```

| Component | Role |
|---|---|
| `Tracking\EventTracker` | The engine. A singleton, used through the `EventAnalytics` facade or injected. Every entry point runs the steps above, in that order. |
| `Writing\ActivityWriter` | Writes one row through Spatie's `activity()` builder. The only code that touches Spatie. |
| `Jobs\WriteTrackedEvent` | The `queue` write mode's job: writes a `PendingEvent`, retrying a failed write. |
| `Registry\EventRegistry` | The events in the published config. See [Event registry](event-registry.md). |
| `Contracts\TrackingGate` | The two global switches: tracking and attribution. |
| `Contracts\EventSettingsRepository` | Per-event overrides of `enabled` and `track_causer`. |
| `Contracts\ResolvesTrackingUser` | Finds the user for a request; `Auth\DefaultTrackingUserResolver` reads the guard in `http.guard`. |
| `Schemas\Schema` | Each event's property rules. |

## Rules every path follows

- **One insert path.** Every row is written by `ActivityWriter::write()`, and only
  `EventTracker` (directly, after the response, or through its job) calls it, after the
  switches and validation.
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
  third. A retry follows only a failed insert, so a duplicate row is unlikely but possible.
- **Database transactions:** a `sync` row written inside a transaction that is rolled back is
  removed with it. A `defer` row is written after the response, outside the transaction, so it
  stays. A `queue` job stays dispatched, unless your queue stores jobs in the same database
  connection, or the connection's `after_commit` is on: then the rollback removes the job too.
  Track after the operation succeeds and outside the transaction, and every mode gives the same
  rows.

## Switch precedence

The switches are checked before anything about the call's input, so an event that is switched
off never reports or throws for bad input, even in strict mode. An invalid config still throws
first, whatever the switches say.

| Global tracking | Global attribution | Event `enabled` | Event `track_causer` | Result |
|---|---|---|---|---|
| off (or `activitylog.enabled` false) | any | any | any | `Skipped(disabled_globally)` |
| on | any | off | any | `Skipped(disabled_event)` |
| on | off | on | any | row, no causer |
| on | on | on | off | row, no causer |
| on | on | on | on | row with the causer |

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
| A queued job's write fails | — (the call returned `Queued`) | retried; only the third failure is reported, once, and the job then fails with that same exception | the same |

Strict mode is `strict` in the config; `null` means on in the `local` and `testing`
environments and off elsewhere.

**Reports never carry values.** The package reports a `TrackingFailedException` holding only the
event key, the status, the reason and the class of the exception that caused it, never the
exception itself: a database error's message holds the SQL bindings, and a validation error can
echo input. In strict mode, a `TrackingFailedException` chains its cause only in the `local` and
`testing` environments, so forcing `strict` on in production never logs values either.

A `Failed(invalid_properties)` result's `errors` are the validation messages, keyed
`properties.<path>`, or `properties` for the size limit. They never hold the values, as long as
the schema's own messages don't (see
[Adding or changing events](../CONVENTIONS/adding-or-changing-events.md#messages)).
