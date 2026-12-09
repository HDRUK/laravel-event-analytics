<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\SanitisesInput;

final class CustomSanitiser implements SanitisesInput
{
    public function sanitise(array $input): array
    {
        return $input;
    }
}
