<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Tracking;

use Hdruk\EventAnalytics\Auth\DefaultTrackingUserResolver;
use Hdruk\EventAnalytics\Contracts\ResolvesTrackingUser;
use Hdruk\EventAnalytics\Enums\TrackReason;
use Hdruk\EventAnalytics\Enums\TrackStatus;
use Hdruk\EventAnalytics\Exceptions\TrackingFailedException;
use Hdruk\EventAnalytics\Tests\Fixtures\Auth\GenericUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\Auth\ThrowingUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CustomUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;

/**
 * Who is stored as the causer: the `causer` option if given, otherwise the user the resolver finds
 * for the current request; and only if it is an Eloquent model.
 */
final class CauserTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    private const PROPERTIES = ['path' => '/datasets'];

    /** A second guard, for the `http.guard` key. */
    private const GUARD = 'tracking';

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('auth.guards.'.self::GUARD, ['driver' => 'session', 'provider' => 'users']);
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_a_resolved_user_that_isnt_an_eloquent_model_is_not_stored(): void
    {
        $this->publishWith(['http.user_resolver' => GenericUserResolver::class]);

        $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertCauser(null, null);
    }

    public function test_a_causer_option_that_isnt_an_eloquent_model_is_not_stored(): void
    {
        $this->publishWith();

        $this->tracker()->track(self::EVENT, self::PROPERTIES, null, ['causer' => (new GenericUserResolver)->user(request())]);

        $this->assertCauser(null, null);
    }

    public function test_a_resolver_error_skips_the_event_as_a_driver_error_and_reports_no_message(): void
    {
        $this->publishWith(['strict' => false, 'http.user_resolver' => ThrowingUserResolver::class]);

        $result = $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertSame([TrackStatus::Skipped, TrackReason::GateError], [$result->status, $result->reason]);
        $this->assertSame([], $this->rows());
        Exceptions::assertReported(fn (TrackingFailedException $e): bool => $e->causeClass === RuntimeException::class
            && ! str_contains($e->getMessage(), 'SENTINEL'));
    }

    public function test_the_resolver_is_not_called_when_attribution_is_off(): void
    {
        $this->publishWith(['global.attribution_enabled' => false, 'http.user_resolver' => ThrowingUserResolver::class]);

        // A call to the resolver would throw, and the event would be skipped as a driver error.
        $this->assertSame(TrackStatus::Written, $this->tracker()->track(self::EVENT, self::PROPERTIES)->status);
        $this->assertCauser(null, null);
    }

    public function test_attribution_off_drops_a_causer_given_as_an_option(): void
    {
        $this->publishWith(['global.attribution_enabled' => false]);

        $this->tracker()->track(self::EVENT, self::PROPERTIES, null, ['causer' => User::create()]);

        $this->assertCauser(null, null);
    }

    public function test_a_null_causer_option_means_no_causer_even_when_someone_is_signed_in(): void
    {
        $this->publishWith();
        $this->actingAs(User::create());

        $this->tracker()->track(self::EVENT, self::PROPERTIES, null, ['causer' => null]);

        $this->assertCauser(null, null);
    }

    public function test_with_no_signed_in_user_there_is_no_causer(): void
    {
        $this->publishWith();

        $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertCauser(null, null);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_the_signed_in_user_is_the_causer_by_default(): void
    {
        $this->publishWith();
        $user = User::create();
        $this->actingAs($user);

        $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertCauser($user->getMorphClass(), $user->getKey());
    }

    public function test_a_causer_option_is_stored_instead_of_the_signed_in_user(): void
    {
        $this->publishWith();
        $this->actingAs(User::create());
        $causer = User::create();

        $this->tracker()->track(self::EVENT, self::PROPERTIES, null, ['causer' => $causer]);

        $this->assertCauser($causer->getMorphClass(), $causer->getKey());
    }

    public function test_the_default_resolver_reads_the_configured_guard(): void
    {
        $this->publishWith(['http.guard' => self::GUARD]);
        $user = User::create();
        $defaultGuard = config('auth.defaults.guard');
        // actingAs() makes the guard it is given the default, so the default guard goes last.
        $this->actingAs($user, self::GUARD);
        $this->actingAs(User::create(), $defaultGuard);

        $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertCauser($user->getMorphClass(), $user->getKey());
    }

    public function test_the_configured_user_resolver_replaces_the_default(): void
    {
        // CustomUserResolver finds no user, although someone is signed in.
        $this->publishWith(['http.user_resolver' => CustomUserResolver::class]);
        $this->actingAs(User::create());

        $this->tracker()->track(self::EVENT, self::PROPERTIES);

        $this->assertCauser(null, null);
    }

    public function test_the_resolver_binding_uses_the_default_when_none_is_configured(): void
    {
        $this->publishWith();

        $this->assertInstanceOf(DefaultTrackingUserResolver::class, $this->app->make(ResolvesTrackingUser::class));
    }

    private function assertCauser(?string $type, mixed $id): void
    {
        $row = $this->row();
        $this->assertSame([$type, $id], [$row->causer_type, $row->causer_id]);
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
