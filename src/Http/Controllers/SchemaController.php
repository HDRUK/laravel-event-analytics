<?php

namespace Hdruk\EventAnalytics\Http\Controllers;

/**
 * GET endpoint listing the interaction events' schemas. Not built yet: every request gets a 404.
 */
final class SchemaController
{
    public function __invoke(): never
    {
        abort(404);
    }
}
