<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Schemas;

use Hdruk\EventAnalytics\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A schema whose rules and messages a test sets. Tests that use it reset it in tearDown().
 */
final class ConfigurableSchema extends Schema
{
    /** @var array<string, mixed> */
    public static array $rules = [];

    /** @var array<string, string> */
    public static array $messages = [];

    public static bool $throws = false;

    /** How many database queries rules() runs while building the rules. */
    public static int $queries = 0;

    public static function reset(): void
    {
        self::$rules = [];
        self::$messages = [];
        self::$throws = false;
        self::$queries = 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        for ($i = 0; $i < self::$queries; $i++) {
            DB::select('select 1');
        }

        if (self::$throws) {
            throw new RuntimeException('SENTINEL-VALUE-7f3a');
        }

        return self::$rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::$messages;
    }
}
