<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Security;

use Hdruk\EventAnalytics\Contracts\SanitisesInput;
use Illuminate\Validation\ValidationException;

/**
 * A product's stricter sanitiser: it rejects every request, so a test can tell it ran.
 */
final class RejectingSanitiser implements SanitisesInput
{
    public const MESSAGE = 'Rejected by the product sanitiser.';

    public function sanitise(array $input): array
    {
        throw ValidationException::withMessages(['input' => self::MESSAGE]);
    }
}
