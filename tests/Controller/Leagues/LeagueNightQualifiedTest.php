<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetParticipantsSheetState;
use SpeedPuzzling\Web\Query\GetRoundResultsOverview;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\DeclaredAdvancementStep;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture as F;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Nobody advances from a night of a league: the sheet's and the desk's round state say `leagueNight` and both leave the
 * "Qualified" column out while nobody is marked (round_common.js qualifiedShown(), results_desk_controller.js).
 */
final class LeagueNightQualifiedTest extends KernelTestCase
{
    public function testOnlyANightOfALeagueSaysSoAndOneAnAdvancementStepStartsFromDoesNot(): void
    {
        $container = self::getContainer();
        $night = F::round('a', 'competitive', 1);
        $other = F::round('a', 'competitive', 2);

        self::assertSame(['overview' => true, 'sheet' => true], $this->leagueNight($night, F::VENUE_A));
        self::assertSame(
            ['overview' => false, 'sheet' => false],
            $this->leagueNight(OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::COMPETITION_RESULTS_CUP),
        );

        DeclaredAdvancementStep::insert($container->get(Connection::class), F::VENUE_A, [$night], [$other]);

        self::assertSame(['overview' => false, 'sheet' => false], $this->leagueNight($night, F::VENUE_A));
        self::assertSame(['overview' => true, 'sheet' => true], $this->leagueNight($other, F::VENUE_A));
    }

    /**
     * @return array{overview: bool, sheet: bool}
     */
    private function leagueNight(string $roundId, string $competitionId): array
    {
        $overview = self::getContainer()->get(GetRoundResultsOverview::class)->forRound($roundId)->jsonSerialize();
        $inSheet = null;

        foreach (self::getContainer()->get(GetParticipantsSheetState::class)->forCompetition($competitionId, null)->rounds as $round) {
            if ($round->id === $roundId) {
                $inSheet = $round->jsonSerialize();
            }
        }

        self::assertNotNull($inSheet);

        return ['overview' => ($overview['leagueNight'] ?? false) === true, 'sheet' => ($inSheet['leagueNight'] ?? false) === true];
    }
}
