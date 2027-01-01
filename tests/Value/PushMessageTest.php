<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushMessage;

final class PushMessageTest extends TestCase
{
    /**
     * A push waits in the queue as a serialized object, and a deploy can come in between: the new code reads what the old one wrote
     */
    public function testOneFromBeforeItsOwnTabStillGoesOut(): void
    {
        $written = serialize(new PushMessage(PushCategory::Together, 'Puzzling together', 'Hello', '/en/players', 'thread'));
        $old = str_replace([':6:{', 's:6:"ownTab";N;'], [':5:{', ''], $written);
        self::assertNotSame($written, $old);
        $message = unserialize($old);
        self::assertInstanceOf(PushMessage::class, $message);

        foreach ([$message, $message->withOpenMarker('1')] as $one) {
            self::assertSame(PushCategory::Together->tab(), $one->tab());
        }
    }

    public function testTheOwnTabGoesAlongWithTheMark(): void
    {
        $message = new PushMessage(PushCategory::Together, 'Puzzling together', 'Hello', '/en/stopwatch/1', 'thread', ownTab: 'add');

        self::assertSame('add', $message->withOpenMarker('1')->tab());
    }
}
