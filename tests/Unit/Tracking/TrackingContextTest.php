<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Tracking;

use Hdruk\EventAnalytics\Tests\TestCase;
use Hdruk\EventAnalytics\Tracking\TrackingContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What an extractor can read: the request's route parameters, query string and body, and the
 * response's status and decoded JSON body.
 */
final class TrackingContextTest extends TestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: \Closure(): \Symfony\Component\HttpFoundation\Response}>
     */
    public static function responsesWithoutJson(): iterable
    {
        yield 'HTML' => [fn () => new Response('<p>{"data": 1}</p>', 200, ['Content-Type' => 'text/html'])];
        yield 'plain text that is valid JSON' => [fn () => new Response('{"data": 1}', 200, ['Content-Type' => 'text/plain'])];
        yield 'malformed JSON' => [fn () => new Response('{"data":', 200, ['Content-Type' => 'application/json'])];
        yield 'streamed' => [fn () => new StreamedResponse(fn () => print ('{"data": 1}'), 200, ['Content-Type' => 'application/json'])];
        yield 'a file' => [fn () => new BinaryFileResponse(__FILE__, 200, ['Content-Type' => 'application/json'])];
    }

    /**
     * @param  \Closure(): \Symfony\Component\HttpFoundation\Response  $response
     */
    #[DataProvider('responsesWithoutJson')]
    public function test_a_response_without_a_json_body_gives_null(\Closure $response): void
    {
        $context = new TrackingContext(Request::create('/'), $response());

        $this->assertSame([null, null], [$context->responseJson(), $context->responseJson('data')]);
    }

    public function test_a_plain_response_with_a_json_content_type_is_decoded(): void
    {
        $response = new Response('{"data":[{"id":3}]}', 200, ['Content-Type' => 'application/vnd.api+json']);

        $this->assertSame([3], (new TrackingContext(Request::create('/'), $response))->responseJson('data.*.id'));
    }

    public function test_the_body_is_decoded_once_however_often_it_is_read(): void
    {
        $response = new JsonResponse(['data' => [['id' => 3]]]);
        $context = new TrackingContext(Request::create('/'), $response);
        $context->responseJson('data');

        // Changing the body afterwards shows the first decoding is the one kept.
        $response->setData(['data' => [['id' => 9]]]);

        $this->assertSame([3], $context->responseJson('data.*.id'));
    }

    public function test_input_reads_the_body_never_the_query_string_or_files(): void
    {
        $request = Request::create('/datasets?term=from-query', 'POST', ['name' => 'from-body']);

        $context = new TrackingContext($request, new JsonResponse);

        $this->assertSame([['name' => 'from-body'], null, 'fallback'], [$context->input(), $context->input('term'), $context->input('missing', 'fallback')]);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_it_gives_the_request_and_response_and_their_parts(): void
    {
        $request = Request::create('/datasets/12?filter[licence]=open', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"name":"x"}');
        $request->setRouteResolver(fn () => (new Route('POST', 'datasets/{dataset}', []))->bind($request));
        $response = new JsonResponse(['data' => [['id' => 3], ['id' => 7]], 'meta' => ['total' => 40]], 201);

        $context = new TrackingContext($request, $response);

        $this->assertSame($request, $context->request());
        $this->assertSame($response, $context->response());
        $this->assertSame(201, $context->status());
        $this->assertSame('12', $context->route('dataset'));
        $this->assertSame(['filter' => ['licence' => 'open']], $context->query());
        $this->assertSame('open', $context->query('filter.licence'));
        $this->assertSame('none', $context->query('missing', 'none'));
        $this->assertSame('x', $context->input('name'));
        $this->assertSame([3, 7], $context->responseJson('data.*.id'));
        $this->assertSame(40, $context->responseJson('meta.total'));
        $this->assertSame(['data' => [['id' => 3], ['id' => 7]], 'meta' => ['total' => 40]], $context->responseJson());
    }
}
