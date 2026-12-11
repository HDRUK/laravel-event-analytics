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
> Until it is published, every tracking call throws an `InvalidConfigException`, and the routes
> are not registered.
> After publishing, the file is yours: package upgrades never change it.

## Requirements

- PHP 8.3 or later, with `ext-intl`
- Laravel 12 or 13
- `spatie/laravel-activitylog` 4.10 or later
- `laravel/pennant`, only if you use the Pennant tracking gate

## Quick start

The shortest path from nothing to a stored row, in a Laravel app. The full set-up is in
[Adding the package to a product](docs/SETUP/embedded.md).

1. Add the package's repository to your app's `composer.json`:

   ```json
   "repositories": [
       { "type": "vcs", "url": "https://github.com/HDRUK/laravel-event-analytics" }
   ]
   ```

2. Require a tagged version (never `dev-main`):

   ```bash
   composer require hdruk/laravel-event-analytics:^1.0
   ```

3. Publish the config (required):

   ```bash
   php artisan vendor:publish --tag=event-analytics-config
   ```

4. Publish Spatie's `activity_log` migration:

   ```bash
   php artisan vendor:publish --provider="Spatie\Activitylog\ActivitylogServiceProvider" --tag="activitylog-migrations"
   ```

5. Run the migrations:

   ```bash
   php artisan migrate
   ```

6. Check the config is valid and tracking is on. The line above the table should read
   `tracking on`; if it doesn't, remove `EVENT_ANALYTICS_ENABLED` from your `.env`:

   ```bash
   php artisan event-analytics:list --validate
   php artisan event-analytics:list
   ```

7. Start the app, and set `APP_URL` in your shell to the address it prints:

   ```bash
   php artisan serve
   ```

8. Send one `pages.viewed` event:

   ```bash
   curl -X POST "$APP_URL/api/tracked_events" \
     -H "Content-Type: application/json" -H "Accept: application/json" \
     -d '{"event": "pages.viewed", "properties": {"path": "/about"}}'
   ```

   The response is `201` with `{"status":"written"}`.

9. See the row:

   ```bash
   php artisan tinker --execute="dump(DB::table('activity_log')->latest('id')->first());"
   ```

   It has `log_name` `pages`, `event` `viewed`, `description` `page_viewed` and the
   `properties` you sent.

Instead of steps 7 and 8, you can track the event from server code:
`EventAnalytics::track('pages.viewed', ['path' => '/about'])`.

## Examples

### Embedded in a product

The product tracks its own actions from server code and routes, and its front-end sends
`interaction` events to the endpoint:

```php
use Hdruk\EventAnalytics\Facades\EventAnalytics;

// In a controller, after the user was created
EventAnalytics::track('users.created', subject: $user);

// On a route: tracked after the response is sent, for 2xx and 3xx responses only
Route::get('/datasets', [DatasetController::class, 'index'])
    ->middleware('track-event:datasets.listed');
```

Each event is an entry in your `config/event-analytics.php`, with a schema class that validates
its properties. See [Adding the package to a product](docs/SETUP/embedded.md) and
[Adding or changing events](docs/CONVENTIONS/adding-or-changing-events.md).

### Standalone

A Laravel app that only receives events from a front-end server, attributing them to users
whose tokens are issued elsewhere:

```php
// config/event-analytics.php
'http' => [
    'user_resolver' => \App\Tracking\ForwardedTokenResolver::class,
    'rate_limit_per_minute' => 600, // all anonymous visitors share the front-end server's IP
    // ...
],
```

See [Standalone set-up](docs/SETUP/standalone.md).

## Documentation

Setting up:

- [Adding the package to a product](docs/SETUP/embedded.md)
- [Standalone set-up](docs/SETUP/standalone.md)
- [Configuration](docs/SETUP/configuration.md)
- [Commands](docs/SETUP/commands.md): `list`, `toggle` and `export`
- [Upgrading](docs/SETUP/upgrading.md): versions, constraints and rolling back
- [Environment variables](docs/SETUP/.env.example)

Working with events:

- [Adding or changing events](docs/CONVENTIONS/adding-or-changing-events.md), with the required
  change checklist
- [Product or package events](docs/CONVENTIONS/product-or-package-events.md)
- [Requesting reporting updates](docs/CONVENTIONS/requesting-reporting-updates.md)
- [Security](docs/CONVENTIONS/security.md): input hardening, the endpoint's checks, rate limiting
  and personal data
- [Using tracked event data](docs/REPORTING/using-tracked-event-data.md), for analysts and report
  builders

How it works:

- [Architecture overview](docs/ARCHITECTURE/overview.md): how an event becomes a row, the HTTP
  endpoint, switch precedence and error handling
- [Event registry](docs/ARCHITECTURE/event-registry.md)

The project:

- [Contributing](CONTRIBUTING.md) and [testing conventions](docs/CONVENTIONS/testing.md)
- [Security policy](SECURITY.md)
- [Changelog](CHANGELOG.md)

## Licence

Released under the MIT License. See [LICENSE](LICENSE).
