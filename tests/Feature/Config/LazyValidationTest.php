<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Config;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Contracts\TrackingGate;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\CountingConfigValidator;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\NotAContract;
use Hdruk\EventAnalytics\Tests\Fixtures\Config\ThrowingConfigValidator;
use Hdruk\EventAnalytics\Tests\TestCase;
use LogicException;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;

final class LazyValidationTest extends TestCase
{
    private const UNPUBLISHED = 'The event-analytics config is not published: run php artisan vendor:publish --tag=event-analytics-config.';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function environments(): iterable
    {
        yield 'testing (strict by default)' => ['testing'];
        yield 'production (not strict)' => ['production'];
    }

    #[DataProvider('environments')]
    public function test_an_unpublished_config_throws_on_use_naming_vendor_publish_and_logs_nothing(string $environment): void
    {
        $this->app['env'] = $environment;

        $this->assertThrowsOnUse(self::UNPUBLISHED);
        $this->assertSame([], $this->logged);
    }

    #[DataProvider('environments')]
    public function test_an_invalid_config_throws_on_use_whatever_the_environment_strict_mode_or_switches_say(string $environment): void
    {
        $this->app['env'] = $environment;
        $config = self::stub();
        $config['strict'] = false;
        $config['global']['tracking_enabled'] = false;
        $config['events'][self::STUB_EVENT]['enabled'] = 1;
        $this->publish($config);

        $this->assertThrowsOnUse(self::invalid('event "'.self::STUB_EVENT.'": enabled must be true or false'));
    }

    public function test_the_first_failure_logs_one_error_line_naming_the_first_problem_and_counting_the_rest(): void
    {
        $config = self::stub();
        $config['global']['driver'] = NotAContract::class;
        $config['http']['guard'] = '';
        $config['events'][self::STUB_EVENT]['channel'] = self::STRING_CHANNEL;
        $this->publish($config);

        $expected = self::invalid('global.driver must name a class implementing '.TrackingGate::class.', and 2 more problems');

        $this->assertThrowsOnUse($expected);
        $this->assertSame([['level' => 'error', 'message' => $expected]], $this->logged);
    }

    public function test_one_more_problem_is_counted_in_the_singular(): void
    {
        $config = self::stub();
        $config['http']['guard'] = '';
        $config['strict'] = 'yes';
        $this->publish($config);

        $this->assertThrowsOnUse(self::invalid('strict must be true, false or null, and 1 more problem'));
    }

    public function test_an_empty_env_value_throws_naming_the_key(): void
    {
        $config = $this->withEnv(['EVENT_ANALYTICS_ENABLED' => ''], fn () => self::stub());
        $this->publish($config);

        $this->assertThrowsOnUse(self::invalid('global.tracking_enabled must be true or false'));
    }

    public function test_a_failing_config_is_validated_and_logged_once_per_process(): void
    {
        $config = self::stub();
        $config['max_properties_bytes'] = 0;
        $this->publish($config);

        $expected = self::invalid('max_properties_bytes must be an integer of 1 or more');
        $this->assertThrowsOnUse($expected);

        // Fixing the config later in the same process changes nothing: the result is kept.
        $this->publish(self::stub());
        $this->assertThrowsOnUse($expected);

        $this->assertCount(1, $this->logged);
    }

    #[DefineEnvironment('bootWithInvalidConfigAndCountingValidator')]
    public function test_the_provider_boots_without_throwing_or_validating_the_whole_config(): void
    {
        $validator = $this->app->make(ConfigValidator::class);

        $this->assertInstanceOf(CountingConfigValidator::class, $validator);
        $this->assertSame(0, $validator->fullValidations);

        $this->assertThrowsOnUse(self::invalid('event "'.self::STUB_EVENT.'": channel must be a Channel case'));
        $this->assertSame(1, $validator->fullValidations);
    }

