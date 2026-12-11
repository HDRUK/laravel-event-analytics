# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this package adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Each release lists its changes under **Added**, **Changed**, **Fixed**, **Removed** and
**Security**. A release that changes the config stub also has an **Upgrading: config changes**
section with the snippets to copy into your published `config/event-analytics.php`, and every
MAJOR release has an **Upgrading: breaking changes** section with migration steps.

## [Unreleased]

## [1.0.0] - [TODO: release date]

The first release.

### Added

**Tracking**

- `EventTracker`, also available as the `EventAnalytics` facade: `track()`, the verb methods
  `viewed()`, `created()`, `updated()`, `deleted()` and `restored()`, `custom()`, `validate()`
  (checks an event without writing it) and `trackingEnabled()`. Every call checks the config,
  the global switches, the event and its `enabled`, its properties (and a verb's subject) and
  its causer, in that order, and returns a `TrackResult`. A switched-off event never reports or
  throws for bad input.
- Rows are written to Spatie's `activity_log`, with the subject and causer as captured (never
  reloaded), no batch UUID, and timestamps in the app's timezone. Spatie's activity model must
  keep auto-incrementing integer keys: any other is a write error, before a row is written. A description is
  `{singular log name}_{event}` unless the event sets its own.
- Three write modes, set globally or per event (`write_mode`): `sync` writes during the call
  (`Written`), `defer` after the response, even a 4xx or 5xx one (`Deferred`), and `queue`
  through the `WriteTrackedEvent` job on `queue.connection` and `queue.name` (`Queued`). Every
  mode writes the row exactly as validated during the call, with the call's time. The job tries
  three times, 5 then 30 seconds apart, and reports only its last failure.
- Tracking never breaks the host request: a failure is reported as a
  `TrackingFailedException` holding the event key, status, reason and the cause's class, never
  a value. Strict mode (`strict`, on by default in `local` and `testing`) throws instead.
- Stored properties are normalised after validation: a value under `integer` or `boolean` is
  stored as that type, and empty text is left out, so what is stored always passes the schema.
- Works under Octane: the gate, settings repository, user resolver, request and the record of
  unknown Pennant flags are resolved from the current container on every call.

**Events and schemas**

- A publish-only event registry: every event is an entry in the project's
  `config/event-analytics.php`, keyed `log_name.event`, with a `Schema` class whose Laravel
  rules validate its properties. Keys without a rule are dropped, and properties over
  `max_properties_bytes` (globally or per event) are rejected.
- Seven default events: `pages.viewed`, `clicks.clicked_referral_link`, `users.created`,
  `enquiries.submitted`, and, switched off by default, `clicks.clicked_internal_link`,
  `forms.submitted` and `searches.filtered`. Their schemas ship with the package;
  `ReferralLinkSchema`'s destinations come from the `ReferralDestination` enum and can be
  replaced by overriding `destinations()`.
- `interaction` and `server` channels: only `interaction` events are accepted over HTTP or
  listed by the schema route.
- The hardened rule classes `Identifier`, `SafePath`, `SafeUrl` and `SafeText` for front-end and
  request-derived strings.

**Switches and settings**

- Global tracking and attribution switches from a `TrackingGate` named in `global.driver`:
  `ConfigTrackingGate` (env switches, the default), `PennantTrackingGate` (two Laravel Pennant
  flags; a flag that is neither defined nor stored is an error, not "off"), or the product's own.
- Per-event overrides of `enabled` and `track_causer` from an `EventSettingsRepository` named in
  `settings.driver`: the read-only `ConfigEventSettingsRepository` (the default), or
  `DatabaseEventSettingsRepository`, with cached reads, whose migration is published with
  `--tag=event-analytics-migrations`.
- Spatie's `activitylog.enabled` set to false, or its logging switched off at runtime, counts as
  tracking switched off.
- The causer is the user a `ResolvesTrackingUser` finds: by default the signed-in user on
  `http.guard`, or the class named in `http.user_resolver`. Only an Eloquent model is stored.

**HTTP**

- `POST {prefix}/tracked_events`, for `interaction` events sent by front-end servers. It caps
  the body size (`http.max_body_bytes`, 413) and JSON depth (`http.max_json_depth`), rate-limits
  per user or else per IP (`http.rate_limit_per_minute`, 429), sanitises the input
  (`http.sanitiser`, `DefaultInputSanitiser` by default), validates the envelope, and checks the
  event's `requires_auth` (401), subject (404) and `ability` (403, or 404 for a subject). It
  answers 201 or 202, never 500 for a caller's input, and never returns the row's ID.
- Subjects over HTTP: a request names a case of the product's `subjects` enum (a
  `TrackableSubject`) listed in the event's `subject_types`, and the record's route key.
- `GET {prefix}/tracked_events/schemas`, off by default and protected by a server token: the
  enabled `interaction` events, each with its properties' JSON Schema, and a `version` to tell
  when to refresh.
- While tracking is off or the config is invalid, both routes answer exactly as an undefined
  route would, before any other middleware runs. Both routes' prefix, path, name and middleware
  are configurable, and each can be switched off.

**Middleware**

- `track-event:{key}` and `TrackRegisteredRoutes` track successful and redirect responses after
  the response has been sent. A schema's optional `fromHttp()` and `subjectFromHttp()` read the
  properties and subject from a `TrackingContext` (the request and the response).

**Configuration and commands**

- The config is published with `--tag=event-analytics-config` and is the only source of
  settings: the package never merges its defaults in, and upgrades never change it. It is
  validated on first use, once per process. While it is unpublished or invalid, every tracking
  call throws an `InvalidConfigException` naming the key (never the value), the routes answer
  404 and the middleware track nothing; an invalid config also logs one error line. Missing
  keys take the package defaults; unknown keys are ignored.
- `event-analytics:list {--validate}` lists the events with their effective settings and where
  each comes from, and with `--validate` every config problem, missing or unknown key and a
  `config_version` mismatch.
- `event-analytics:toggle {event} {--enable} {--disable} {--causer=on|off} {--reset}` sets an
  event's overrides.
- `event-analytics:export {path?} {--pretty}` prints the schema route's payload.

**Documentation**

- Set-up guides for a product and for a standalone tracking API, configuration, commands,
  upgrading, adding or changing events, security, reporting and contributing.
