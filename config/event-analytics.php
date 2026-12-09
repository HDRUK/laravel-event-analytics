<?php

/*
|--------------------------------------------------------------------------
| Event analytics (hdruk/laravel-event-analytics)
|--------------------------------------------------------------------------
|
| This is the project's own copy of the package config, created by
| `php artisan vendor:publish --tag=event-analytics-config`. Package upgrades never
| change this file and the package never merges its own defaults into it: every
| setting, including the event registry below, lives here and is maintained here.
|
| When a release changes the package's copy of this file, its CHANGELOG has an
| "Upgrading: config changes" section listing what to copy in by hand. Copy it,
| set `config_version` to the new value, then run
| `php artisan event-analytics:list --validate`.
|
| Values are checked by type: booleans must be true or false, integers must be
| whole numbers, and enum options must be enum cases, never strings. An invalid
| value makes tracking stop with an InvalidConfigException naming the key.
|
*/

use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Gates;
use Hdruk\EventAnalytics\Schemas;
use Hdruk\EventAnalytics\Settings;

return [

    // Increment in the package stub whenever this file's shape or defaults change.
    'config_version' => 1,

    // ── Global switches ──────────────────────────────────────────────────────
    // `driver` is the class that answers the two global switches. ConfigTrackingGate reads
    // `tracking_enabled` and `attribution_enabled` below. PennantTrackingGate reads the two
    // Pennant flags named under `pennant` (it needs laravel/pennant installed). A product
    // with its own flag system names its own TrackingGate class. Class names never go in env.
    'global' => [
        'driver' => Gates\ConfigTrackingGate::class,                      // a TrackingGate class: ConfigTrackingGate, PennantTrackingGate or the product's own
        'tracking_enabled' => env('EVENT_ANALYTICS_ENABLED', true),        // true | false only; an empty value is invalid
        'attribution_enabled' => env('EVENT_ANALYTICS_ATTRIBUTION', true), // true | false only; an empty value is invalid
        // Flag names read by PennantTrackingGate, using the null scope. Rename them to follow the
        // product's flag convention, and seed both flags: an unknown flag stops tracking.
        'pennant' => [
            'tracking_flag' => 'event-analytics-tracking',
            'attribution_flag' => 'event-analytics-attribution',
        ],
    ],

    // ── Per-event settings stream ────────────────────────────────────────────
    // `driver` is the class that stores per-event overrides of `enabled` and `track_causer`.
    // ConfigEventSettingsRepository is read-only (no overrides). DatabaseEventSettingsRepository
    // uses the tracked_event_settings table and the event-analytics:toggle command; publish its
    // migration with `--tag=event-analytics-migrations`. Reads are cached in `cache_store`
    // for `cache_ttl` seconds (0 or more).
    'settings' => [
        'driver' => Settings\ConfigEventSettingsRepository::class,       // an EventSettingsRepository class: Config…, Database… or the product's own
        'cache_store' => null,                                             // null = default store
        'cache_ttl' => 300,
    ],

    // ── Behaviour ────────────────────────────────────────────────────────────
    // `strict` throws tracking failures instead of reporting them. `write_mode` is the default
    // for every event; an event can set its own. `queue` is where queued writes go.
    // `max_properties_bytes` caps each event's encoded properties; an event can set its own.
    'strict' => null,                                // null = true only in 'local' and 'testing'
    'write_mode' => WriteMode::Sync,                // WriteMode::Sync | Defer | Queue
    'queue' => ['connection' => null, 'name' => null],
    'max_properties_bytes' => 2000,

    // ── HTTP ─────────────────────────────────────────────────────────────────
    // `guard` is the auth guard the default user resolver reads; `user_resolver` replaces that
    // resolver. The two routes are registered from `routes`; each can be switched off.
    'http' => [
        'guard' => null,                              // null = default guard
        'user_resolver' => null,                      // class-string<ResolvesTrackingUser> | null
        'rate_limit_per_minute' => 60,                // keyed by user id, else client IP; applied after user resolution
        // Input hardening
        'max_body_bytes' => 8192,                     // raw request body cap, checked before JSON parsing (413)
        'max_json_depth' => 8,                        // deeper payloads → 422
        'sanitiser' => null,                          // class-string<SanitisesInput> | null = DefaultInputSanitiser (replaceable, never disabled)
        'routes' => [
            // POST {prefix}/{path}: events sent by front-end servers.
            'tracked_events' => [
                'enabled' => true,
                'prefix' => 'api/',
                'path' => 'tracked_events',
                'name' => 'api.tracked_events.store',
                'middleware' => ['api'],
            ],
            // GET {prefix}/{path}: the interaction schemas, for front-end servers only.
            'schemas' => [
                'enabled' => false,                   // off unless a product enables it
                'prefix' => 'api/',
                'path' => 'tracked_events/schemas',
                'name' => 'api.tracked_events.schemas',
                'middleware' => ['api'],
                'token' => env('EVENT_ANALYTICS_SCHEMA_TOKEN'),  // null/empty = route fails closed (404)
            ],
        ],
    ],

    // ── Product-specific value lists: backed enums in product code ───────────
    // Subjects HTTP callers may name: a string-backed enum implementing TrackableSubject.
    'subjects' => null,                               // class-string<TrackableSubject&BackedEnum> | null = no subjects over HTTP

    // ── Event registry ───────────────────────────────────────────────────────
    // Every event the project tracks, keyed 'log_name.event'. This list is complete: adding an
    // entry adds an event, and deleting one removes it.
    'events' => [
        // Reference only: every per-event key, shown with its default.
        // Copy the keys an event needs; omitted keys take these defaults.
        // 'log_name.event' => [
        //     'schema' => Schemas\EmptySchema::class,  // required; class-string<Schema>
        //     'channel' => Channel::Server,             // Channel::Interaction | Channel::Server
        //     'description' => null,                    // fixed description; null = {singular(log_name)}_{event}
        //     'subject_types' => [],                    // HTTP only; cases of the 'subjects' enum, e.g. TrackingSubject::Dataset
        //     'requires_auth' => false,                 // HTTP only; 401 if no user is resolved
        //     'ability' => null,                        // HTTP only; Gate ability; on failure 404 with a subject, else 403
        //     'enabled' => true,                        // per-event switch
        //     'track_causer' => true,                   // per-event attribution
        //     'write_mode' => null,                     // null = inherit; a WriteMode case
        //     'routes' => [],                           // route-name patterns for TrackRegisteredRoutes, e.g. 'api.datasets.index'
        //     'max_properties_bytes' => null,           // null = inherit the global value
        // ],

        'pages.viewed' => [
            'schema' => Schemas\PageViewedSchema::class,
            'channel' => Channel::Interaction,
        ],
        'clicks.clicked_referral_link' => [
            'schema' => Schemas\ReferralLinkSchema::class,
            'channel' => Channel::Interaction,
        ],
        'users.created' => [
            'schema' => Schemas\EmptySchema::class,
            'channel' => Channel::Server,
        ],
        'enquiries.submitted' => [
            'schema' => Schemas\EmptySchema::class,
            'channel' => Channel::Server,
        ],
        'clicks.clicked_internal_link' => [
            'schema' => Schemas\InternalLinkSchema::class,
            'channel' => Channel::Interaction,
            'enabled' => false,
        ],
        'forms.submitted' => [
            'schema' => Schemas\FormSubmittedSchema::class,
            'channel' => Channel::Interaction,
            'enabled' => false,
        ],
        'searches.filtered' => [
            'schema' => Schemas\SearchFilteredSchema::class,
            'channel' => Channel::Interaction,
            'enabled' => false,
        ],
    ],
];
