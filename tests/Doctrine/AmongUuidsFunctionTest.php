<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Doctrine;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;

final class AmongUuidsFunctionTest extends TestCase
{
    public function testOnlyPlainIdsGoIntoTheArray(): void
    {
        $id = '018d0000-0000-0000-0000-00000000000a';

        self::assertTrue(Uuid::isValid('{' . $id . '}'), 'The other ways to write an id pass isValid()');
        self::assertTrue(Uuid::isValid('urn:uuid:' . $id));
        self::assertSame('{' . $id . ',' . strtoupper($id) . '}', AmongUuidsFunction::listOf([$id, '{' . $id . '}', 'urn:uuid:' . $id, $id . "\n", 'x', '', strtoupper($id)]));
        self::assertSame('{}', AmongUuidsFunction::listOf([]));
    }
}
