<?php

namespace Hdruk\EventAnalytics\Tests\Unit\Config;

use Hdruk\EventAnalytics\Config\ConfigMessages;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ConfigMessagesTest extends TestCase
{
    // ── Failure and regression tests ─────────────────────────────────────────

    public function test_a_message_that_formats_to_nothing_throws(): void
    {
        // Every config problem and notice must say something: an empty one would be listed, and
        // logged, as a blank line.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The message ":more" formats to an empty string.');

        ConfigMessages::format(':more', ['more' => '']);
    }

    public function test_placeholder_text_in_a_replacement_is_not_itself_replaced(): void
    {
        $this->assertSame(
            'key ":event" and event "x"',
            ConfigMessages::format('key ":key" and event ":event"', ['key' => ':event', 'event' => 'x']),
        );
    }

    // ── Happy path ───────────────────────────────────────────────────────────

    public function test_placeholders_are_filled_with_their_text(): void
    {
        $this->assertSame(
            'global.tracking_enabled must be an integer of 1 or more.',
            ConfigMessages::format(':key must be an integer of :minimum or more.', ['key' => 'global.tracking_enabled', 'minimum' => 1]),
        );
    }

    public function test_an_empty_replacement_is_allowed_when_the_message_has_other_text(): void
    {
        $this->assertSame('Invalid config.', ConfigMessages::format('Invalid config:more.', ['more' => '']));
    }
}
