<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Integration;

use Hdruk\EventAnalytics\Facades\EventAnalytics;
use Hdruk\EventAnalytics\Tests\Feature\Http\EndpointTestCase;
use Hdruk\EventAnalytics\Tests\Fixtures\Enquiry;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Each default event, end to end, through each entry point that applies to it as shipped: the
 * service, called from a host route as a product's controller does, for every default; and the
 * tracked-events endpoint for the interaction defaults. The default schemas don't read requests
 * (fromHttp() returns nothing), so the middleware applies to none of them until a product adds an
 * extractor; the middleware are tested end to end with a fixture event that has one.
 *
 * Each test checks every activity_log column, in the stub's write mode (sync). Strict mode is on,
 * as in testing, so any failure throws.
 */
final class DefaultEventsEndToEndTest extends EndpointTestCase
{
    private const NOW = '2026-06-01 12:00:00';

    /** The default events the stub ships disabled, switched on for these tests. */
    private const DISABLED_BY_DEFAULT = ['clicks.clicked_internal_link', 'forms.submitted', 'searches.filtered'];

    private const REFERRAL_PROPERTIES = ['destination' => 'gateway', 'destination_url' => 'https://example.org/dataset/1', 'source_path' => '/about'];

    private const INTERNAL_LINK_PROPERTIES = ['destination_path' => '/datasets/1', 'source_path' => '/'];

    private const FORM_PROPERTIES = ['form' => 'data_access_request'];

    private const FILTER_PROPERTIES = ['filter_keys' => ['publisher', 'year']];

    /** A host route that calls the service, and answers this. */
    private const HOST_URI = '/host/action';

    private const HOST_BODY = ['done' => true];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(self::NOW);
        $this->publishWith(['subjects' => TrackingSubject::class], array_fill_keys(self::DISABLED_BY_DEFAULT, ['enabled' => true]));
    }

    /**
     * Each default event: its properties, its subject ('user', 'enquiry' or none), whether a user
     * is signed in, and its description.
     *
     * @return iterable<string, array{string, array<string, mixed>, ?string, bool, string}>
     */
    public static function defaultEvents(): iterable
    {
        yield 'pages.viewed' => [self::EVENT, self::PROPERTIES, null, true, 'page_viewed'];
        yield 'clicks.clicked_referral_link' => ['clicks.clicked_referral_link', self::REFERRAL_PROPERTIES, null, true, 'click_clicked_referral_link'];
        // Sign-up: the new user is the subject, and no user is signed in yet.
        yield 'users.created' => ['users.created', [], 'user', false, 'user_created'];
        yield 'enquiries.submitted' => ['enquiries.submitted', [], 'enquiry', true, 'enquiry_submitted'];
        yield 'clicks.clicked_internal_link' => ['clicks.clicked_internal_link', self::INTERNAL_LINK_PROPERTIES, null, true, 'click_clicked_internal_link'];
        yield 'forms.submitted' => ['forms.submitted', self::FORM_PROPERTIES, null, true, 'form_submitted'];
        yield 'searches.filtered' => ['searches.filtered', self::FILTER_PROPERTIES, null, true, 'search_filtered'];
    }

    /**
     * The interaction defaults: the events the endpoint accepts.
     *
     * @return iterable<string, array{string, array<string, mixed>, ?string, bool, string}>
     */
    public static function interactionDefaults(): iterable
    {
        foreach (self::defaultEvents() as $name => $case) {
            if ($case[2] === null) {
                yield $name => $case;
            }
        }
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $properties
     */
    #[DataProvider('defaultEvents')]
    public function test_each_default_event_through_the_service(string $event, array $properties, ?string $subjectKind, bool $signedIn, string $description): void
    {
        $causer = $signedIn ? $this->signIn() : null;
        $subject = match ($subjectKind) {
            'user' => User::create(),
            'enquiry' => Enquiry::create(),
            default => null,
        };
        Route::post(self::HOST_URI, function () use ($event, $properties, $subject): array {
            [$logName, $name] = explode('.', $event);
            // As a product calls each: a verb for a model, custom() for its own verb, else track().
            match (true) {
                $event === 'pages.viewed' => EventAnalytics::viewed($logName, null, $properties),
                $name === 'created' && $subject !== null => EventAnalytics::created($logName, $subject, $properties),
                $subject !== null => EventAnalytics::custom($logName, $name, $subject, $properties),
                default => EventAnalytics::track($event, $properties),
            };

            return self::HOST_BODY;
        });

        $this->postJson(self::HOST_URI)->assertOk()->assertExactJson(self::HOST_BODY);

        $this->assertRow($event, $description, $subject, $causer, $properties);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    #[DataProvider('interactionDefaults')]
    public function test_each_interaction_default_through_the_endpoint(string $event, array $properties, ?string $subjectKind, bool $signedIn, string $description): void
    {
        $causer = $signedIn ? $this->signIn() : null;

        $this->sendEnvelope(['event' => $event, 'properties' => $properties])->assertCreated()->assertExactJson(['status' => 'written']);

        $this->assertRow($event, $description, null, $causer, $properties);
    }

    private function signIn(): User
    {
        $user = User::create();
        $this->actingAs($user);

        return $user;
    }

    /**
     * Asserts the one row holds exactly these values, and nothing was reported.
     *
     * @param  array<string, mixed>  $properties
     */
    private function assertRow(string $event, string $description, ?Model $subject, ?User $causer, array $properties): void
    {
        [$logName, $name] = explode('.', $event);
        $row = (array) $this->row();
        unset($row['id']);

        $this->assertSame([
            'log_name' => $logName,
            'description' => $description,
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'causer_type' => $causer?->getMorphClass(),
            'causer_id' => $causer?->getKey(),
            'properties' => json_encode($properties),
            'created_at' => self::NOW,
            'updated_at' => self::NOW,
            'event' => $name,
            'batch_uuid' => null,
        ], $row);
        Exceptions::assertNothingReported();
    }
}
