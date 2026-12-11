# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this package adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Each release lists its changes under **Added**, **Changed**, **Fixed**, **Removed** and
**Security**. A release that changes the config stub also has an **Upgrading: config changes**
section with the snippets to copy into your published `config/event-analytics.php`, and every
MAJOR release has an **Upgrading: breaking changes** section with migration steps.

## [Unreleased]

### Added

- Package skeleton: service provider, config stub (`config_version` 1) published with
  `--tag=event-analytics-config`, `EventAnalytics` facade, and the `Channel`, `WriteMode`,
  `TrackStatus`, `TrackReason` and `ReferralDestination` enums. `TrackReason::status()` gives
  the status each reason belongs to (`Skipped` or `Failed`).
- Quality gates: Pint, Larastan level 8, PHPUnit, Infection, the raw-SQL check, the URL report,
  `composer check` and GitHub Actions CI.
- Config validation: the published config is validated on first use, once per process. An
  unpublished or invalid config makes every use throw an `InvalidConfigException` naming the
  key, and the first failure logs one error line. Values are never included in messages.
- Missing config keys take the package defaults; unknown keys are ignored.
- The tracked-events and schema routes, registered from the `http.routes` keys when the config
  is published and those keys are valid.
- The `TrackingGate`, `EventSettingsRepository`, `ResolvesTrackingUser`, `SanitisesInput` and
  `TrackableSubject` contracts, with `ConfigTrackingGate`, `PennantTrackingGate` and the
  read-only `ConfigEventSettingsRepository`.
- `EventRegistry`, built only from the published config's `events`, with `EventDefinition`
  value objects, lookup by key, channel and route name (`*` patterns), and an
  `UnknownEventException` for an unknown key.
- Config validation of event keys (`log_name.event`), of `subject_types` (cases of the
  `subjects` enum only) and of every `subjects` case's `modelClass()`.
- `Schema::validate()`: validates an event's properties with Laravel's validator, keeps only the
  validated keys, and rejects properties over the size limit, measured as stored JSON.
- The six default schemas: `pages.viewed`, `clicks.clicked_referral_link` (destinations from
  `ReferralDestination`, replaceable by overriding `destinations()`),
  `clicks.clicked_internal_link`, `forms.submitted`, `searches.filtered`, and `EmptySchema`.
- `DatabaseEventSettingsRepository`: per-event overrides of `enabled` and `track_causer` in a
  `tracked_event_settings` table on the activity log's connection, with cached reads. Its
  migration is published with `--tag=event-analytics-migrations`.
- `EventSettings::enabledFor()` and `trackCauserFor()`: an event's effective values, the override
  if there is one, otherwise the config's.
- The gate (`global.driver`) and settings repository (`settings.driver`) are resolved from the
  container, after the config is validated.
- `PennantTrackingGate` treats a flag that is neither defined in code nor stored as an error on
  every lookup, rather than as "off".
- The hardened rule classes `Identifier`, `SafePath`, `SafeUrl` and `SafeText`, each exporting the
  pattern and maximum length it enforces as JSON Schema.
- `DefaultInputSanitiser`: rejects invalid UTF-8, normalises to NFC, removes control, bidi and
  invisible characters, and trims; rejects any key that cleaning would change, and any value JSON
  can't hold, such as an object.
- `RulesToJsonSchema`, and config validation that an interaction event's schema stays within the
  exportable rule subset: flat properties and lists of values, with one type rule per property.
  Each problem names the event, the property, the rule and the reason.
- Config validation builds every event's schema rules: a `rules()` that throws or queries the
  database makes the config invalid.
- `EventTracker` (the `EventAnalytics` facade): `track()`, `validate()`, the verb methods
  `viewed()`, `created()`, `updated()`, `deleted()` and `restored()`, and `custom()`. Every call
  checks the config, the global switches, the event, its `enabled`, its properties (and a verb's
  subject) and its causer, in that order, and returns a `TrackResult`. Switches are checked
  before input, so a switched-off event never reports or throws for bad input.
- `ActivityWriter`: writes each row in its write mode, through Spatie's `activity()` builder,
  with the subject and causer taken as captured (never reloaded), no batch UUID, and timestamps
  in the app's timezone.
- `DefaultTrackingUserResolver` (the signed-in user on `http.guard`), and `http.user_resolver` to
  replace it. Only an Eloquent model is stored as the causer.
