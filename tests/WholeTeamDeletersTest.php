<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A pair or team may be registered as a whole and paid (docs/features/competitions-management/registration.md "One person
 * registers the whole pair or team"), and its registration goes with it in the database. So whoever deletes a pair or team
 * tells RoundRegistrations first: its payment stays with somebody.
 */
final class WholeTeamDeletersTest extends TestCase
{
    /** The whole event goes, with everybody on its list and all they paid */
    private const array WHOLE_EVENTS = ['DeleteCompetitionHandler.php', 'DeleteCompetitionSeriesHandler.php'];

    private const string DELETES = '/(?:competitionTeamRepository|\$this->teamRepository)->delete\(|DELETE FROM competition_team\b|entityManager->remove\(\$team\)/';
    private const string TELLS = '/->(?:teamIsDissolved|roundIsGoing|entriesRemoved)\(|teamRegistrations->(?:left|dissolved)\(|teamRegistrationRepository->delete\(/';

    public function testWhoeverDeletesAPairOrTeamTellsTheRegistrations(): void
    {
        $deleters = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../src')->name('*.php')->notName(['CompetitionTeamRepository.php', 'PuzzlingTeamRepository.php', ...self::WHOLE_EVENTS]) as $file) {
            $deletes = (int) preg_match_all(self::DELETES, $file->getContents());

            if ($deletes > 0) {
                $deleters[$file->getFilename()] = [$deletes, (int) preg_match_all(self::TELLS, $file->getContents())];
            }
        }

        self::assertArrayHasKey('ParticipantImportApplier.php', $deleters, 'The test finds nobody who deletes a team');

        foreach ($deleters as $name => [$deletes, $tells]) {
            self::assertGreaterThanOrEqual($deletes, $tells, $name . ' deletes a pair or team without telling RoundRegistrations (teamIsDissolved()): a payment of the team would be lost');
        }
    }
}
