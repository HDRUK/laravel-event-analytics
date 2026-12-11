<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Config\ConfigValidator;

/** Counts full validations, to prove when the whole config is (and isn't) validated. */
final class CountingConfigValidator extends ConfigValidator
{
    public int $fullValidations = 0;

    public function problems(?array $config): array
    {
        $this->fullValidations++;

        return parent::problems($config);
    }
}
