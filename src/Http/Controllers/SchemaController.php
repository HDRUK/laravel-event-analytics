<?php

namespace Hdruk\EventAnalytics\Http\Controllers;

/**
 * GET endpoint listing the interaction events' schemas. Not built yet: every request gets a 404.
 */
final class SchemaController
{
    /**
     * Lists the interaction events that may be sent, with their exported schemas.
     */
    public function exportedSchemas(): never
    {
        abort(404);
    }
}
