<?php

use Hdruk\EventAnalytics\Config\ConfigDefaults;
use Hdruk\EventAnalytics\Http\Controllers\SchemaController;
use Hdruk\EventAnalytics\Http\Controllers\TrackedEventController;
use Illuminate\Support\Facades\Route;

/*
| Loaded by the service provider only when the config is published and every
| `http.routes.*` key is valid. Missing keys take the package defaults.
*/

$route = static fn (string $key): mixed => ConfigDefaults::read("http.routes.$key");

if ($route('tracked_events.enabled') === true) {
    Route::prefix($route('tracked_events.prefix'))
        ->middleware($route('tracked_events.middleware'))
        ->post($route('tracked_events.path'), TrackedEventController::class)
        ->name($route('tracked_events.name'));
}

if ($route('schemas.enabled') === true) {
    Route::prefix($route('schemas.prefix'))
        ->middleware($route('schemas.middleware'))
        ->get($route('schemas.path'), SchemaController::class)
        ->name($route('schemas.name'));
}
