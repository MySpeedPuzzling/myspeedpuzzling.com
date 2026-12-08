<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetYearRecapCommunityFacts;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The community's "Puzzled" year: its people are players that exist - a team snapshot keeping the id of a deleted
 * account never becomes a person of the totals, the distributions or the warm-up list. 2023: no fixture results.
 */
final class GetYearRecapCommunityFactsTest extends KernelTestCase
{
    private const int YEAR = 2023;

    public function testAStaleMemberIdIsNobody(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $query = self::getContainer()->get(GetYearRecapCommunityFacts::class);

        $tracker = YearRecapSeeding::player($database, 'recapcommunity');
        $gone = Uuid::uuid7()->toString();

        for ($day = 1; $day <= 6; $day++) {
            YearRecapSeeding::result($database, $tracker, PuzzleFixture::PUZZLE_500_01, sprintf('2023-02-%02d 10:00:00', $day), team: [$gone]);
        }

        $facts = $query->forYear(self::YEAR);

        self::assertSame(1, YearRecapSeeding::at($facts, 'totals', 'puzzlers'));
        self::assertSame(6, YearRecapSeeding::at($facts, 'totals', 'solves'));
        self::assertSame(1, YearRecapSeeding::at($facts, 'habits', 'perfectionist', 'n'));
        self::assertSame(1, YearRecapSeeding::at($facts, 'solveCounts', 'n'));
        self::assertSame([$tracker], $query->playerIdsWithSolves(self::YEAR));
    }
}
