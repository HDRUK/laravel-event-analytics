<?php

namespace Hdruk\EventAnalytics\Tests\Feature;

use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\EventAnalyticsServiceProvider;
use Hdruk\EventAnalytics\Facades\EventAnalytics;
use Hdruk\EventAnalytics\Schemas\Schema;
use Hdruk\EventAnalytics\Tests\TestCase;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Filesystem\Filesystem;
use Orchestra\Testbench\Attributes\DefineEnvironment;

final class ServiceProviderTest extends TestCase
{
    private string $configPath;

    protected function tearDown(): void
    {
        if (isset($this->configPath)) {
            (new Filesystem)->deleteDirectory($this->configPath);
        }

        parent::tearDown();
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_the_provider_boots_without_a_published_config(): void
    {
        $this->assertNull(config(self::CONFIG_KEY));
        $this->assertNotEmpty($this->app->getProviders(EventAnalyticsServiceProvider::class));
    }

    public function test_the_package_stub_is_never_merged_into_the_runtime_config(): void
    {
        // A key that exists only in the package stub must not be visible.
        $this->assertNull(config(self::CONFIG_KEY.'.config_version'));
        $this->assertNull(config(self::CONFIG_KEY.'.global.driver'));
        $this->assertNull(config(self::CONFIG_KEY.'.events'));
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    #[DefineEnvironment('useTemporaryConfigPath')]
    public function test_vendor_publish_copies_the_stub_into_the_project_config_directory(): void
    {
        $target = $this->configPath.'/event-analytics.php';
        $this->assertFileDoesNotExist($target);

        $this->artisan('vendor:publish', ['--tag' => 'event-analytics-config'])->assertSuccessful();

        $this->assertFileExists($target);
        $this->assertFileEquals(self::STUB, $target);
    }

    public function test_the_stub_loads_with_every_enum_and_schema_class_it_names(): void
    {
        $config = require self::STUB;

        $this->assertIsArray($config);
        // Any whole number of 1 or more: raising it is a normal release change, not a test change.
        $this->assertIsInt($config['config_version']);
        $this->assertGreaterThanOrEqual(1, $config['config_version']);
        $this->assertSame(WriteMode::Sync, $config['write_mode']);
        $this->assertSame([
            'pages.viewed',
            'clicks.clicked_referral_link',
            'users.created',
            'enquiries.submitted',
            'clicks.clicked_internal_link',
            'forms.submitted',
            'searches.filtered',
        ], array_keys($config['events']));

        foreach ($config['events'] as $key => $event) {
            $this->assertInstanceOf(Channel::class, $event['channel'], $key);
            $this->assertTrue(is_subclass_of($event['schema'], Schema::class), $key);
        }
    }

    public function test_the_facade_and_the_container_resolve_the_same_singleton(): void
    {
        $tracker = $this->app->make(EventTracker::class);

        $this->assertInstanceOf(EventTracker::class, $tracker);
        $this->assertSame($tracker, $this->app->make(EventTracker::class));
        $this->assertSame($tracker, EventAnalytics::getFacadeRoot());
    }

    protected function useTemporaryConfigPath($app): void
    {
        $this->configPath = sys_get_temp_dir().'/event-analytics-config-'.bin2hex(random_bytes(6));
        mkdir($this->configPath);
        $app->useConfigPath($this->configPath);
    }
}
