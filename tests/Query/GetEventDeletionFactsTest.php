<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetEventDeletionFacts;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetEventDeletionFactsTest extends KernelTestCase
{
    public function testWhatGoesWithAnEvent(): void
    {
        self::bootKernel();
        $facts = self::getContainer()->get(GetEventDeletionFacts::class);

        $played = $facts->of(OfficialResultsFixture::COMPETITION_RESULTS_CUP);
        self::assertGreaterThan(0, $played->rounds);
        self::assertGreaterThan(0, $played->people);
        self::assertTrue($played->hasResults);
        self::assertTrue($played->hasPublishedResults);

        // People and rounds, nothing entered
        $empty = $facts->of(CompetitionFixture::COMPETITION_WJPC_2024);
        self::assertSame(2, $empty->rounds);
        self::assertGreaterThan(0, $empty->people);
        self::assertFalse($empty->hasResults);

        $none = $facts->of(Uuid::uuid7()->toString());
        self::assertSame([0, 0, false], [$none->rounds, $none->people, $none->hasResults]);

        // A list in one statement
        $all = $facts->ofEvents([OfficialResultsFixture::COMPETITION_RESULTS_CUP, CompetitionFixture::COMPETITION_WJPC_2024]);
        self::assertEquals([$played, $empty], [$all[OfficialResultsFixture::COMPETITION_RESULTS_CUP], $all[CompetitionFixture::COMPETITION_WJPC_2024]]);
        self::assertSame([], $facts->ofEvents([]));
    }
}
