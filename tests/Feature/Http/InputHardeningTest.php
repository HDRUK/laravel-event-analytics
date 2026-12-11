<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Http;

use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Security\DefaultInputSanitiser;
use Hdruk\EventAnalytics\Tests\Fixtures\Auth\ThrowingUserResolver;
use Hdruk\EventAnalytics\Tests\Fixtures\Schemas\CommentSchema;
use Hdruk\EventAnalytics\Tests\Fixtures\Security\RejectingSanitiser;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Untrusted input: the body cap before parsing, JSON decoding with a depth limit, the sanitiser,
 * the envelope's allowed keys and the hardened rules in the default schemas.
 */
final class InputHardeningTest extends EndpointTestCase
{
    /** The body cap the size tests publish. */
    private const MAX_BODY_BYTES = 100;

    /** A default event with a list property, off in the stub. */
    private const LIST_EVENT = 'searches.filtered';

    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_a_content_length_over_the_cap_gets_413_before_the_body_is_read(): void
    {
        $this->publishWith(['http.max_body_bytes' => self::MAX_BODY_BYTES]);

        $this->send('{}', server: ['CONTENT_LENGTH' => (string) (self::MAX_BODY_BYTES + 1)])->assertStatus(413);
    }

    public function test_a_body_over_the_cap_gets_413_whatever_its_content_length_says(): void
    {
        $this->publishWith(['http.max_body_bytes' => self::MAX_BODY_BYTES]);

        $this->send(str_repeat(' ', self::MAX_BODY_BYTES + 1), server: ['CONTENT_LENGTH' => '2'])->assertStatus(413);
    }

    public function test_the_cap_runs_before_the_user_is_resolved(): void
    {
        // The resolver would throw (a reported 404); an oversize body never gets that far.
        $this->publishWith(['http.max_body_bytes' => self::MAX_BODY_BYTES, 'http.user_resolver' => ThrowingUserResolver::class]);

        $this->send(str_repeat(' ', self::MAX_BODY_BYTES + 1))->assertStatus(413);
        Exceptions::assertNothingReported();
    }

    public function test_malformed_json_gets_422_and_a_debug_log_entry_without_the_body(): void
    {
        $this->assertRejected($this->send('{"event": SENTINEL'), ['body' => ['The request body must be valid JSON.']]);
        $this->assertSame(
            [['level' => 'debug', 'message' => 'Rejected a tracked event: the request body must be valid JSON.']],
            $this->logged,
        );
    }

    public function test_json_one_level_deeper_than_the_limit_gets_422(): void
    {
        $this->assertRejected($this->send($this->nestedTo(9)), ['body' => ['The request body must be nested at most 8 levels deep.']]);
        $this->assertSame('debug', $this->logged[0]['level']);
    }

