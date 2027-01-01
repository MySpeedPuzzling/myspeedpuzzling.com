<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\ParticipantNames;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\ParticipantNames\PersonalExternalId;

final class PersonalExternalIdTest extends TestCase
{
    #[TestWith(['zelda-quixotine-cz', true])]
    #[TestWith(['quixotine-z', true])]
    #[TestWith(['ZeldaQuixotine7', true])]
    #[TestWith(['Zélda_2', true])]
    #[TestWith(['somebody@example.com', true])]
    #[TestWith(['A17', false])]
    #[TestWith(['1042', false])]
    #[TestWith(['ticket-z-9', false])]
    public function testWhetherAnIdSaysWhoItIs(string $externalId, bool $expected): void
    {
        self::assertSame($expected, PersonalExternalId::saysWhoItIs($externalId, 'Zelda Quixotine'));
    }

    #[TestWith(['li-wu', 'Li Wu', true])]
    #[TestWith(['cl17', 'Li Wu', false])]
    #[TestWith(['林', '林', true])]
    #[TestWith(['A17', '林', false])]
    public function testShortNames(string $externalId, string $name, bool $expected): void
    {
        self::assertSame($expected, PersonalExternalId::saysWhoItIs($externalId, $name));
    }
}
