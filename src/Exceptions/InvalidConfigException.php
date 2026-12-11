<?php

namespace Hdruk\EventAnalytics\Exceptions;

use RuntimeException;

/**
 * Every setup error: an unpublished config, or a published config that breaks a rule. Its message
 * names the problem and never includes a config value.
 */
final class InvalidConfigException extends RuntimeException {}
