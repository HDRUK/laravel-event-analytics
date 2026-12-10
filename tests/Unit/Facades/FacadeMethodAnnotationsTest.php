<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Facades;

use Hdruk\EventAnalytics\Facades\EventAnalytics;
use Hdruk\EventAnalytics\Tracking\EventTracker;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

/**
 * The facade's `@method` annotations give IDEs and Larastan the tracker's methods. They are
 * written by hand, so this test checks they name the same methods, with the same parameters in
 * the same order, as EventTracker's public methods. Types and defaults are copied from the
 * tracker by hand.
 */
final class FacadeMethodAnnotationsTest extends TestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_the_annotations_name_the_trackers_public_methods_and_parameters_in_order(): void
    {
        $this->assertSame(self::trackerMethods(), self::annotatedMethods());
    }

    /**
     * Each `@method` line's method name and its parameter names, in order.
     *
     * @return array<string, list<string>>
     */
    private static function annotatedMethods(): array
    {
        preg_match_all('/@method static \S+ (\w+)\((.*)\)$/m', (string) (new ReflectionClass(EventAnalytics::class))->getDocComment(), $lines, PREG_SET_ORDER);

        $methods = [];
        foreach ($lines as [, $name, $parameters]) {
            preg_match_all('/\$(\w+)/', $parameters, $names);
            $methods[$name] = $names[1];
        }

        return $methods;
    }

    /**
     * EventTracker's public methods, except those marked `@internal`, and their parameter
     * names, in order.
     *
     * @return array<string, list<string>>
     */
    private static function trackerMethods(): array
    {
        $methods = [];
        foreach ((new ReflectionClass(EventTracker::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            // Internal methods are public only for the package's own classes, not for the facade.
            if ($method->isConstructor() || str_contains((string) $method->getDocComment(), '@internal')) {
                continue;
            }

            $methods[$method->getName()] = array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $method->getParameters());
        }

        return $methods;
    }
}
