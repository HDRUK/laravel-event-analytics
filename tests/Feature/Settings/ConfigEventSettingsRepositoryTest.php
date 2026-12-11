<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Settings;

use Hdruk\EventAnalytics\Settings\ConfigEventSettingsRepository;
use Hdruk\EventAnalytics\Tests\TestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;

final class ConfigEventSettingsRepositoryTest extends TestCase
{
    private const EVENT = 'pages.viewed';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: callable(ConfigEventSettingsRepository): mixed}>
     */
    public static function writes(): iterable
    {
        yield 'set' => [fn (ConfigEventSettingsRepository $repository) => $repository->set(self::EVENT, true, true)];
        yield 'reset' => [fn (ConfigEventSettingsRepository $repository) => $repository->reset(self::EVENT)];
    }

    /**
     * @param  callable(ConfigEventSettingsRepository): mixed  $write
     */
    #[DataProvider('writes')]
    public function test_writing_throws_a_logic_exception_because_it_is_read_only(callable $write): void
    {
        // The toggle command relies on LogicException to explain that the repository is read-only.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The config settings repository is read-only.');

        $write(new ConfigEventSettingsRepository);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_an_event_has_no_overrides(): void
    {
        $this->assertOverrides(null, null, (new ConfigEventSettingsRepository)->get(self::EVENT));
    }

    /**
     * @return iterable<string, array{0: bool, 1: bool}>
     */
    public static function registryValues(): iterable
    {
        yield 'both on' => [true, true];
        yield 'enabled, no causer' => [true, false];
        yield 'disabled, causer' => [false, true];
        yield 'both off' => [false, false];
    }
}
