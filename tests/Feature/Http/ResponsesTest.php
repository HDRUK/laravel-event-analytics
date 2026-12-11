<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Http;

use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Successful requests: the response for each write mode, and the row stored for a product event
 * with a subject (a collection-link click). Each default event's row is checked end to end in
 * DefaultEventsEndToEndTest.
 */
final class ResponsesTest extends EndpointTestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_a_response_never_holds_the_activity_id(): void
    {
        $response = $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]);

        $response->assertExactJson(['status' => 'written']);
        $this->assertStringNotContainsString((string) $this->row()->id, $response->getContent() ?: '');
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: WriteMode, 1: int, 2: string}>
     */
    public static function writeModes(): iterable
    {
        yield 'sync' => [WriteMode::Sync, 201, 'written'];
        yield 'defer' => [WriteMode::Defer, 202, 'accepted'];
        yield 'queue' => [WriteMode::Queue, 202, 'accepted'];
    }

    #[DataProvider('writeModes')]
    public function test_each_write_mode_gives_its_status_and_body_and_writes_the_row(WriteMode $mode, int $status, string $body): void
    {
        $this->publishWith(['write_mode' => $mode]);

        $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES])
            ->assertStatus($status)
            ->assertExactJson(['status' => $body]);

        // The deferred write ran when the test request ended; the queued job ran on the sync queue.
        $this->assertSame(self::PROPERTIES, json_decode($this->row()->properties, true));
    }

    public function test_a_collection_link_click_with_a_subject_and_causer_is_stored_column_by_column(): void
    {
        $this->withSubjectEvent();
        $user = User::create();
        $this->actingAs($user);
        $dataset = Dataset::create();

        $this->sendEnvelope([
            'event' => self::SUBJECT_EVENT,
            'subject' => ['type' => TrackingSubject::Dataset->value, 'id' => $dataset->getKey()],
            'properties' => self::SUBJECT_PROPERTIES,
        ])->assertCreated()->assertExactJson(['status' => 'written']);

        $row = $this->row();
        $this->assertSame('clicks', $row->log_name);
        $this->assertSame('clicked_collection_link', $row->event);
        $this->assertSame('click_clicked_collection_link', $row->description);
        $this->assertSame(Dataset::class, $row->subject_type);
        $this->assertSame($dataset->getKey(), $row->subject_id);
        $this->assertSame(User::class, $row->causer_type);
        $this->assertSame($user->getKey(), $row->causer_id);
        $this->assertSame(self::SUBJECT_PROPERTIES, json_decode($row->properties, true));
        $this->assertNull($row->batch_uuid);
        $this->assertSame($row->created_at, $row->updated_at);
    }
}
