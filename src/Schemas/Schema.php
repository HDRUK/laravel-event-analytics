<?php

namespace Hdruk\EventAnalytics\Schemas;

/**
 * The shape of an event's `properties`. One schema can serve many events.
 */
abstract class Schema
{
    /**
     * Laravel validation rules, keyed by property path (relative to `properties`).
     *
     * Building the rules must have no side effects and run no database queries, because this
     * method runs during config validation. Rules that query when they validate, such as
     * `exists:`, are fine on a `server` schema.
     *
     * @return array<string, mixed>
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
}
