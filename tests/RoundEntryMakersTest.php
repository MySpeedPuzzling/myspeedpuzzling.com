<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Where people choose their rounds, whoever makes or removes an entry in a round says so (RoundRegistrations::entriesMade(),
 * entriesRemoved()): with a place they are going, taken out of it they wait where they waited
 * (docs/features/competitions-management/registration.md "Per round").
 */
final class RoundEntryMakersTest extends TestCase
{
    /** The rounds go with it, or it is told another way: RoundRegistrations::roundIsGoing() */
    private const array WHOLE_ROUNDS = ['ConvertCompetitionToSeriesHandler.php', 'DeleteCompetitionHandler.php', 'DeleteCompetitionRoundHandler.php', 'DeleteCompetitionSeriesHandler.php'];

    /**
     * It brings back the entries together with the registrations, waits and spots they had, row by row, or nothing at all when a
     * spot is somebody else's by now. Told, RoundRegistrations would work these rows out anew. That every row of the event is as it
     * was, other people's too: ApprovalUndoTest::testEverythingIsAsItWas()
     */
    private const array BROUGHT_BACK = ['ApprovalUndo.php'];

    public function testEveryMakerOfAnEntryTellsTheRegistrations(): void
    {
        $makers = array_diff_key($this->told('/new CompetitionParticipantRound\(|->handOverTo\((?!\$newHolder)/', '/->entries(?:Made|Changed)\(/'), array_flip(self::BROUGHT_BACK));

        self::assertNotEmpty($makers);

        foreach ($makers as $file => [$made, $told]) {
            // The import makes all of its entries in one loop and tells them at once
            self::assertGreaterThanOrEqual($made, $told, $file . ' makes an entry in a round without RoundRegistrations::entriesMade()');
        }
    }

    public function testEverybodyWhoRemovesAnEntryTellsTheRegistrations(): void
    {
        $removers = array_diff_key($this->told('/articipantRoundRepository->delete\(|->handOverTo\((?!\$newHolder)|DELETE FROM competition_participant_round\b/', '/->entries(?:Removed|Changed)\(/'), array_flip([...self::WHOLE_ROUNDS, ...self::BROUGHT_BACK]));

        self::assertNotEmpty($removers);

        foreach ($removers as $file => [, $told]) {
            self::assertGreaterThan(0, $told, $file . ' removes an entry of a round (or hands one over) without RoundRegistrations::entriesRemoved()');
        }
    }

    /**
     * TeamRegistrations is a part of RoundRegistrations, which gets the entries it made or removed back from it
     *
     * @return array<string, array{int, int}> file => how often it does it, and how often it tells RoundRegistrations
     */
    private function told(string $does, string $tells): array
    {
        $files = [];

        foreach ((new Finder())->files()->in(__DIR__ . '/../src')->name('*.php')->notName(['RoundRegistrations.php', 'TeamRegistrations.php']) as $file) {
            $code = $file->getContents();
            $count = (int) preg_match_all($does, $code);

            if ($count > 0) {
                $files[$file->getFilename()] = [$count, (int) preg_match_all($tells, $code)];
            }
        }

        return $files;
    }
}
