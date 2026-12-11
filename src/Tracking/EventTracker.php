<?php

namespace Hdruk\EventAnalytics\Tracking;

/**
 * The tracking engine: the service, the HTTP controller and both middleware track
 * through it, and it is the only caller of ActivityWriter. Bound as a singleton and exposed
 * through the EventAnalytics facade.
 */
final class EventTracker {}
