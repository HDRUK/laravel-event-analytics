<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Writing;

use Carbon\CarbonImmutable;
use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Schemas\EmptySchema;
use Hdruk\EventAnalytics\Tests\Feature\Tracking\TrackingTestCase;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Activitylog\Facades\LogBatch;

/**
 * A write mode changes only when a row is written, never whether it is or what it holds.
 */
final class WriteModeParityTest extends TrackingTestCase
{
    private const EVENT = 'pages.viewed';

    private const PATHS = ['/first', '/second', '/third'];

    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
        $this->useDatabaseQueue();
    }

    /**
     * @return iterable<string, array{0: WriteMode}>
     */
    public static function modes(): iterable
    {
        foreach (WriteMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * Each write mode with each failing response status.
     *
     * @return iterable<string, array{0: WriteMode, 1: int}>
     */
    public static function modesAndFailingStatuses(): iterable
    {
        foreach (WriteMode::cases() as $mode) {
            foreach ([403, 404, 422, 500, 503] as $status) {
                yield "{$mode->value}, $status" => [$mode, $status];
            }
        }
    }

    #[DataProvider('modesAndFailingStatuses')]
    public function test_a_request_ending_4xx_or_5xx_after_tracking_gives_the_same_rows_in_every_mode(WriteMode $mode, int $status): void
    {
        // Outside a database transaction: a sync row inside one is rolled back with it.
        $this->publishWith(['write_mode' => $mode]);
        Route::get('/tracks-twice-then-fails', function () use ($status): never {
            $this->tracker()->track(self::EVENT, ['path' => self::PATHS[0]]);
            $this->tracker()->track(self::EVENT, ['path' => self::PATHS[1]]);
            abort($status);
        });

        $this->get('/tracks-twice-then-fails')->assertStatus($status);
        $this->runQueueWorker();

        $this->assertSame([self::PATHS[0], self::PATHS[1]], $this->paths());
    }

    public function test_a_transaction_rollback_removes_a_sync_row(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Sync]);

        try {
            DB::transaction(function (): never {
                $this->tracker()->track(self::EVENT, ['path' => self::PATHS[0]]);
                throw new RuntimeException('The operation failed after tracking.');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame([], $this->rows());
    }

    #[DataProvider('modes')]
    public function test_a_host_batch_never_reaches_the_packages_rows_in_any_mode(WriteMode $mode): void
    {
        $this->publishWith(['write_mode' => $mode]);

        LogBatch::startBatch();
        activity()->log('host_row');
        $this->tracker()->track(self::EVENT, ['path' => self::PATHS[0]]);
        $this->writePending();
        LogBatch::endBatch();

        [$hostRow, $packageRow] = $this->rows();
        $this->assertNotNull($hostRow->batch_uuid);
        $this->assertNull($packageRow->batch_uuid);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    #[DataProvider('modes')]
    public function test_several_calls_write_one_row_each_with_nothing_carried_over(WriteMode $mode): void
    {
        $this->publishWith(['write_mode' => $mode]);
        $calls = [];
        foreach (self::PATHS as $i => $path) {
            $calls[] = [$path, Dataset::create()->getKey(), User::create()->getKey(), CarbonImmutable::parse('2026-01-01 09:00:00', 'UTC')->addMinutes($i)];
        }

        foreach ($calls as [$path, $datasetId, $userId, $createdAt]) {
            $this->tracker()->track(self::EVENT, ['path' => $path], Dataset::findOrFail($datasetId), ['causer' => User::findOrFail($userId), 'created_at' => $createdAt]);
        }
        $this->writePending();

        $rows = $this->rows();
        $this->assertCount(count(self::PATHS), array_unique(array_column($rows, 'id')));
        $this->assertSame(
            array_map(fn (array $call): array => [$call[0], $call[1], $call[2], $call[3]->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s')], $calls),
            array_map(fn (object $row): array => [json_decode($row->properties, true)['path'], $row->subject_id, $row->causer_id, $row->created_at], $rows),
        );
    }

    public function test_a_mix_of_modes_in_one_request_writes_every_row_each_at_its_own_time(): void
    {
        $events = [];
        foreach (WriteMode::cases() as $mode) {
            $events["mixes.{$mode->value}"] = ['schema' => EmptySchema::class, 'channel' => Channel::Server, 'write_mode' => $mode];
        }
        $this->publishWith(['events' => $events]);
        Route::get('/tracks-in-every-mode', function (): array {
            foreach (WriteMode::cases() as $mode) {
                $this->tracker()->track("mixes.{$mode->value}");
            }

            return ['rows' => DB::table('activity_log')->count()];
        });

        $this->get('/tracks-in-every-mode')->assertExactJson(['rows' => 1]);
        $this->assertSame(['sync', 'defer'], array_column($this->rows(), 'event'));
        $this->runQueueWorker();

        $this->assertSame(['sync', 'defer', 'queue'], array_column($this->rows(), 'event'));
    }

    public function test_several_queued_jobs_run_in_one_worker_pass_write_one_row_each(): void
    {
        $this->publishWith(['write_mode' => WriteMode::Queue]);
        foreach (self::PATHS as $path) {
            $this->tracker()->track(self::EVENT, ['path' => $path]);
        }

        $this->runQueueWorker();

        $this->assertSame(self::PATHS, $this->paths());
        $this->assertSame(0, DB::table('jobs')->count());
    }

    /**
     * Writes what a deferred or queued call left pending: the deferred callbacks, then the jobs.
     */
    private function writePending(): void
    {
        $this->runDeferredCallbacks();
        $this->runQueueWorker();
    }

    /**
     * The `path` property of each row, oldest first.
     *
     * @return list<mixed>
     */
    private function paths(): array
    {
        return array_map(fn (object $row): mixed => json_decode($row->properties, true)['path'], $this->rows());
    }

    private function tracker(): EventTracker
    {
        return $this->app->make(EventTracker::class);
    }
}
