<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Http;

use Hdruk\EventAnalytics\Enums\WriteMode;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Successful requests: the response for each write mode, and the row stored for each default
 * interaction event and for CDS's collection-link click.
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

    /**
     * Each default interaction event, with properties its schema accepts.
     *
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function interactionDefaults(): iterable
    {
        yield 'pages.viewed' => ['pages.viewed', ['path' => '/datasets'], 'page_viewed'];
        yield 'clicks.clicked_referral_link' => ['clicks.clicked_referral_link', ['destination' => 'gateway', 'destination_url' => 'https://example.org/x', 'source_path' => '/about'], 'click_clicked_referral_link'];
        yield 'clicks.clicked_internal_link' => ['clicks.clicked_internal_link', ['destination_path' => '/datasets', 'source_path' => '/about'], 'click_clicked_internal_link'];
        yield 'forms.submitted' => ['forms.submitted', ['form' => 'contact_us'], 'form_submitted'];
        yield 'searches.filtered' => ['searches.filtered', ['filter_keys' => ['publisher', 'licence']], 'search_filtered'];
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    #[DataProvider('interactionDefaults')]
    public function test_each_default_interaction_event_is_stored_from_a_post(string $event, array $properties, string $description): void
    {
        // Three of them ship switched off.
        $this->publishWith([], [$event => ['enabled' => true]]);
        $user = User::create();
        $this->actingAs($user);

        $this->sendEnvelope(['event' => $event, 'properties' => $properties])->assertCreated();

        [$logName, $name] = explode('.', $event);
        $row = $this->row();
        $this->assertSame(
            [$logName, $name, $description, $properties, User::class, $user->getKey()],
            [$row->log_name, $row->event, $row->description, json_decode($row->properties, true), $row->causer_type, $row->causer_id],
        );
    }

    public function test_cds_collection_link_click_is_stored_as_cds_stores_it(): void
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
