<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures\Config;

/** Counts CountingSubject::modelClass() calls (an enum can't hold state of its own). */
final class ModelClassCalls
{
    public static int $count = 0;
}
