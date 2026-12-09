<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use LogicException;

/**
 * Throws while validating, as a project class that fails to autoload would, to prove an error
 * during validation is never mistaken for a passing config.
 */
final class ThrowingConfigValidator extends ConfigValidator
{
    public const MESSAGE = 'Validation broke part-way through.';

    public function problems(?array $config): array
    {
        throw new LogicException(self::MESSAGE);
    }
}
