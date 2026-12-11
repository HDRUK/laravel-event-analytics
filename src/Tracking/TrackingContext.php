<?php

namespace Hdruk\EventAnalytics\Tracking;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a schema's fromHttp() and subjectFromHttp() read: the request a tracked route served and
 * its response. Built by the middleware in terminate(), after the response has been sent, so
 * nothing here adds to the response time. Everything read is untrusted: what an extractor
 * returns is sanitised, then validated, and only validated keys are stored.
 */
final class TrackingContext
{
    /*
     * $decoded and $json cache the response body only. A JSON request body needs no cache here:
     * Laravel's Request::json() decodes it once and keeps the result on the request.
     */

    /** Whether the response body has been decoded yet; it is decoded at most once. */
    private bool $decoded = false;

    /** The decoded response body, once $decoded is true. */
    private mixed $json = null;

    public function __construct(
        private readonly Request $request,
        private readonly Response $response,
    ) {}

    public function request(): Request
    {
        return $this->request;
    }

    public function response(): Response
    {
        return $this->response;
    }

    public function status(): int
    {
        return $this->response->getStatusCode();
    }

    /**
     * A route parameter, or the model bound to it.
     */
    public function route(string $param): mixed
    {
        return $this->request->route($param);
    }

    /**
     * The query string, or one value from it, by dot notation for a nested value
     * (`filter.licence`), as responseJson() reads the response.
     */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        return data_get($this->request->query(), $key, $default);
    }

    /**
     * The body (form fields or JSON), or one value from it by dot notation; never the query
     * string or files.
     */
    public function input(?string $key = null, mixed $default = null): mixed
    {
        $body = $this->request->isJson() ? $this->request->json()->all() : $this->request->request->all();

        return data_get($body, $key, $default);
    }

    /**
     * The decoded JSON response body, or a value from it by `data_get()` path, such as
     * `data.*.id`. The body is decoded the first time it is read, and only then. Null when the
     * response isn't JSON, or is streamed or a file.
     */
    public function responseJson(?string $path = null): mixed
    {
        if (! $this->decoded) {
            $this->decoded = true;
            $this->json = $this->decodeResponse();
        }

        return $path === null ? $this->json : data_get($this->json, $path);
    }

    /**
     * Streamed and file responses have no content to read (getContent() is false), so they fail
     * to decode, like malformed JSON.
     */
    private function decodeResponse(): mixed
    {
        $type = $this->response->headers->get('Content-Type') ?? '';
        if (! $this->response instanceof JsonResponse && ! str_contains($type, 'json')) {
            return null;
        }

        try {
            return json_decode((string) $this->response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }
}
