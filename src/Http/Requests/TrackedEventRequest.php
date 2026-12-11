<?php

namespace Hdruk\EventAnalytics\Http\Requests;

use BackedEnum;
use Closure;
use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Registry\EventDefinition;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

/**
 * The envelope of `POST tracked_events`: `event`, an optional `subject` and optional
 * `properties`, and nothing else. A plain class rather than a FormRequest, because Laravel
 * resolves a FormRequest before the controller runs, and it would parse the body before the size
 * cap, decoding and sanitising.
 *
 * `event` must be an event the controller found sendable: an unknown, disabled or server event
 * fails the same rule with the same message, so callers can't tell them apart. The properties'
 * contents are validated later, by the tracker, after the auth checks.
 */
final class TrackedEventRequest
{
    /** The envelope keys whose value must be a JSON object. */
    private const OBJECT_KEYS = ['subject', 'properties'];

    /** The top-level keys an envelope may hold. */
    public const KEYS = ['event', ...self::OBJECT_KEYS];

    /** The keys a subject may hold. */
    private const SUBJECT_KEYS = ['type', 'id'];

    private const MAX_ID_LENGTH = 64;

    /**
     * The message an event that can't be sent gets, also used when one is switched off while
     * the request runs.
     */
    public static function noSuchEvent(): ValidationException
    {
        return ValidationException::withMessages(['event' => [__('validation.in', ['attribute' => 'event'])]]);
    }

    /**
     * Whether a decoded JSON value was an object. JSON's `{}` and `[]` both decode to an empty
     * array, so an empty list is read as an empty object; a non-empty list is not one.
     */
    public static function isJsonObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }

    /**
     * @param  array<array-key, mixed>  $input  the decoded, sanitised body
     * @param  EventDefinition|null  $definition  the sent event if it may be sent over HTTP, else null
     * @return array{definition: EventDefinition, subject: array{type: TrackableSubject&BackedEnum, id: int|string}|null, properties: array<array-key, mixed>}
     *
     * @throws ValidationException
     */
    public function validate(array $input, ?EventDefinition $definition): array
    {
        $subjectTypes = $definition === null ? [] : $definition->subjectTypes;
        $subject = $input['subject'] ?? null;

        $validator = app(ValidationFactory::class)->make($input, [
            'event' => ['bail', 'required', 'string', Rule::in($definition === null ? [] : [$definition->key])],
            ...(self::isJsonObject($subject) ? $this->subjectRules($subjectTypes) : []),
        ]);
        $validator->after(function (Validator $validator) use ($input): void {
            $errors = $validator->errors();

            foreach (array_diff(array_keys($input), self::KEYS) as $key) {
                $errors->add("$key", "The $key field is not allowed.");
            }

            foreach (self::OBJECT_KEYS as $key) {
                if (array_key_exists($key, $input) && ! self::isJsonObject($input[$key])) {
                    $errors->add($key, "The $key field must be an object.");
                }
            }
        });

        // A null definition always fails the event rule; checking it too narrows its type.
        if ($validator->fails() || $definition === null) {
            throw new ValidationException($validator);
        }

        $case = is_array($subject) ? Arr::first($subjectTypes, fn (BackedEnum $case): bool => $case->value === $subject['type']) : null;

        return [
            'definition' => $definition,
            'subject' => $case === null ? null : ['type' => $case, 'id' => $subject['id']],
            'properties' => is_array($input['properties'] ?? null) ? $input['properties'] : [],
        ];
    }

    /**
     * The rules for a subject object: only `type`, one of the event's subject types, and `id`,
     * an integer or a short string.
     *
     * @param  list<TrackableSubject&BackedEnum>  $subjectTypes
     * @return array<string, list<mixed>>
     */
    private function subjectRules(array $subjectTypes): array
    {
        return [
            'subject' => [function (string $attribute, mixed $value, Closure $fail): void {
                if (is_array($value) && array_diff(array_keys($value), self::SUBJECT_KEYS) !== []) {
                    $fail('The subject field may only hold type and id.');
                }
            }],
            'subject.type' => ['bail', 'required', 'string', Rule::in($subjectTypes)],
            'subject.id' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                $valid = is_int($value) || (is_string($value) && mb_strlen($value) <= self::MAX_ID_LENGTH);
                if (! $valid) {
                    $fail('The :attribute field must be an integer, or a string of at most '.self::MAX_ID_LENGTH.' characters.');
                }
            }],
        ];
    }
}
