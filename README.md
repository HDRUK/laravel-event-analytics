# hdruk/laravel-event-analytics

A Laravel package that gives every product the same event-tracking framework. Events are
schema-led, can be switched on and off, and are written to the product's own `activity_log`
table through `spatie/laravel-activitylog`.

There are three entry points, sharing one engine:

1. a **service** (`EventTracker`, with the `EventAnalytics` facade) for server-side calls;
2. an **HTTP endpoint** for events sent by front-end servers;
3. **middleware** for tracking routes.

> [!WARNING]
> **Publishing the config is required.** The package reads only your project's own
> `config/event-analytics.php`, created by:
>
> ```bash
> php artisan vendor:publish --tag=event-analytics-config
> ```
>
> Until it is published, every use of the package throws an `InvalidConfigException`.
> After publishing, the file is yours: package upgrades never change it.

> **Status:** in development; there is no release yet. The quick start, the embedded and
> standalone set-up guides and the full documentation are added before `1.0.0`.

## Requirements

- PHP 8.3 or later, with `ext-intl`
- Laravel 12 or 13
- `spatie/laravel-activitylog` 4.10 or later
- `laravel/pennant`, only if you use the Pennant tracking gate

## Installation

The package is installed from its GitHub repository: [TODO: repository URL]. Always require a
tagged version constraint, never `dev-main`.

## Documentation

- [Contributing](CONTRIBUTING.md)
- [Security policy](SECURITY.md)
- [Changelog](CHANGELOG.md)
- [Architecture overview](docs/ARCHITECTURE/overview.md): how an event becomes a row, the HTTP endpoint, switch precedence and error handling
- [Configuration](docs/SETUP/configuration.md)
- [Adding or changing events](docs/CONVENTIONS/adding-or-changing-events.md)
- [Security](docs/CONVENTIONS/security.md): input hardening, the endpoint's checks, rate limiting and personal data
- [Testing conventions](docs/CONVENTIONS/testing.md)
- [Using tracked event data](docs/REPORTING/using-tracked-event-data.md), for analysts and report builders

## Licence

[TODO: fill in license information]. See [LICENSE](LICENSE).
