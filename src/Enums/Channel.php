<?php

namespace Hdruk\EventAnalytics\Enums;

/**
 * Who may send an event. Only interaction events are accepted over HTTP or exposed
 * by the schema route and the export command; server code and middleware may track either.
 */
enum Channel: string
{
    case Interaction = 'interaction';
    case Server = 'server';
}
