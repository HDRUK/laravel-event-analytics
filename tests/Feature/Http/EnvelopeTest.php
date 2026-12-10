<?php

namespace Hdruk\EventAnalytics\Tests\Feature\Http;

use Hdruk\EventAnalytics\Enums\Channel;
use Hdruk\EventAnalytics\Schemas\EmptySchema;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use Hdruk\EventAnalytics\Tests\Fixtures\TrackingSubject;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The envelope's rules: `event`, `subject` (type and ID) and `properties`. A disabled, unknown
 * or server event all get the same 422, so callers can't tell them apart.
 */
final class EnvelopeTest extends EndpointTestCase
{
    /** The one message for an event that can't be sent over HTTP, whatever the reason. */
    private const NO_SUCH_EVENT = ['event' => ['The selected event is invalid.']];

    /** An interaction event with an empty schema, for sending no properties. */
    private const BARE_EVENT = 'buttons.pressed';

    // ── Failure and regression tests ─────────────────────────────────────────

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, array<string, mixed>>}>
     */
    public static function eventsNotSendable(): iterable
    {
        yield 'an unknown event' => ['clicks.no_such_event', [], []];
        yield 'an event disabled in the config' => ['clicks.clicked_internal_link', [], []];
        yield 'an event disabled by an override' => [self::EVENT, [], [self::EVENT => ['enabled' => false]]];
        yield 'a server event' => ['users.created', [], []];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, array<string, mixed>>  $eventChanges
     */
    #[DataProvider('eventsNotSendable')]
    public function test_an_unknown_disabled_or_server_event_gets_the_same_422(string $event, array $changes, array $eventChanges): void
    {
        $this->publishWith($changes, $eventChanges);

        $this->assertRejected($this->sendEnvelope(['event' => $event, 'properties' => self::PROPERTIES]), self::NO_SUCH_EVENT);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, list<string>>}>
     */
    public static function invalidEvents(): iterable
    {
        yield 'missing' => ['{"properties":{}}', ['event' => ['The event field is required.']]];
        yield 'not a string' => ['{"event":7}', ['event' => ['The event field must be a string.']]];
        yield 'an empty list as the body' => ['[]', ['event' => ['The event field is required.']]];
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    #[DataProvider('invalidEvents')]
    public function test_a_missing_or_non_string_event_gets_422(string $body, array $errors): void
    {
        $this->assertRejected($this->send($body), $errors);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function notObjects(): iterable
    {
        // An empty list is read as an empty object: JSON's [] and {} both decode to [].
        yield 'a list' => ['["/datasets"]'];
        yield 'a string' => ['"/datasets"'];
        yield 'an empty string' => ['""'];
        yield 'a number' => ['1'];
        yield 'a boolean' => ['true'];
        yield 'null' => ['null'];
    }

    #[DataProvider('notObjects')]
    public function test_properties_that_are_not_an_object_get_422(string $properties): void
    {
        $this->assertRejected(
            $this->send('{"event":"'.self::EVENT.'","properties":'.$properties.'}'),
            ['properties' => ['The properties field must be an object.']],
        );
    }

    #[DataProvider('notObjects')]
    public function test_a_subject_that_is_not_an_object_gets_422(string $subject): void
    {
        $this->withSubjectEvent();

        $this->assertRejected(
            $this->send('{"event":"'.self::SUBJECT_EVENT.'","subject":'.$subject.',"properties":{"source_path":"/collections/1"}}'),
            ['subject' => ['The subject field must be an object.']],
        );
    }

    public function test_an_empty_list_as_the_subject_is_an_empty_object_so_it_needs_a_type_and_id(): void
    {
        $this->withSubjectEvent();

        $this->assertRejected(
            $this->send('{"event":"'.self::SUBJECT_EVENT.'","subject":[],"properties":{"source_path":"/collections/1"}}'),
            ['subject.type' => ['The subject.type field is required.'], 'subject.id' => ['The subject.id field is required.']],
        );
    }

    public function test_a_subject_with_any_other_key_gets_422(): void
    {
        $this->withSubjectEvent();

        $this->assertRejected(
            $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'subject' => ['type' => 'dataset', 'id' => 1, 'model' => 'x'], 'properties' => self::SUBJECT_PROPERTIES]),
            ['subject' => ['The subject field may only hold type and id.']],
        );
    }

    /**
     * Subject types the request may not name.
     *
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function typesNotAllowed(): iterable
    {
        yield 'no subjects enum is configured' => ['dataset', ['subjects' => null], ['subject_types' => []]];
        yield 'not a case of the subjects enum' => ['enquiry', [], []];
        yield 'a case the event does not list' => ['user', [], []];
        yield 'an event listing no subject types' => ['dataset', [], ['subject_types' => []]];
        yield 'a case name rather than its value' => ['Dataset', [], []];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $eventChanges
     */
    #[DataProvider('typesNotAllowed')]
    public function test_a_subject_type_the_event_does_not_allow_gets_422(string $type, array $changes, array $eventChanges): void
    {
        $this->withSubjectEvent($changes, $eventChanges);

        $this->assertRejected(
            $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'subject' => ['type' => $type, 'id' => Dataset::create()->getKey()], 'properties' => self::SUBJECT_PROPERTIES]),
            ['subject.type' => ['The selected subject.type is invalid.']],
        );
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function invalidIds(): iterable
    {
        yield 'a string of 65 characters' => [str_repeat('a', 65)];
        yield 'a decimal' => [1.5];
        yield 'true' => [true];
        yield 'a list' => [[1]];
    }

    #[DataProvider('invalidIds')]
    public function test_a_subject_id_that_is_not_an_integer_or_short_string_gets_422(mixed $id): void
    {
        $this->withSubjectEvent();

        $this->assertRejected(
            $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'subject' => ['type' => 'dataset', 'id' => $id], 'properties' => self::SUBJECT_PROPERTIES]),
            ['subject.id' => ['The subject.id field must be an integer, or a string of at most 64 characters.']],
        );
    }

    public function test_a_subject_type_that_is_not_a_string_gets_only_that_error(): void
    {
        $this->withSubjectEvent();

        $this->assertRejected(
            $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'subject' => ['type' => 7, 'id' => 1], 'properties' => self::SUBJECT_PROPERTIES]),
            ['subject.type' => ['The subject.type field must be a string.']],
        );
    }

    public function test_a_subject_without_a_type_or_id_gets_422(): void
    {
        $this->withSubjectEvent();

        $this->assertRejected(
            $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'subject' => ['type' => 'dataset'], 'properties' => self::SUBJECT_PROPERTIES]),
            ['subject.id' => ['The subject.id field is required.']],
        );
        $this->assertRejected(
            $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'subject' => ['id' => 1], 'properties' => self::SUBJECT_PROPERTIES]),
            ['subject.type' => ['The subject.type field is required.']],
        );
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    /**
     * @return iterable<string, array{0: int|string}>
     */
    public static function validIds(): iterable
    {
        yield 'an integer' => [1];
        yield 'a numeric string' => ['1'];
    }

    #[DataProvider('validIds')]
    public function test_a_subject_is_resolved_by_its_route_key_from_an_integer_or_string_id(int|string $id): void
    {
        $this->withSubjectEvent();
        $dataset = Dataset::create();

        $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'subject' => ['type' => TrackingSubject::Dataset->value, 'id' => $id], 'properties' => self::SUBJECT_PROPERTIES])
            ->assertCreated();

        $this->assertSame([Dataset::class, $dataset->getKey()], [$this->row()->subject_type, $this->row()->subject_id]);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function longestIds(): iterable
    {
        yield '64 ASCII characters' => [str_repeat('a', 64)];
        yield '64 two-byte characters' => [str_repeat('é', 64)];
    }

    #[DataProvider('longestIds')]
    public function test_a_64_character_string_id_passes_the_envelope(string $id): void
    {
        $this->withSubjectEvent();

        // No dataset has that key: the envelope accepts it, and the lookup then finds nothing.
        $this->sendEnvelope(['event' => self::SUBJECT_EVENT, 'subject' => ['type' => 'dataset', 'id' => $id], 'properties' => self::SUBJECT_PROPERTIES])
            ->assertNotFound();
    }

    public function test_missing_properties_default_to_an_empty_object(): void
    {
        $this->publishWith([], [self::BARE_EVENT => ['schema' => EmptySchema::class, 'channel' => Channel::Interaction]]);

        $this->sendEnvelope(['event' => self::BARE_EVENT])->assertCreated();
        $this->send('{"event":"'.self::BARE_EVENT.'","properties":{}}')->assertCreated();
        // An empty list is read as an empty object.
        $this->send('{"event":"'.self::BARE_EVENT.'","properties":[]}')->assertCreated();

        $this->assertSame(['[]', '[]', '[]'], array_column($this->rows(), 'properties'));
    }
}
