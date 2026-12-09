<?php

namespace Hdruk\EventAnalytics\Tests\Unit;

use Hdruk\EventAnalytics\Enums\Channel;
use PHPUnit\Framework\TestCase;

final class ChannelTest extends TestCase
{
    public function test_the_backing_values_are_exactly_the_documented_channels(): void
    {
        // Products may build a channel from env with Channel::from(), so the backing values are
        // public: changing, adding or removing one changes the public API.
        $this->assertSame(
            ['Interaction' => 'interaction', 'Server' => 'server'],
            array_column(array_map(
                fn (Channel $channel) => ['name' => $channel->name, 'value' => $channel->value],
                Channel::cases(),
            ), 'value', 'name'),
        );
    }
}
