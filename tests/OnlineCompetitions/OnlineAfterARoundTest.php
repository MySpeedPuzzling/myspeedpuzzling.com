<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundState;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryNextRoundTaps;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Between two rounds (README §5.4 "After a round"): somebody who was in the round that just ended and is in another one
 * stays with the one that ended - until they tap "Get ready for …", a host brings everyone on, it is time to get ready, six
 * hours are over, or a round of theirs counts down. Every rule is a row of situations(), and the heartbeat's light copy names the same round each time.
 *
 * Olivia is in "Online Round" (solo, the fixture's), started an hour before it ended, and in "Pairs", on a clock of its own.
 *
 * @phpstan-import-type OnlineState from OnlineRoundState
 */
final class OnlineAfterARoundTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const int MINUTE = 60;

    protected function setUp(): void
    {
        self::bootKernel();
        InMemoryNextRoundTaps::reset();
        $this->forgetLight();
    }

    protected function tearDown(): void
    {
        InMemoryNextRoundTaps::reset();
        $this->forgetLight();
        parent::tearDown();
    }

    /**
     * Seconds from now (negative = ago), except `is`: where the link is
     *
     * @return iterable<string, array{array{ended?: int, next?: int, tapped?: int, nextReady?: int, countdown?: int, others?: bool, finished?: bool, noShow?: bool, noShowWithResult?: bool, alsoEnded?: int, called?: int, unknown?: 'time'|'day'}, string, string}>
     */
    public static function situations(): iterable
    {
        $solo = 'Online Round';
        $hour = 60 * self::MINUTE;

        yield 'just ended, the next one in an hour' => [['ended' => -2, 'next' => $hour], $solo, 'Pairs'];
        yield 'ended long ago, the next one still far' => [['ended' => -3 * $hour, 'next' => 2 * $hour], $solo, 'Pairs'];
        yield 'the next one is another day' => [['ended' => -$hour, 'next' => 24 * $hour], $solo, 'Pairs'];
        yield 'a moment before it is time to get ready' => [['ended' => -$hour, 'next' => 20 * self::MINUTE + 1], $solo, 'Pairs'];
        // Each page within the minute after (GO_ON_SPREAD_SECONDS)
        yield 'time to get ready' => [['ended' => -$hour, 'next' => 19 * self::MINUTE], 'Pairs', ''];
        yield 'the next one is late' => [['ended' => -$hour, 'next' => -10 * self::MINUTE], 'Pairs', ''];
        yield 'ended late, the next one was to start by now: a few minutes with the result all the same' => [['ended' => -4 * self::MINUTE, 'next' => -2 * self::MINUTE], $solo, 'Pairs'];
        yield 'ended late, those minutes are over' => [['ended' => -6 * self::MINUTE, 'next' => -2 * self::MINUTE], 'Pairs', ''];

        yield 'the next one is tomorrow: six hours with the result' => [['ended' => -6 * $hour, 'next' => 24 * $hour], $solo, 'Pairs'];
        yield 'the next one is tomorrow, the six hours are over' => [['ended' => -6 * $hour - self::MINUTE, 'next' => 24 * $hour], 'Pairs', ''];
        yield 'nobody knows the hour of the next one yet: the one kept for it says nothing' => [['ended' => -$hour, 'next' => -10 * self::MINUTE, 'unknown' => 'time'], $solo, 'Pairs'];
        yield 'nobody knows its day' => [['ended' => -$hour, 'next' => 10 * self::MINUTE, 'unknown' => 'day'], $solo, 'Pairs'];
        yield 'nor its hour, the six hours are over' => [['ended' => -6 * $hour - self::MINUTE, 'next' => 24 * $hour, 'unknown' => 'time'], 'Pairs', ''];

        yield 'went on' => [['ended' => -30 * self::MINUTE, 'next' => $hour, 'tapped' => -60], 'Pairs', ''];
        yield 'a tap from before the round ended (run again after a Reset)' => [['ended' => -30 * self::MINUTE, 'next' => $hour, 'tapped' => -$hour], $solo, 'Pairs'];
        yield 'ready for the next one since (its countdown was called off)' => [['ended' => -30 * self::MINUTE, 'next' => $hour, 'nextReady' => -60], 'Pairs', ''];
        yield 'was ready for the next one before this one even ended' => [['ended' => -30 * self::MINUTE, 'next' => $hour, 'nextReady' => -$hour], $solo, 'Pairs'];

        yield 'a host brought everyone to the next one' => [['ended' => -30 * self::MINUTE, 'next' => $hour, 'called' => -60], 'Pairs', ''];
        yield 'a host did so before this one even ended' => [['ended' => -30 * self::MINUTE, 'next' => $hour, 'called' => -$hour], $solo, 'Pairs'];

        yield 'the next one counts down' => [['ended' => -2, 'next' => $hour, 'countdown' => 10], 'Pairs', ''];
        yield 'the next one runs, hours early' => [['ended' => -2, 'next' => 5 * $hour, 'countdown' => -30], 'Pairs', ''];
        yield 'a round of others runs' => [['ended' => -2, 'next' => $hour, 'others' => true], $solo, 'Pairs'];

        yield 'never got ready' => [['ended' => -2, 'next' => $hour, 'noShow' => true], 'Pairs', ''];
        yield 'never got ready, the organiser typed a result' => [['ended' => -2, 'next' => $hour, 'noShow' => true, 'noShowWithResult' => true], $solo, 'Pairs'];
        yield 'still owes the pieces: held, nothing of the next one yet' => [['ended' => -60, 'next' => $hour, 'finished' => false], $solo, ''];
        yield 'never answered the pieces, the hold is over' => [['ended' => -16 * self::MINUTE, 'next' => $hour, 'finished' => false], $solo, 'Pairs'];
        yield 'two of theirs are over: the later end' => [['ended' => -30 * self::MINUTE, 'next' => $hour, 'alsoEnded' => -10 * self::MINUTE], 'Quarter final', 'Pairs'];
    }

    /**
     * @param array{ended?: int, next?: int, tapped?: int, nextReady?: int, countdown?: int, others?: bool, finished?: bool, noShow?: bool, noShowWithResult?: bool, alsoEnded?: int, called?: int, unknown?: 'time'|'day'} $situation
     */
    #[DataProvider('situations')]
    public function testWhichRoundTheLinkIsAbout(array $situation, string $round, string $next): void
    {
        $this->seed($situation);

        $context = $this->access();
        self::assertSame($round, $context->round?->name);
        self::assertSame($next, $context->nextRound->name ?? '');
        self::assertNotNull($context->entry, 'it is a round of theirs');
        self::assertSame($next === '', $context->staysUntilMs === null);

        // Light = full
        $light = self::getContainer()->get(OnlineAccessLight::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertSame($context->round->id->toString(), $light->roundId);
        self::assertSame($context->entry->id->toString(), $light->entryId);
        self::assertSame($context->nextRound?->id->toString(), $light->nextRoundId);
    }

    public function testTheStateNamesTheNextRoundOnlyWhileThePageStays(): void
    {
        $pairs = $this->seed(['ended' => -2, 'next' => 90 * self::MINUTE]);

        $state = $this->state();
        self::assertSame(['id' => $pairs->id->toString(), 'name' => 'Pairs', 'startsAtMs' => TestClock::milliseconds() + 90 * self::MINUTE * 1000, 'staysUntilMs' => TestClock::milliseconds() + (70 * self::MINUTE + self::spread()) * 1000], $state['nextRound'] ?? null);
        self::assertArrayNotHasKey('earlierRounds', $state, 'the round on the page is the only one that is over');

        InMemoryNextRoundTaps::reset();
        self::getContainer()->get(NextRoundTaps::class)->record(OnlineRoundsFixture::PARTICIPANT_CONNECTED, $pairs->id->toString(), TestClock::milliseconds());

        $state = $this->state();
        self::assertSame($pairs->id->toString(), $state['round']['id'] ?? null);
        self::assertArrayNotHasKey('nextRound', $state);
        self::assertTrue($state['earlierRounds'] ?? null);
    }

    public function testWithOneRoundTheStateKeepsItsKeys(): void
    {
        $this->startOnlineRound(1800);
        $this->endOnlineRound(5);

        $state = $this->state();
        self::assertArrayNotHasKey('nextRound', $state);
        self::assertArrayNotHasKey('earlierRounds', $state);
    }

    /**
     * Who was never in the round that ended reads about their own next one, as ever
     */
    public function testWhoWasNotInTheRoundThatEndedIsAtTheirNext(): void
    {
        $this->seed(['ended' => -2, 'next' => 60 * self::MINUTE]);
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM online_entry_event WHERE online_entry_id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM online_entry_media WHERE online_entry_id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM online_entry WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->entityManager()->getConnection()->executeStatement('DELETE FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);

        $context = $this->access();
        self::assertSame('Pairs', $context->round?->name);
        self::assertNull($context->nextRound);
    }

    /**
     * What it costs: nothing while a round runs, with nothing over, or close to the next start - two statements while the
     * page stays, whatever the number of rounds that are over
     */
    public function testWhatItCosts(): void
    {
        $pairs = $this->seed(['ended' => -60 * self::MINUTE, 'next' => 10 * self::MINUTE]);
        self::assertSame(0, $this->extraStatements(), 'close to the next start');

        $this->reload($pairs)->startsAt = TestClock::now()->modify('+2 hours');
        $this->entityManager()->flush();
        self::assertSame(2, $this->extraStatements(), 'while the page stays');
        self::assertNotNull($this->access()->nextRound);

        self::getContainer()->get(NextRoundTaps::class)->record(OnlineRoundsFixture::PARTICIPANT_CONNECTED, $pairs->id->toString(), TestClock::milliseconds());
        self::assertSame(0, $this->extraStatements(), 'they went on');

        $this->reload($pairs)->startStopwatch(TestClock::now()->modify('-1 minute'), onlineTiming: true);
        InMemoryNextRoundTaps::reset();
        $this->entityManager()->flush();
        self::assertSame(0, $this->extraStatements(), 'a round of theirs runs');
    }

    /**
     * The light copy of a page that stays never outlives the moment it is time to get ready
     */
    public function testTheStayEndsByItself(): void
    {
        $this->seed(['ended' => -60, 'next' => 60 * self::MINUTE]);
        self::assertSame(TestClock::milliseconds() + (40 * self::MINUTE + self::spread()) * 1000, $this->access()->staysUntilMs);
    }

    public function testAStartThatIsNotSetIsNotMadeUp(): void
    {
        $this->seed(['ended' => -60, 'next' => 60 * self::MINUTE, 'unknown' => 'time']);

        $next = $this->state()['nextRound'] ?? null;
        self::assertNotNull($next);
        self::assertNull($next['startsAtMs']);
        self::assertSame(TestClock::milliseconds() + (6 * 60 * self::MINUTE - 60 + self::spread()) * 1000, $next['staysUntilMs']);
    }

    /**
     * A hall of phones never goes on in one second
     */
    private static function spread(): int
    {
        $spread = crc32(OnlineRoundsFixture::PARTICIPANT_CONNECTED) % OnlineAccess::GO_ON_SPREAD_SECONDS;
        self::assertGreaterThan(0, $spread, 'this person would show nothing');

        return $spread;
    }

    /**
     * @param array{ended?: int, next?: int, tapped?: int, nextReady?: int, countdown?: int, others?: bool, finished?: bool, noShow?: bool, noShowWithResult?: bool, alsoEnded?: int, called?: int, unknown?: 'time'|'day'} $situation
     */
    private function seed(array $situation): CompetitionRound
    {
        $ended = -($situation['ended'] ?? 0);
        $startMs = $this->startOnlineRound($ended + 30 * self::MINUTE);
        $this->endOnlineRound($ended);
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);

        if ($situation['noShow'] ?? false) {
            $onlineEntry->readyAt = null;
        } elseif ($situation['finished'] ?? true) {
            $this->finishTap($onlineEntry, $startMs + 600_000);
        }

        if ($situation['noShowWithResult'] ?? false) {
            $this->entityManager()->getConnection()->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        }

        $pairs = $this->round('Pairs', $situation['next'] ?? 0, RoundCategory::Duo);
        $row = $this->enter($pairs);
        $pair = new CompetitionTeam(Uuid::uuid7(), $pairs, 'The Edge Pieces');
        $this->entityManager()->persist($pair);
        $row->assignToTeam($pair);
        $pair->claimOnlineCaptain($row);

        if (isset($situation['nextReady'])) {
            $next = new OnlineEntry(Uuid::uuid7(), $row, TestClock::now()->modify('-2 hours'));
            $next->readyAt = TestClock::now()->modify($situation['nextReady'] . ' seconds');
            $this->entityManager()->persist($next);
        }

        if (isset($situation['countdown'])) {
            $at = TestClock::now()->modify(sprintf('%+d seconds', $situation['countdown']));
            $situation['countdown'] > 0 ? $pairs->scheduleStopwatchStart($at, TestClock::now(), true) : $pairs->startStopwatch($at, onlineTiming: true);
        }

        if ($situation['others'] ?? false) {
            $this->round('Other division', 0)->startStopwatch(TestClock::now()->modify('-5 minutes'), onlineTiming: true);
        }

        if (isset($situation['alsoEnded'])) {
            $quarter = $this->round('Quarter final', 0);
            $quarter->startStopwatch(TestClock::now()->modify(($situation['alsoEnded'] - 600) . ' seconds'), onlineTiming: true);
            $quarter->stopStopwatch(TestClock::now()->modify($situation['alsoEnded'] . ' seconds'));
            $quarterEntry = new OnlineEntry(Uuid::uuid7(), $this->enter($quarter), TestClock::now()->modify('-2 hours'));
            $quarterEntry->readyAt = TestClock::now()->modify('-1 hour');
            $quarterEntry->reportedPieces = 12;
            $this->entityManager()->persist($quarterEntry);
        }

        if (isset($situation['tapped'])) {
            self::getContainer()->get(NextRoundTaps::class)->record(OnlineRoundsFixture::PARTICIPANT_CONNECTED, $pairs->id->toString(), TestClock::milliseconds() + $situation['tapped'] * 1000);
        }

        if (isset($situation['called'])) {
            self::getContainer()->get(NextRoundTaps::class)->recordForEverybody($pairs->id->toString(), TestClock::milliseconds() + $situation['called'] * 1000);
        }

        if (isset($situation['unknown'])) {
            $situation['unknown'] === 'time' ? $pairs->startTimeKnown = false : $pairs->dayKnown = false;
        }

        $this->entityManager()->flush();

        return $pairs;
    }

    private function round(string $name, int $startsInSeconds, RoundCategory $category = RoundCategory::Solo): CompetitionRound
    {
        $startsAt = TestClock::now()->modify(sprintf('%+d seconds', $startsInSeconds));
        $round = new CompetitionRound(id: Uuid::uuid7(), competition: $this->onlineRound()->competition, name: $name, minutesLimit: 60, startsAt: $startsAt, category: $category);
        $this->entityManager()->persist($round);
        $this->entityManager()->persist(new OnlineRound(Uuid::uuid7(), $round, TestClock::now()->modify('-7 days'), null));
        $this->entityManager()->flush();

        return $round;
    }

    private function enter(CompetitionRound $round): CompetitionParticipantRound
    {
        $olivia = $this->entityManager()->find(CompetitionParticipant::class, OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNotNull($olivia);
        $row = new CompetitionParticipantRound(Uuid::uuid7(), $olivia, $round);
        $this->entityManager()->persist($row);
        $this->entityManager()->flush();

        return $row;
    }

    private function reload(CompetitionRound $round): CompetitionRound
    {
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(CompetitionRound::class, $round->id->toString());
        self::assertNotNull($reloaded);

        return $reloaded;
    }

    private function access(): OnlineAccessContext
    {
        $this->entityManager()->clear();

        return self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
    }

    /**
     * How many of the statements are roundToStayOn()'s own: the person's entries in the rounds that are over, who was ready
     */
    private function extraStatements(): int
    {
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $this->access();
        $statements = 0;

        foreach ($holder->getData()['default'] ?? [] as $query) {
            $statements += preg_match('/round_id IN \(|FROM online_entry \S+ WHERE \S+ IN \(/', is_string($query['sql']) ? $query['sql'] : '') === 1 ? 1 : 0;
        }

        return $statements;
    }

    private function forgetLight(): void
    {
        self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
    }

    /**
     * @return OnlineState
     */
    private function state(): array
    {
        return self::getContainer()->get(OnlineRoundState::class)->forParticipant($this->access());
    }
}
