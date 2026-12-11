# Adding the package to a product

This guide adds event tracking to an existing Laravel product, step by step. It assumes you have
not used the package before. For a tracking-only API with no product of its own, see
[Standalone set-up](standalone.md).

You need PHP 8.3 or later with `ext-intl`, Laravel 12 or 13, and a database for `activity_log`.

## 1. Require the package

The package is installed from its GitHub repository, not Packagist. Add the repository to your
`composer.json`:

```json
"repositories": [
    {
        "type": "vcs",
        "url": "https://github.com/HDRUK/laravel-event-analytics"
    }
]
```

Then require a tagged version, never `dev-main` (see [Upgrading](upgrading.md) for choosing a
constraint):

```bash
composer require hdruk/laravel-event-analytics:^1.0
```

This also installs `spatie/laravel-activitylog`, which writes the rows.

## 2. Create the `activity_log` table

Publish Spatie's migrations and run them:

```bash
php artisan vendor:publish --provider="Spatie\Activitylog\ActivitylogServiceProvider" --tag="activitylog-migrations"
php artisan migrate
```

If your product already uses Spatie's activity log, the table exists: skip this step. The table
name, database connection and `ACTIVITY_LOGGER_*` env variables come from Spatie's
`config/activitylog.php`. If you replace Spatie's activity model, keep its auto-incrementing
integer keys: with any other key, every write fails before a row is written.

## 3. Publish the config (required)

```bash
php artisan vendor:publish --tag=event-analytics-config
```

This creates `config/event-analytics.php`. **The package reads only this file**: it never merges
its own defaults in, and upgrades never change it. Until it exists, every tracking call throws an
`InvalidConfigException` and the routes are not registered. Commit it with your product's code.

## 4. Choose how the switches are stored

Two settings in `config/event-analytics.php` name classes. Class names always go in the config
file, never in env.

**The global switches** (`global.driver`), which turn all tracking, or all attribution, on and
off:

- `ConfigTrackingGate` (the default) reads `global.tracking_enabled` and
  `global.attribution_enabled`, which come from env (step 5).
- `PennantTrackingGate` reads two Laravel Pennant flags, named in `global.pennant`. Install
  `laravel/pennant`, rename the flags to follow your product's convention if you like, and seed
  both flags in your own way: an insert-missing seeder, a deployment step or a migration, or
  define them in code. **A flag that is neither seeded nor defined is an error, not "off"**:
  tracking stops, the failure is reported, and the routes answer 404 until the flag exists. If
  your flag seeder deletes flags it doesn't know, add the two names to its list.
- Your own class implementing `Hdruk\EventAnalytics\Contracts\TrackingGate`, for another flag
  system.

**The per-event overrides** (`settings.driver`), which switch single events on and off without
a deployment:

- `ConfigEventSettingsRepository` (the default) has no overrides: each event's `enabled` and
  `track_causer` are the config's.
- `DatabaseEventSettingsRepository` stores overrides in a table, set with
  `php artisan event-analytics:toggle`. Publish and run its migration:

  ```bash
  php artisan vendor:publish --tag=event-analytics-migrations
  php artisan migrate
  ```

See [Configuration](configuration.md#global-switches-and-per-event-settings) for how the two
combine.

## 5. Set the env variables

Only three values come from env. [`.env.example`](.env.example) lists them, commented out with
their defaults: copy the ones you need into your `.env`.

The two switches take `true` or `false` only. **An empty value is invalid**: it stops tracking
with an `InvalidConfigException` naming the key. Leave a variable out to use its default.

## 6. Set up subjects (only for subjects sent over HTTP)

A request to the endpoint can name the record an event is about (its subject), and the verb
methods (`viewed()`, `created()` and the rest) check the subject they are given. Both need your
product's subjects enum: a string-backed enum implementing
`Hdruk\EventAnalytics\Contracts\TrackableSubject`, with one case per model.

```php
namespace App\Tracking;

use App\Models\Dataset;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;

enum TrackingSubject: string implements TrackableSubject
{
    case Dataset = 'dataset';

    public function modelClass(): string
    {
        return match ($this) {
            self::Dataset => Dataset::class,
        };
    }
}
```

- Point `subjects` at it: `'subjects' => \App\Tracking\TrackingSubject::class`.
- Add a case for **every log name a verb method is given a subject for**: the case's backing
  value is the singular log name (`dataset` for `datasets.viewed`). Without one, the call fails.
- List cases, never strings, in each event's `subject_types`, for example
  `'subject_types' => [TrackingSubject::Dataset]`. A string, or a case from another enum, fails
  config validation, and `list --validate` reports it.

## 7. Track events

There are three entry points. Use one per event, so an action is never counted twice.

- **From server code**, after the operation has succeeded:

  ```php
  use Hdruk\EventAnalytics\Facades\EventAnalytics;

  EventAnalytics::track('users.created', subject: $user);
  // Needs a datasets.viewed event, and a `dataset` case in your subjects enum
  EventAnalytics::viewed('datasets', $dataset);
  ```

- **From a front-end**: its server sends `POST /api/tracked_events` (the prefix and path are
  configurable) for `interaction` events.
- **From routes**, with the `track-event:{key}` middleware or `TrackRegisteredRoutes`.

[Adding or changing events](../CONVENTIONS/adding-or-changing-events.md) covers each entry point,
writing your own events, and the change checklist.

## 8. Validate the config in CI or on deploy

```bash
php artisan event-analytics:list --validate
```

It exits 1 and lists every problem. Run it in CI or as a deployment step: an invalid config makes
the package's routes answer 404, stops middleware tracking and makes service calls throw. The
config is validated once per process, so on PHP-FPM an invalid config logs an error line on
each request that uses the package until it is fixed.

## Things to know

- **Middleware track after the response is sent**, in `terminate()`. That spares the client the
  wait only on PHP-FPM, FrankenPHP or Octane; on other servers the client waits for it.
- **The `defer` write mode** relies on Laravel's `InvokeDeferredCallbacks` middleware, which
  Laravel 11 and later register by default.
- **Cap the request body size at your web server.** Your app's global middleware may decode a
  request body before the package's size check runs.
- **A front-end that sends events through its own server** gives the endpoint that server's IP,
  so all its anonymous visitors share one rate limit. Set `http.rate_limit_per_minute` for its
  total anonymous traffic (see
  [Security](../CONVENTIONS/security.md#rate-limiting-and-the-ip-it-sees)).
- **Personal data.** The causer columns and the IP-keyed rate limits are personal data. Set your
  own retention for `activity_log` (see [Security](../CONVENTIONS/security.md#personal-data)).