- `TrackingFailedException`: tracking failures are reported with the event key, status, reason
  and the cause's class only, never a value. Strict mode (`strict`, on by default in `local` and
  `testing`) throws instead; its exception chains the cause only in `local` and `testing`.
- `PendingEvent`: a validated event, ready to write, holding only scalars; `PendingEvent::for()`
  builds one from an event definition.
- The `defer` and `queue` write modes (`write_mode`, globally or per event). `defer` writes after
  the response, even a 4xx or 5xx one, and returns `Deferred`; `queue` dispatches the
  `WriteTrackedEvent` job on `queue.connection` and `queue.name` and returns `Queued`. Both write
  the row exactly as validated during the call, with the call's time.
- `WriteTrackedEvent` tries three times, 5 then 30 seconds apart, and reports only its last
  failure, once, with no values. On the `sync` queue connection, where it can't be retried, its
  first failure is reported. A failed deferred write is reported, even in strict mode.
- `EventTracker` resolves the gate, settings repository, user resolver and request from the
  current container on every call, so it stays correct under Octane.
- The `EventAnalytics` facade's methods are annotated with `EventTracker`'s signatures, so IDEs
  and static analysis check facade calls as they do injected ones.
- A gate, settings repository or user resolver error skips the event as `Skipped(gate_error)`.
- Config validation of an event's `description`: `null`, or 1 to 129 lowercase letters, digits
  or `_`, so it is the same on every row.
- The tracked-events endpoint, `POST {prefix}/tracked_events`, for `interaction` events. It
  checks the body's size (`http.max_body_bytes`, 413), resolves the user, applies the rate limit
  (`http.rate_limit_per_minute`, per user or else per IP, 429), decodes the JSON
  (`http.max_json_depth`), sanitises it with `http.sanitiser`, validates the body (`event`,
  `subject` and `properties` only), then checks the event's `requires_auth` (401), subject (404)
  and `ability` (403, or 404 for a subject), and tracks it with the resolved user as the causer.
  It answers 201 for a written row and 202 for a deferred or queued one, and never 500 for a
  caller's input.
- `EnsureTrackingEnabled`, first on both routes: while tracking is off or the config is invalid,
  they answer exactly as an undefined route would, before any other middleware runs.
- A subject over HTTP: a request names a case of the `subjects` enum listed in the event's
  `subject_types`, and the record's route key.
- An unknown event, a `server` event and an event switched off for itself get the same 422.
- `EventTracker::trackingEnabled()`, also on the facade: whether tracking is on for the whole
  app. Spatie's logging switched off at runtime (`activity()->disableLogging()`) now counts as
  tracking off, like `activitylog.enabled` false: calls are skipped quietly, not reported as
  failed writes.
- The schema route, `GET {prefix}/tracked_events/schemas` (off by default), for front-end
  servers: the enabled `interaction` events, in config order, each with its names,
  `requires_auth`, `subject_types` and its properties' JSON Schema, and a `version` (the
  SHA-256 of the events) to tell when to refresh. `SchemaExporter` builds it, and decides which
  events may be sent over HTTP, so the route and the endpoint always agree.
- The `track-event:{key}` middleware (alias registered when the config is published; several
  keys as `track-event:{key},{key}`) and
  `TrackRegisteredRoutes` (for a host to add globally or to a group), which track successful and
  redirect responses after the response has been sent. A schema's optional `fromHttp()` and
  `subjectFromHttp()` build the properties and subject from a `TrackingContext` (the request,
  and the response with its JSON decoded once); their output is sanitised, then validated.
- `VerifyServerToken`, second on the schema route: a request without the configured token in
  `X-Event-Analytics-Token` gets an undefined route's 404, and with no token configured every
  request does.
- The `event-analytics:list {--validate}`, `event-analytics:toggle {event} {--enable}
  {--disable} {--causer=on|off} {--reset}` and `event-analytics:export {path?} {--pretty}`
  commands. Each checks the config first with the validator tracking uses, without logging, and
  none prints the schema token, connection details or config values. `list --validate` also
  lists missing and unknown keys and a `config_version` mismatch; `list` prints the global
  switches above the table, and each event's write mode with its source; `export` prints
  exactly the schema route's body, and ignores the global tracking switch.
- Stored properties are normalised after validation (`PropertyNormaliser`): a value under
  `integer` or `boolean` is stored as that type (`"5"` as `5`, `"0"` as `false`), and an empty or
  whitespace-only string is left out (removed from a list). Validation stays as lenient as
  Laravel's; if normalising changes anything, the properties are validated again, so what is
  stored always passes the schema.
