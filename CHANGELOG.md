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
