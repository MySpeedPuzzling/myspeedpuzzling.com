<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use SpeedPuzzling\Web\Exceptions\CannotLendToSelf;
use SpeedPuzzling\Web\Services\LendBorrowParticipantParser;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * parse() is what every personal lend, borrow and pass asks - never the player themselves; parseAnybody() is for a club's
 * loan alone (organization-collections.md O20).
 */
final class LendBorrowParticipantParserTest extends KernelTestCase
{
    public function testOnlyAClubsLoanMayGoToWhoeverRecordsIt(): void
    {
        self::bootKernel();
        $parser = self::getContainer()->get(LendBorrowParticipantParser::class);

        self::assertSame(PlayerFixture::PLAYER_REGULAR, $parser->parse('#PLAYER1', PlayerFixture::PLAYER_WITH_STRIPE)->playerId);
        self::assertSame('Wanda', $parser->parse(' Wanda ', PlayerFixture::PLAYER_WITH_STRIPE)->playerName);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $parser->parseAnybody('#player4')->playerId);

        $this->expectException(CannotLendToSelf::class);
        $parser->parse('#player4', PlayerFixture::PLAYER_WITH_STRIPE);
    }
}
