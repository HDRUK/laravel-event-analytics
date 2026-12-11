<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Http;

use Hdruk\EventAnalytics\Tests\Fixtures\Auth\GenericUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;

/**
 * The endpoint's own rate limit, applied after the user is resolved: one bucket per signed-in
 * user, otherwise one per client IP.
 */
final class RateLimitTest extends EndpointTestCase
{
    private const LIMIT = 2;

    private const IP = '192.0.2.1';

    private const OTHER_IP = '192.0.2.2';

    /** The ID of GenericUserResolver's user, as a client address. */
    private const USER_ID_AS_IP = '7';

    protected function setUp(): void
    {
        parent::setUp();

        $this->publishWith(['http.rate_limit_per_minute' => self::LIMIT]);
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_the_request_after_the_limit_gets_429(): void
    {
        $this->actingAs(User::create());
        $this->sendTimes(self::LIMIT);

        $response = $this->sendOne();

        $response->assertTooManyRequests();
        $this->assertNotNull($response->headers->get('Retry-After'));
        $this->assertCount(self::LIMIT, $this->rows());
    }

    public function test_anonymous_requests_from_one_ip_share_a_bucket(): void
    {
        $this->sendTimes(self::LIMIT, self::IP);

        $this->sendOne(self::IP)->assertTooManyRequests();
    }

    public function test_a_body_over_the_cap_consumes_no_limit(): void
    {
        $this->publishWith(['http.rate_limit_per_minute' => self::LIMIT, 'http.max_body_bytes' => 100]);
        for ($i = 0; $i <= self::LIMIT; $i++) {
            $this->send(str_repeat(' ', 101), server: ['REMOTE_ADDR' => self::IP])->assertStatus(413);
        }

        $this->sendOne(self::IP)->assertCreated();
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_the_hosts_own_limiter_keys_never_share_the_endpoints_buckets(): void
    {
        for ($i = 0; $i < self::LIMIT; $i++) {
            RateLimiter::hit('ip:'.self::IP);
            RateLimiter::hit(self::IP);
        }

        $this->sendOne(self::IP)->assertCreated();
    }

    public function test_a_user_whose_id_reads_like_an_ip_does_not_share_that_ips_bucket(): void
    {
        // GenericUserResolver's user has the ID 7; the anonymous caller comes from the "IP" 7.
        $this->publishWith(['http.rate_limit_per_minute' => self::LIMIT, 'http.user_resolver' => GenericUserResolver::class]);
        $this->sendTimes(self::LIMIT, self::USER_ID_AS_IP);

        $this->publishWith(['http.rate_limit_per_minute' => self::LIMIT]);

        $this->sendOne(self::USER_ID_AS_IP)->assertCreated();
    }

    public function test_two_users_do_not_share_a_bucket_even_from_one_ip(): void
    {
        $this->actingAs(User::create());
        $this->sendTimes(self::LIMIT, self::IP);

        $this->actingAs(User::create());

        $this->sendOne(self::IP)->assertCreated();
    }

    public function test_another_ip_has_its_own_bucket(): void
    {
        $this->sendTimes(self::LIMIT, self::IP);

        $this->sendOne(self::OTHER_IP)->assertCreated();
    }

    public function test_the_limit_resets_after_a_minute(): void
    {
        $this->sendTimes(self::LIMIT, self::IP);

        $this->travel(61)->seconds();

        $this->sendOne(self::IP)->assertCreated();
    }

    private function sendTimes(int $times, string $ip = self::IP): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->sendOne($ip)->assertCreated();
        }
    }

    private function sendOne(string $ip = self::IP): TestResponse
    {
        return $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES], server: ['REMOTE_ADDR' => $ip]);
    }
}
