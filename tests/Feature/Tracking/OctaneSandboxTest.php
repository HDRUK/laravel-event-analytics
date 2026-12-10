<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Tests\Fixtures\Auth\RequestAttributeUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;

/**
 * Octane serves each request from a copy of the application (a sandbox) and makes it the current
 * container. EventTracker is a singleton, and may have been built on the original application
 * (resolved during boot, or warmed by Octane), so it must resolve everything that belongs to a
 * request from the current container on each call, never from the one it was built with.
 */
final class OctaneSandboxTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    private const PROPERTIES = ['path' => '/datasets'];

    protected function tearDown(): void
    {
        Container::setInstance($this->app);
        Facade::setFacadeApplication($this->app);

        parent::tearDown();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_the_causer_comes_from_the_current_request_not_the_one_the_tracker_was_built_with(): void
    {
        $this->publishWith(['http.user_resolver' => RequestAttributeUserResolver::class]);
        $this->app->make('request')->attributes->set(RequestAttributeUserResolver::ATTRIBUTE, User::create());
        $tracker = $this->app->make(EventTracker::class);
        $currentUser = User::create();

        $sandbox = $this->sandbox();
        $sandbox->instance('request', $this->requestFor($currentUser));
        $tracker->track(self::EVENT, self::PROPERTIES);

        $this->assertSame($currentUser->getKey(), $this->row()->causer_id);
    }

    public function test_the_gate_comes_from_the_current_container_not_the_one_the_tracker_was_built_with(): void
    {
        $this->publishWith(['global.tracking_enabled' => true]);
        $tracker = $this->app->make(EventTracker::class);

        $sandbox = $this->sandbox();
        $sandbox->instance(TrackingGate::class, new class implements TrackingGate
        {
            public function trackingEnabled(): bool
            {
                return false;
            }

            public function attributionEnabled(): bool
            {
                return false;
            }
        });
        $result = $tracker->track(self::EVENT, self::PROPERTIES);

        $this->assertSame([TrackStatus::Skipped, TrackReason::DisabledGlobally], [$result->status, $result->reason]);
        $this->assertSame([], $this->rows());
    }

    /**
     * A copy of the application made the current container, as Octane does for each request.
     */
    private function sandbox(): Application
    {
        $sandbox = clone $this->app;
        Container::setInstance($sandbox);
        Facade::setFacadeApplication($sandbox);
        $sandbox->instance('app', $sandbox);
        $sandbox->instance(Container::class, $sandbox);

        return $sandbox;
    }

    private function requestFor(User $user): Request
    {
        $request = Request::create('/datasets');
        $request->attributes->set(RequestAttributeUserResolver::ATTRIBUTE, $user);

        return $request;
    }
}
