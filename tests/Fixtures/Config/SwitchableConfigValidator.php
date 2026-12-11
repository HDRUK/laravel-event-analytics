<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Config\ConfigValidator;
use Hdruk\EventAnalytics\Exceptions\InvalidConfigException;

/**
 * A validator whose result a test can switch to failing, standing for any change to the
 * validator's kept result. Proves the registry asks the validator on every call rather than
 * remembering validity itself.
 */
final class SwitchableConfigValidator extends ConfigValidator
{
    public const MESSAGE = 'Switched to failing.';

    public bool $failing = false;

    public function ensureValid(): void
    {
        if ($this->failing) {
            throw new InvalidConfigException(self::MESSAGE);
        }

        parent::ensureValid();
    }
}
