<?php

namespace Hdruk\EventAnalytics\Contracts;

use Illuminate\Validation\ValidationException;

/**
 * Cleans untrusted input before it is validated. The class named in `http.sanitiser` replaces the
 * default sanitiser; it can't be switched off.
 */
interface SanitisesInput
{
    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     *
     * @throws ValidationException on the offending key
     */
    public function sanitise(array $input): array;
}
