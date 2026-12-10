<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Schemas;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Tests\TestCase;
use ReflectionClass;

/**
 * Keeps the default schemas' tests complete: each schema in the package has its own test, a schema
 * with rules has one built on DefaultSchemaTestCase (so it has valid and invalid payloads), and
 * the stub's events use exactly the package's schemas.
 */
final class DefaultSchemaCoverageTest extends TestCase
{
    private const SCHEMAS_DIRECTORY = __DIR__.'/../../../src/Schemas';

    private const SCHEMAS_NAMESPACE = 'Hdruk\\EventAnalytics\\Schemas\\';

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_every_schema_in_the_package_has_its_own_test(): void
    {
        $untested = array_filter(self::packageSchemas(), fn (string $schema): bool => ! class_exists(self::coveringTestOf($schema)));

        $this->assertSame([], array_values($untested));
    }

    public function test_every_schema_with_rules_is_tested_with_valid_and_invalid_payloads(): void
    {
        $withoutPayloads = array_filter(
            self::packageSchemas(),
            fn (string $schema): bool => (new $schema)->rules() !== [] && ! is_subclass_of(self::coveringTestOf($schema), DefaultSchemaTestCase::class),
        );

        $this->assertSame([], array_values($withoutPayloads));
    }

    public function test_the_stubs_events_use_exactly_the_package_schemas(): void
    {
        $this->assertEqualsCanonicalizing(
            self::packageSchemas(),
            array_values(array_unique(array_column(self::stub()['events'], 'schema'))),
        );
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_the_stubs_default_events_pass_config_validation(): void
    {
        $this->assertSame([], (new ConfigValidator)->problems(self::stub()));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Every concrete Schema subclass in src/Schemas.
     *
     * @return list<class-string<Schema>>
     */
    private static function packageSchemas(): array
    {
        $schemas = [];
        foreach (glob(self::SCHEMAS_DIRECTORY.'/*.php') ?: [] as $file) {
            $class = self::SCHEMAS_NAMESPACE.basename($file, '.php');
            if (is_subclass_of($class, Schema::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $schemas[] = $class;
            }
        }

        return $schemas;
    }

    private static function coveringTestOf(string $schema): string
    {
        return __NAMESPACE__.'\\'.class_basename($schema).'Test';
    }
}