    public function test_invalid_utf8_gets_422_and_is_never_repaired(): void
    {
        $this->assertRejected($this->send('{"event": "pages.viewed", "properties": {"path": "/data'."\xC3\x28".'"}}'), ['body' => ['The request body must be valid UTF-8.']]);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function notObjects(): iterable
    {
        // An empty list is read as an empty object (see EnvelopeTest).
        yield 'a list' => ['["pages.viewed"]'];
        yield 'a string' => ['"pages.viewed"'];
        yield 'a number' => ['1'];
        yield 'null' => ['null'];
    }

    #[DataProvider('notObjects')]
    public function test_a_body_that_is_not_a_json_object_gets_422(string $body): void
    {
        $this->assertRejected($this->send($body), ['body' => ['The request body must be a JSON object.']]);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function serverOwnedKeys(): iterable
    {
        foreach (['description', 'causer_id', 'log_name', 'created_at'] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('serverOwnedKeys')]
    public function test_any_other_top_level_key_gets_422_and_nothing_is_stored(string $key): void
    {
        $this->assertRejected(
            $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES, $key => 'x']),
            [$key => ["The $key field is not allowed."]],
        );
    }

    /**
     * Values each default schema's hardened rules reject.
     *
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function hostileValues(): iterable
    {
        $referral = ['destination' => 'gateway', 'source_path' => '/about'];

        yield 'a javascript: URL' => ['clicks.clicked_referral_link', [...$referral, 'destination_url' => 'javascript:alert(1)'], 'properties.destination_url'];
        yield 'a data: URL' => ['clicks.clicked_referral_link', [...$referral, 'destination_url' => 'data:text/html,x'], 'properties.destination_url'];
        yield 'a URL with userinfo' => ['clicks.clicked_referral_link', [...$referral, 'destination_url' => 'https://user:pass@example.org/x'], 'properties.destination_url'];
        yield 'a //host path' => ['pages.viewed', ['path' => '//evil.example.org'], 'properties.path'];
        yield 'a path with a query' => ['pages.viewed', ['path' => '/datasets?email=x'], 'properties.path'];
        yield 'a path with a fragment' => ['pages.viewed', ['path' => '/datasets#top'], 'properties.path'];
        yield '<script> in an identifier' => ['forms.submitted', ['form' => '<script>'], 'properties.form'];
        yield 'formula-leading free text' => ['feedback.commented', ['comment' => '=HYPERLINK("x")'], 'properties.comment'];
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    #[DataProvider('hostileValues')]
    public function test_hostile_values_get_422_on_their_property(string $event, array $properties, string $errorKey): void
    {
        $this->publishWithComments();

        $response = $this->sendEnvelope(['event' => $event, 'properties' => $properties]);

        $response->assertUnprocessable()->assertJsonValidationErrorFor($errorKey);
        $this->assertSame([], $this->rows());
    }

    public function test_properties_over_the_size_limit_get_422_on_properties(): void
    {
        $this->publishWith(['max_properties_bytes' => 20]);

        $this->sendEnvelope(['event' => self::EVENT, 'properties' => ['path' => '/'.str_repeat('a', 30)]])
            ->assertUnprocessable()->assertJsonValidationErrorFor('properties');
        $this->assertSame([], $this->rows());
    }

    public function test_an_object_sent_for_a_list_property_gets_422_on_that_property(): void
    {
        $this->publishWith(eventChanges: [self::LIST_EVENT => ['enabled' => true]]);

        $response = $this->sendEnvelope(['event' => self::LIST_EVENT, 'properties' => ['filter_keys' => ['type' => 'dataset']]]);

        $response->assertUnprocessable()->assertJsonValidationErrorFor('properties.filter_keys');
        $this->assertSame([], $this->rows());
    }

    public function test_a_key_inside_properties_with_a_bidi_character_gets_422(): void
    {
        $this->publishWith(eventChanges: [self::LIST_EVENT => ['enabled' => true]]);

        $response = $this->sendEnvelope(['event' => self::LIST_EVENT, 'properties' => ['filter_keys' => ["type\u{202E}" => 'dataset']]]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['properties.filter_keys' => DefaultInputSanitiser::INVALID_KEY]);
        $this->assertSame([], $this->rows());
    }

    public function test_keys_outside_the_envelope_are_left_unsanitised_for_the_envelope_to_reject(): void
    {
        // The sanitiser would reject this key as one cleaning changes; the envelope names it.
        $key = "extra\u{202E}";

        $this->assertRejected(
            $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES, $key => 'x']),
            [$key => ["The $key field is not allowed."]],
        );
    }

    public function test_a_multipart_request_with_a_file_gets_422_and_nothing_is_stored(): void
    {
        // Only the raw body is read: form fields and files never become the envelope.
        $response = $this->call(
            'POST',
            self::URI,
            ['event' => self::EVENT, 'properties' => self::PROPERTIES],
            [],
            ['file' => UploadedFile::fake()->create('notes.txt')],
            ['CONTENT_TYPE' => 'multipart/form-data', 'HTTP_ACCEPT' => 'application/json'],
        );

        $this->assertRejected($response, ['body' => ['The request body must be valid JSON.']]);
    }

    public function test_query_string_parameters_never_reach_the_envelope(): void
    {
        $this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES], self::URI.'?path=/elsewhere&causer_id=1')
            ->assertCreated();

        $row = $this->row();
        $this->assertSame(self::PROPERTIES, json_decode($row->properties, true));
        $this->assertNull($row->causer_id);
    }

    public function test_a_product_sanitiser_replaces_the_default(): void
    {
        $this->publishWith(['http.sanitiser' => RejectingSanitiser::class]);

        $this->assertRejected($this->sendEnvelope(['event' => self::EVENT, 'properties' => self::PROPERTIES]), ['input' => [RejectingSanitiser::MESSAGE]]);
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_a_body_exactly_at_the_cap_is_accepted(): void
    {
        $body = json_encode(['event' => self::EVENT, 'properties' => self::PROPERTIES], JSON_THROW_ON_ERROR);
        $this->publishWith(['http.max_body_bytes' => strlen($body)]);

        $this->send($body, server: ['CONTENT_LENGTH' => (string) strlen($body)])->assertCreated();
    }

    public function test_json_exactly_at_the_depth_limit_is_accepted(): void
    {
        $this->send($this->nestedTo(8))->assertCreated();
    }

    public function test_control_bidi_and_invisible_characters_are_removed_before_validation(): void
    {
        $this->sendEnvelope(['event' => " pages.viewed\u{200B}", 'properties' => ['path' => "/data\u{0000}sets\u{202E}\t"]])->assertCreated();

        $this->assertSame(['path' => '/datasets'], json_decode($this->row()->properties, true));
    }

    /**
     * A valid pages.viewed envelope nested to this many levels, the envelope being the first: the
     * innermost levels are an extra property, which the schema then drops.
     */
    private function nestedTo(int $levels): string
    {
        $extra = str_repeat('{"n":', $levels - 3).'{}'.str_repeat('}', $levels - 3);

        return '{"event":"pages.viewed","properties":{"path":"/datasets","n":'.$extra.'}}';
    }

    /**
     * The stub with forms.submitted switched on (it ships off), and an event taking free text.
     */
    private function publishWithComments(): void
    {
        $this->publishWith([], [
            'forms.submitted' => ['enabled' => true],
            'feedback.commented' => ['schema' => CommentSchema::class, 'channel' => Channel::Interaction],
        ]);
    }
}
