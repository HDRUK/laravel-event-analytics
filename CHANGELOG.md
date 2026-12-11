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
