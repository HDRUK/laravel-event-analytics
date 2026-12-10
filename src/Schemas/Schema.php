<?php

namespace Hdruk\EventAnalytics\Schemas;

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
     * Validates the properties with Laravel's validator, keeping only the validated keys: keys
     * without a rule are dropped. Then checks their size, measured as stored (JSON-encoded), so
     * dropped keys never count.
     *
     * @param  array<array-key, mixed>  $properties
     * @param  positive-int  $maxBytes  the event's max_properties_bytes, else the global value
     * @return array<array-key, mixed> the validated properties
     *
     * @throws ValidationException on the invalid property, or on `properties` when too large
     */
    final public function validate(array $properties, int $maxBytes): array
    {
        $validated = Validator::make($properties, $this->rules(), $this->messages())->validated();

        if (strlen(json_encode($validated, JSON_THROW_ON_ERROR)) > $maxBytes) {
            throw ValidationException::withMessages(['properties' => strtr(self::TOO_LARGE, [':max' => $maxBytes])]);
        }

        return $validated;
    }
}
