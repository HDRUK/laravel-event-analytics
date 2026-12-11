<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Http;

use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\TrackingTestCase;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\CollectionLinkSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\DefineEnvironment;

/**
 * For tests of `POST api/tracked_events`. Requests are sent with a raw body, as a front-end
 * server sends them, so the body cap, the JSON decoding and the sanitiser all see what was sent.
 *
 * Debug mode is off, as in production: with it on, Laravel adds the exception's message and
 * trace to error responses, so a 404 from the package could never match an undefined route's.
 */
#[DefineEnvironment('publishTheStub')]
abstract class EndpointTestCase extends TrackingTestCase
{
    protected const URI = '/api/tracked_events';

    /** A route that doesn't exist, whose 404 the package's own 404s must match. */
    protected const UNDEFINED_URI = '/api/no_such_route';

    /** An interaction event in the stub with no subject types, and properties that pass its schema. */
    protected const EVENT = 'pages.viewed';

    protected const PROPERTIES = ['path' => '/datasets'];

    /** An interaction event accepting a dataset subject (see withSubjectEvent()). */
    protected const SUBJECT_EVENT = 'clicks.clicked_collection_link';

    protected const SUBJECT_PROPERTIES = ['source_path' => '/collections/1'];

    /** The headers a front-end server sends: a JSON body, and JSON wanted back. */
    protected const JSON_HEADERS = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    /**
     * Each way tracking is off for the whole app: published config changes, then app config.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function offStates(): iterable
    {
        yield 'the tracking switch is off' => [['global.tracking_enabled' => false], []];
        yield 'activitylog.enabled is false' => [[], ['activitylog.enabled' => false]];
        yield 'the config is invalid' => [['strict' => 'yes'], []];
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function strictModes(): iterable
    {
        yield 'non-strict' => [false];
        yield 'strict' => [true];
    }

    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('app.debug', false);
    }

    /**
     * The stub published before the provider boots, so its routes are registered.
     */
    protected function publishTheStub($app): void
    {
        $this->publish(self::stub(), $app);
    }

    /**
     * Sends a raw body to the endpoint as JSON, as a front-end server does.
     *
     * @param  array<string, string>  $server  extra server variables, e.g. REMOTE_ADDR
     */
    protected function send(string $body, string $uri = self::URI, array $server = []): TestResponse
    {
        return $this->call('POST', $uri, [], [], [], [...self::JSON_HEADERS, ...$server], $body);
    }

    /**
     * Sends an envelope, JSON-encoded.
     *
     * @param  array<string, mixed>  $envelope
     * @param  array<string, string>  $server
     */
    protected function sendEnvelope(array $envelope, string $uri = self::URI, array $server = []): TestResponse
    {
        return $this->send(json_encode($envelope, JSON_THROW_ON_ERROR), $uri, $server);
    }

    /**
     * The response an undefined route gives a request with this method: what every hidden 404
     * must equal.
     */
    protected function undefinedRouteResponse(string $method = 'POST'): TestResponse
    {
        return $this->call($method, self::UNDEFINED_URI, [], [], [], self::JSON_HEADERS, '{}');
    }

    /**
     * Asserts the response is the host's standard 404: what an undefined route at the route's
     * path would give. Laravel's 404 names the path, so the other URL's is compared with its
     * path swapped for the route's.
     */
    protected function assertHidden(TestResponse $response, string $uri = self::URI, string $method = 'POST'): void
    {
        $undefined = $this->undefinedRouteResponse($method);
        $expected = str_replace(ltrim(self::UNDEFINED_URI, '/'), ltrim($uri, '/'), $undefined->getContent() ?: '');

        $response->assertNotFound();
        $this->assertSame([$undefined->headers->get('Content-Type'), $expected], [$response->headers->get('Content-Type'), $response->getContent()]);
    }

    /**
     * Asserts a 422 in Laravel's validation format, with exactly these errors and nothing stored.
     *
     * @param  array<string, list<string>>  $errors
     */
    protected function assertRejected(TestResponse $response, array $errors): void
    {
        $response->assertUnprocessable();
        $this->assertSame(['message', 'errors'], array_keys($response->json()));
        $this->assertSame($errors, $response->json('errors'));
        $this->assertSame([], $this->rows());
    }

    /**
     * Publishes the stub with SUBJECT_EVENT added, as CDS registers its collection-link click: an
     * interaction event accepting a dataset subject, with the fixture subjects enum.
     *
     * @param  array<string, mixed>  $changes  dot-notation config changes
     * @param  array<string, mixed>  $eventChanges  fields changed on SUBJECT_EVENT
     */
    protected function withSubjectEvent(array $changes = [], array $eventChanges = []): void
    {
        $this->publishWith(
            ['subjects' => TrackingSubject::class, ...$changes],
            [self::SUBJECT_EVENT => [
                'schema' => CollectionLinkSchema::class,
                'channel' => Channel::Interaction,
                'subject_types' => [TrackingSubject::Dataset],
                ...$eventChanges,
            ]],
        );
    }
}
