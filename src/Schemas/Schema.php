<?php

namespace Hdruk\EventAnalytics\Schemas;

use Hdruk\EventAnalytics\Tracking\TrackingContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The shape of an event's `properties`. One schema can serve many events.
 */
abstract class Schema
{
    public const TOO_LARGE = 'The properties must be :max bytes or less when encoded as JSON.';

    /**
     * Laravel validation rules, keyed by property path (relative to `properties`).
     *
     * Building the rules must have no side effects and run no database queries, because this
     * method runs during config validation. Rules that query when they validate, such as
     * `exists:`, are fine on a `server` schema.
     *
     * @return array<non-empty-string, string|object|list<string|object>>
     */
    abstract public function rules(): array;

    /**
     * Custom validation messages (optional).
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * For middleware: the properties of a request to a tracked route, from request data, response
     * data or both. Runs after the response has been sent, and only while tracking and the event
     * are switched on and the response was successful. Everything returned is sanitised, then
     * validated against rules(), and keys without a rule are dropped: never return a whole body
     * or `$request->all()`, and use the hardened rule classes for strings from the request.
     *
     * @return array<array-key, mixed>
     */
    public function fromHttp(TrackingContext $ctx): array
    {
        return [];
    }

    /**
     * For middleware: the subject of a request to a tracked route, such as a route-bound model,
     * or null for none.
     */
    public function subjectFromHttp(TrackingContext $ctx): ?Model
    {
        return null;
    }

    /**
     * Validates the properties with Laravel's validator, keeping only the validated keys: keys
     * without a rule are dropped. Then normalises them for storage (PropertyNormaliser: each
     * integer and boolean value as that type, empty text left out), and checks their size, measured as
     * stored (JSON-encoded), so dropped keys never count.
     *
     * @param  array<array-key, mixed>  $properties
     * @param  positive-int  $maxBytes  the event's max_properties_bytes, else the global value
     * @return array<array-key, mixed> the validated properties, normalised for storage
     *
     * @throws ValidationException on the invalid property, or on `properties` when too large
     */
    final public function validate(array $properties, int $maxBytes): array
    {
        $rules = $this->rules();
        $validate = fn (array $values): array => Validator::make($values, $rules, $this->messages())->validated();

        // Stored values are normalised after validation, which runs again if that changed
        // anything: see PropertyNormaliser for why. Without it: $validated = $validate($properties).
        $validated = PropertyNormaliser::normalise($validate($properties), $rules, $validate);

        if (strlen(json_encode($validated, JSON_THROW_ON_ERROR)) > $maxBytes) {
            throw ValidationException::withMessages(['properties' => strtr(self::TOO_LARGE, [':max' => $maxBytes])]);
        }

        return $validated;
    }
}
