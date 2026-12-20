<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineVenue;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryNextRoundTaps;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The page that stays with the round that ended (README §5.4 "After a round", OnlineAfterARoundTest) for somebody whose
 * next round still waits for a host's word about their partner (venue-parts.md §9): they are entered in no next round yet,
 * and their result must not go away for "a host confirms your partner" either.
 */
final class AfterARoundBeforeThePairIsConfirmedTest extends KernelTestCase
{
    use ChecksInAtTheVenue;

    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string TOKEN = OnlineRoundsFixture::TOKEN_ANONYMOUS;
    private const string SOLO = OnlineVenueScene::SOLO;

    protected function tearDown(): void
    {
        InMemoryNextRoundTaps::reset();
        self::getContainer()->get(OnlineAccessLight::class)->forget(self::TOKEN);
        parent::tearDown();
    }

    public function testTheResultStaysUntilTheyGoOnOrThePairsCountDown(): void
    {
        InMemoryNextRoundTaps::reset();
        $pairs = $this->pairRound();
        $outcome = $this->checkIn('Arthur Anonymous', [$pairs => ['Olivia Online']]);
        self::assertTrue($outcome->isIn());
        self::assertSame([self::SOLO, '', null], $this->page(), 'before the solo round: that one');

        // He took part, and the round ended a minute ago
        $this->database->executeStatement('DELETE FROM online_entry WHERE entry_id IN (SELECT id FROM competition_participant_round WHERE participant_id = :id)', ['id' => self::ARTHUR]);
        $this->database->executeStatement(
            'INSERT INTO online_entry (id, entry_id, first_seen_at, ready_at, review_status, reported_pieces) SELECT :id, row.id, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . " - INTERVAL '40 minutes', 'pending', 12 FROM competition_participant_round row WHERE row.participant_id = :participant AND row.round_id = :round",
            ['id' => Uuid::uuid7()->toString(), 'participant' => self::ARTHUR, 'round' => self::SOLO],
        );
        $this->clock(self::SOLO, "'stopped'", "- INTERVAL '30 minutes'", TestClock::SQL_NOW . " - INTERVAL '1 minute'");
        self::assertSame([self::SOLO, $pairs, null], $this->page(), 'his result stays, the card names the pairs round');

        // "Get ready for Pairs": what that page says of him
        self::getContainer()->get(NextRoundTaps::class)->record(self::ARTHUR, $pairs, TestClock::milliseconds());
        self::assertSame([$pairs, '', 'to_confirm'], $this->page());

        // He did not tap: the countdown comes first all the same
        InMemoryNextRoundTaps::reset();
        $this->clock($pairs, "'running'", "+ INTERVAL '10 seconds'", 'NULL');
        self::assertSame([$pairs, '', 'to_confirm'], $this->page());
    }

    /**
     * The round the link is about, the one its card names next, what a host still has to say - and the light copy agrees
     *
     * @return array{null|string, string, null|string}
     */
    private function page(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(PartnersOfEvent::class)->forget(OnlineVenueScene::COMPETITION);
        self::getContainer()->get(OnlineAccessLight::class)->forget(self::TOKEN);
        $context = self::getContainer()->get(OnlineAccess::class)->forToken(self::TOKEN);
        self::assertSame($context->round?->id->toString(), self::getContainer()->get(OnlineAccessLight::class)->forToken(self::TOKEN)->roundId);

        return [$context->round?->id->toString(), $context->nextRound?->id->toString() ?? '', $context->awaits];
    }

    private function clock(string $roundId, string $status, string $startedAt, string $stoppedAt): void
    {
        $this->database->executeStatement(
            "UPDATE competition_round SET stopwatch_status = {$status}, stopwatch_started_at = " . TestClock::SQL_NOW . " {$startedAt}, stopwatch_stopped_at = {$stoppedAt} WHERE id = :id",
            ['id' => $roundId],
        );
    }
}
