<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

use Hdruk\EventAnalytics\Contracts\TrackableSubject;
use Hdruk\EventAnalytics\Tests\Fixtures\Dataset;
use LogicException;

/** A subjects enum with one valid case and one case for each way modelClass() can be wrong. */
enum InvalidCaseSubject: string implements TrackableSubject
{
    case Valid = 'valid';
    case Throws = 'throws';
    case Missing = 'missing';
    case NotAModel = 'not_a_model';

    public function modelClass(): string
    {
        return match ($this) {
            self::Valid => Dataset::class,
            self::Throws => throw new LogicException('modelClass() failed.'),
            self::Missing => 'Hdruk\EventAnalytics\Tests\Fixtures\NoSuchModel',
            self::NotAModel => NotAContract::class,
        };
    }
}
