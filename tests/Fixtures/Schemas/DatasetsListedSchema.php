<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

use Closure;
use Hdruk\EventAnalytics\Rules\Identifier;
use Hdruk\EventAnalytics\Rules\SafePath;
use Hdruk\EventAnalytics\Rules\SafeText;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Tracking\TrackingContext;
use Illuminate\Database\Eloquent\Model;

/**
 * An index endpoint's event, as in the package's own example: the IDs the response returned and
 * the query's filter keys. A test may replace either extractor, and counts how often fromHttp()
 * runs, to prove when it doesn't.
 *
 * Why the extractors can be replaced through static closures: the config names the schema by
 * class, and the tracker builds a new instance with app() on each call, so a test can't change
 * an instance's behaviour. The alternatives were one schema class per behaviour under test (a
 * bound subject, each kind of exception), or a non-final fixture bound into the container per
 * test; both mean more code than a one-line closure. The closures are static so every instance
 * shares them, and TestCase::tearDown() resets them after every test so none leaks into the next.
 */
final class DatasetsListedSchema extends Schema
{
    public static int $extractions = 0;

    /** @var (Closure(TrackingContext): array<array-key, mixed>)|null */
    public static ?Closure $fromHttp = null;

    /** @var (Closure(TrackingContext): ?Model)|null */
    public static ?Closure $subjectFromHttp = null;

    public static function reset(): void
    {
        self::$extractions = 0;
        self::$fromHttp = null;
        self::$subjectFromHttp = null;
    }

    public function rules(): array
    {
        return [
            'path' => ['nullable', new SafePath],
            'term' => ['nullable', new SafeText(100)],
            'filter_keys' => ['list', 'max:50'],
            'filter_keys.*' => [new Identifier],
            'result_ids' => ['list', 'max:500'],
            'result_ids.*' => ['integer'],
            'result_total' => ['nullable', 'integer'],
        ];
    }

    public function fromHttp(TrackingContext $ctx): array
    {
        self::$extractions++;

        if (self::$fromHttp !== null) {
            return (self::$fromHttp)($ctx);
        }

        return [
            'filter_keys' => array_keys((array) $ctx->query('filter', [])),
            'result_ids' => $ctx->responseJson('data.*.id') ?? [],
            'result_total' => $ctx->responseJson('meta.total'),
        ];
    }

    public function subjectFromHttp(TrackingContext $ctx): ?Model
    {
        return self::$subjectFromHttp === null ? null : (self::$subjectFromHttp)($ctx);
    }
}
