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
  `TrackStatus`, `TrackReason` and `ReferralDestination` enums.
- Quality gates: Pint, Larastan level 8, PHPUnit, Infection, the raw-SQL check, the URL report,
  `composer check` and GitHub Actions CI.
- Config validation: the published config is validated on first use, once per process. An
  unpublished or invalid config makes every use throw an `InvalidConfigException` naming the
  key, and the first failure logs one error line. Values are never included in messages.
- Missing config keys take the package defaults; unknown keys are ignored.
- The tracked-events and schema routes, registered from the `http.routes` keys when the config
  is published and those keys are valid. Both answer 404 until their endpoints are built.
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
  `ReferralDestination`, replaceable by overriding `destinations()`), `clicks.clicked_internal_link`,
  `forms.submitted`, `searches.filtered`, and `EmptySchema`.
- `DatabaseEventSettingsRepository`: per-event overrides of `enabled` and `track_causer` in a
  `tracked_event_settings` table on the activity log's connection, with cached reads. Its
  migration is published with `--tag=event-analytics-migrations`.
- `EventSettings::enabledFor()` and `trackCauserFor()`: an event's effective values, the override
  if there is one, otherwise the config's.
- The gate (`global.driver`) and settings repository (`settings.driver`) are resolved from the
  container, after the config is validated.
- `PennantTrackingGate` treats a flag that is neither defined in code nor stored as an error on
  every lookup, rather than as "off".- The hardened rule classes `Identifier`, `SafePath`, `SafeUrl` and `SafeText`, each exporting the
  pattern and maximum length it enforces as JSON Schema.
- `DefaultInputSanitiser`: rejects invalid UTF-8, normalises to NFC, removes control, bidi and
  invisible characters, and trims; rejects any key that cleaning would change, and any value JSON
  can't hold, such as an object.
- `RulesToJsonSchema`, and config validation that an interaction event's schema stays within the
  exportable rule subset: flat properties and lists of values, with one type rule per property.
  Each problem names the event, the property, the rule and the reason.
- Config validation builds every event's schema rules: a `rules()` that throws or queries the
  database makes the config invalid.