    public function test_an_error_during_validation_is_thrown_on_every_use_never_skipped(): void
    {
        $this->app->instance(ConfigValidator::class, new ThrowingConfigValidator);
        $this->publish(self::stub());

        // Nothing is kept from a validation that didn't finish: each use tries again and throws.
        foreach (['first', 'second'] as $use) {
            try {
                $this->app->make(ConfigValidator::class)->ensureValid();
                $this->fail("The $use use passed without the config being validated.");
            } catch (LogicException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_an_error_during_validation_is_not_converted_or_logged(): void
    {
        $this->app->instance(ConfigValidator::class, new ThrowingConfigValidator);
        $this->publish(self::stub());

        try {
            $this->app->make(ConfigValidator::class)->ensureValid();
            $this->fail('Expected the validation error.');
        } catch (LogicException $e) {
            // The original error, so its cause stays visible: it is not a config setup error.
            $this->assertSame(ThrowingConfigValidator::MESSAGE, $e->getMessage());
        }

        $this->assertSame([], $this->logged);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_a_clean_config_passes_and_logs_nothing(): void
    {
        $this->publish(self::stub());

        $this->app->make(ConfigValidator::class)->ensureValid();

        $this->assertSame([], $this->logged);
    }

    public function test_a_passing_config_is_validated_once_per_process(): void
    {
        $this->publish(self::stub());
        $this->app->make(ConfigValidator::class)->ensureValid();

        $broken = self::stub();
        $broken['max_properties_bytes'] = 0;
        $this->publish($broken);
        $this->app->make(ConfigValidator::class)->ensureValid();

        $this->assertSame([], $this->logged);
    }

    public function test_missing_keys_unknown_keys_and_an_empty_schema_token_neither_block_tracking_nor_log(): void
    {
        $config = $this->withEnv(['EVENT_ANALYTICS_SCHEMA_TOKEN' => ''], fn () => self::stub());
        unset($config['max_properties_bytes'], $config['http']['routes']);
        $config['global']['enabled'] = true;
        $config['events'][self::STUB_EVENT]['label'] = 'x';
        $this->publish($config);

        $this->app->make(ConfigValidator::class)->ensureValid();

        $this->assertSame([], $this->logged);
    }

    /**
     * @return iterable<string, array{0: int}>
     */
    public static function versionMismatches(): iterable
    {
        yield 'lower' => [1];
        yield 'higher' => [3];
    }

    #[DataProvider('versionMismatches')]
    public function test_a_config_version_mismatch_neither_blocks_tracking_nor_logs(int $configVersion): void
    {
        $this->app->instance(ConfigValidator::class, new ConfigValidator(2));
        $config = self::stub();
        $config['config_version'] = $configVersion;
        $this->publish($config);

        $this->app->make(ConfigValidator::class)->ensureValid();

        $this->assertSame([], $this->logged);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    protected function bootWithInvalidConfigAndCountingValidator($app): void
    {
        $config = self::stub();
        $config['events'][self::STUB_EVENT]['channel'] = self::STRING_CHANNEL;
        $this->publish($config, $app);
        $app->singleton(ConfigValidator::class, CountingConfigValidator::class);
    }

    /**
     * The message for an invalid config: the problems part as given, wrapped in the fixed text.
     */
    private static function invalid(string $problems): string
    {
        return 'Invalid event-analytics config: '.$problems.'; run php artisan event-analytics:list --validate.';
    }

    private function assertThrowsOnUse(string $message): void
    {
        try {
            $this->app->make(ConfigValidator::class)->ensureValid();
        } catch (InvalidConfigException $e) {
            $this->assertSame($message, $e->getMessage());

            return;
        }

        $this->fail('Expected an InvalidConfigException.');
    }

    /**
     * Runs $callback with env variables set, then restores them.
     *
     * @template T
     *
     * @param  array<string, string>  $variables
     * @param  callable(): T  $callback
     * @return T
     */
    private function withEnv(array $variables, callable $callback): mixed
    {
        foreach ($variables as $name => $value) {
            putenv("$name=$value");
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        try {
            return $callback();
        } finally {
            foreach (array_keys($variables) as $name) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            }
        }
    }
}
