<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Export\RulesToJsonSchema;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Tests\TestCase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The tests every default schema with rules shares: each invalid payload is rejected on its key,
 * each valid payload is kept as sent, and the rules are within the exportable rule subset. Each
 * schema's test supplies the schema and its payloads; PHPUnit fails an empty data provider, so
 * neither list can be left empty.
 */
abstract class DefaultSchemaTestCase extends TestCase
{
    protected const MAX_BYTES = 2000;

    protected const PATH = '/about';

    abstract protected function schema(): Schema;

    /**
     * Payloads the schema must reject, with the key the error is on.
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    abstract public static function invalidPayloads(): iterable;

    /**
     * Payloads the schema must accept and keep exactly as sent.
     *
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    abstract public static function validPayloads(): iterable;

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidPayloads')]
    public function test_it_rejects_an_invalid_payload_on_its_key(array $payload, string $key): void
    {
        try {
            $this->schema()->validate($payload, self::MAX_BYTES);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return;
        }

        $this->fail('Expected a ValidationException.');
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('validPayloads')]
    public function test_it_accepts_a_valid_payload(array $payload): void
    {
        $this->assertSame($payload, $this->schema()->validate($payload, self::MAX_BYTES));
    }

    public function test_it_is_within_the_exportable_rule_subset(): void
    {
        $this->assertSame([], (new RulesToJsonSchema)->problems($this->schema()->rules()));
    }
}
