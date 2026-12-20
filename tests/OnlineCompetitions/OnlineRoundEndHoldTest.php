<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundState;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A round that ended while the participant was still puzzling holds their page on its end - the time's up screen and
 * the pieces question of THAT round - until they answered it, although another round of theirs is next (OnlineAccess,
 * organiser guide feedback 2026-12-12: "End now" on round 1 sent a puzzler still solving straight to round 2's "You are
 * not entered in this round", and the organiser had to confirm them as unfinished by hand).
 *
 * @phpstan-import-type OnlineState from OnlineRoundState
 */
final class OnlineRoundEndHoldTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const string ROUND_1 = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testEndNowKeepsAPuzzlerStillSolvingOnTheRoundThatEnded(): void
    {
        $this->startOnlineRound(1200);
        $this->roundTwo();
        $this->endOnlineRound(5);

        $context = $this->access();

        self::assertSame(self::ROUND_1, $context->round?->id->toString());
        self::assertSame(OnlineRoundsFixture::ENTRY_CONNECTED, $context->entry?->id->toString());
        self::assertSame(RoundClock::ENDED, $context->clock?->status);
        self::assertTrue($context->heldForEnd);

        $state = $this->state($context);
        self::assertSame(self::ROUND_1, $state['round']['id'] ?? null);
        self::assertTrue($state['round']['heldForEnd'] ?? null);
        self::assertNotNull($state['entry'], 'entered - the page asks the pieces, not "You are not entered"');
        self::assertSame(0, $state['entry']['taps']);
    }

    public function testTheTimeLimitHoldsThePageTheSameWay(): void
    {
        // Started 61 minutes ago with a 60-minute limit, nobody pressed End now
        $this->startOnlineRound(61 * 60);
        $this->roundTwo();

        $context = $this->access();

        self::assertSame(self::ROUND_1, $context->round?->id->toString());
        self::assertTrue($context->heldForEnd);
    }

    public function testThePiecesAnswerEndsTheHold(): void
    {
        $this->startOnlineRound(1200);
        $roundTwo = $this->roundTwo();
        $this->enter($roundTwo);
        $this->endOnlineRound(5);

        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $this->phoneEvent($onlineEntry, OnlineEventType::TimeUpPieces, TestClock::timestamp() * 1000, ['pieces' => 12, 'measure' => 'left']);
        $onlineEntry->reportedPieces = 12;
        $onlineEntry->reportedMeasure = OnlineUnfinishedMeasure::PiecesLeft;
        $this->entityManager()->flush();

        $context = $this->access();

        self::assertStaysFor($roundTwo, $context);
        self::assertArrayNotHasKey('heldForEnd', $this->state($context)['round'] ?? []);
    }

    public function testAFinishedTapOwesNothing(): void
    {
        $startMs = $this->startOnlineRound(1200);
        $roundTwo = $this->roundTwo();
        $this->enter($roundTwo);
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 600_000);
        $this->endOnlineRound(5);

        self::assertStaysFor($roundTwo, $this->access());
    }

    public function testATapTakenBackOrFollowedByKeepPuzzlingStillOwesTheEnd(): void
    {
        $startMs = $this->startOnlineRound(1200);
        $this->roundTwo();
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $mistake = $this->finishTap($onlineEntry, $startMs + 300_000);
        $this->undoTap($onlineEntry, $mistake, $startMs + 304_000);
        $notComplete = $this->finishTap($onlineEntry, $startMs + 600_000);
        $this->phoneEvent($onlineEntry, OnlineEventType::FinishButtonContinued, $startMs + 620_000, ['eventId' => $notComplete]);
        $this->endOnlineRound(5);

        $context = $this->access();

        self::assertSame(self::ROUND_1, $context->round?->id->toString());
        self::assertTrue($context->heldForEnd);
    }

    /**
     * Recorded, kept puzzling after a host removed it, time up: the pieces are asked for before the page moves on
     */
    public function testARemovedResultFollowedByKeepPuzzlingStillOwesTheEnd(): void
    {
        $startMs = $this->startOnlineRound(1200);
        $this->roundTwo();
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $removed = $this->finishTap($onlineEntry, $startMs + 600_000);
        $host = $this->entityManager()->find(Player::class, PlayerFixture::PLAYER_ADMIN);
        self::assertNotNull($host);
        $onlineEntry->confirm($startMs + 600_000, OnlineConfirmedSource::Button, $host, TestClock::now());
        $this->entityManager()->flush();
        $this->endOnlineRound(5);
        self::assertFalse($this->access()->heldForEnd, 'their finish stands');

        $this->phoneEvent($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), OnlineEventType::FinishButtonContinued, $startMs + 620_000, ['eventId' => $removed]);
        $context = $this->access();
        self::assertSame(self::ROUND_1, $context->round?->id->toString());
        self::assertTrue($context->heldForEnd);
    }

    public function testAResultTheOrganiserEnteredEndsTheHold(): void
    {
        $this->startOnlineRound(1200);
        $roundTwo = $this->roundTwo();
        $this->enter($roundTwo);
        $this->endOnlineRound(5);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(
            competitionId: OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            roundId: self::ROUND_1,
            actingPlayerId: PlayerFixture::PLAYER_ADMIN,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED),
                field: RoundResultField::Result,
                from: RoundEntryResult::none(),
                to: RoundEntryResult::unfinished(400),
            )],
        ));
        $this->entityManager()->clear();

        self::assertStaysFor($roundTwo, $this->access());
    }

    public function testTheCountdownOfTheirNextRoundAlwaysWins(): void
    {
        $this->startOnlineRound(1200);
        $roundTwo = $this->roundTwo();
        $this->enter($roundTwo);
        $this->endOnlineRound(5);
        $roundTwo->scheduleStopwatchStart(TestClock::now()->modify('+10 seconds'), TestClock::now(), true);
        $this->entityManager()->flush();

        $context = $this->access();

        self::assertSame($roundTwo->id->toString(), $context->round?->id->toString());
        self::assertNotNull($context->entry);
        self::assertFalse($context->heldForEnd);
    }

    public function testALiveRoundOfOthersDoesNotEndTheHold(): void
    {
        // Not entered in round 2: its start is no start of theirs, their own end is still to be answered
        $this->startOnlineRound(1200);
        $roundTwo = $this->roundTwo();
        $this->endOnlineRound(5);
        $roundTwo->scheduleStopwatchStart(TestClock::now()->modify('+10 seconds'), TestClock::now(), true);
        $this->entityManager()->flush();

        $context = $this->access();

        self::assertSame(self::ROUND_1, $context->round?->id->toString());
        self::assertTrue($context->heldForEnd);

        // Answered: still about their own round - its end, not "You are not entered" in the live one
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $onlineEntry->reportedPieces = 12;
        $onlineEntry->reportedMeasure = OnlineUnfinishedMeasure::PiecesLeft;
        $this->entityManager()->flush();

        $context = $this->access();

        self::assertSame(self::ROUND_1, $context->round?->id->toString());
        self::assertNotNull($context->entry);
        self::assertFalse($context->heldForEnd);
    }

    public function testTheHoldEndsOnceItsTimePassed(): void
    {
        $this->startOnlineRound(3000);
        $roundTwo = $this->roundTwo();
        $this->enter($roundTwo);
        $this->endOnlineRound(OnlineAccess::END_HOLD_SECONDS + 5);

        self::assertStaysFor($roundTwo, $this->access());
    }

    public function testAnOverlappingRoundThatEndedLaterDoesNotHideTheParticipantsOwnEnd(): void
    {
        // Two divisions side by side: the participant's round ended first, the other one (not theirs) a moment later
        $this->startOnlineRound(1200);
        $this->roundTwo();
        $this->endOnlineRound(60);
        $roundOne = $this->onlineRound();
        $otherDivision = new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $roundOne->competition,
            name: 'Other division',
            minutesLimit: 60,
            startsAt: $roundOne->startsAt,
            stopwatchStartedAt: TestClock::now()->modify('-1200 seconds'),
            stopwatchStatus: 'stopped',
            stopwatchStoppedAt: TestClock::now()->modify('-5 seconds'),
        );
        $this->entityManager()->persist($otherDivision);
        $this->entityManager()->persist(new OnlineRound(Uuid::uuid7(), $otherDivision, $roundOne->startsAt->modify('-7 days'), null));
        $this->entityManager()->flush();

        $context = $this->access();

        self::assertSame(self::ROUND_1, $context->round?->id->toString());
        self::assertTrue($context->heldForEnd);
    }

    public function testAPhoneThatNeverGotReadyOwesNothing(): void
    {
        $this->startOnlineRound(1200);
        $roundTwo = $this->roundTwo();
        $this->enter($roundTwo);
        $this->endOnlineRound(5);
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $onlineEntry->readyAt = null;
        $this->entityManager()->flush();

        self::assertSame($roundTwo->id->toString(), $this->access()->round?->id->toString());
    }

    public function testAHeldLinksHeartbeatViewNamesTheRoundThatEnded(): void
    {
        $this->startOnlineRound(1200);
        $this->roundTwo();
        $this->endOnlineRound(5);

        $light = self::getContainer()->get(OnlineAccessLight::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);

        self::assertSame(self::ROUND_1, $light->roundId);
        self::assertSame(OnlineRoundsFixture::ENTRY_CONNECTED, $light->entryId);
    }

    /**
     * Nothing is asked any more - the page stays with the round that ended and says what comes next until they go on
     * (OnlineAfterARoundTest)
     */
    private static function assertStaysFor(CompetitionRound $next, OnlineAccessContext $context): void
    {
        self::assertSame(self::ROUND_1, $context->round?->id->toString());
        self::assertFalse($context->heldForEnd);
        self::assertSame($next->id->toString(), $context->nextRound?->id->toString());
    }

    /**
     * The next round of the cup - a day after the fixture's round, not started; Olivia is in it only once enter() says so
     */
    private function roundTwo(): CompetitionRound
    {
        $roundOne = $this->onlineRound();
        $startsAt = $roundOne->startsAt->modify('+1 day');
        $round = new CompetitionRound(
            id: Uuid::uuid7(),
            competition: $roundOne->competition,
            name: 'Round 2',
            minutesLimit: 60,
            startsAt: $startsAt,
        );
        $this->entityManager()->persist($round);
        $this->entityManager()->persist(new OnlineRound(Uuid::uuid7(), $round, $startsAt->modify('-7 days'), null));
        $this->entityManager()->flush();

        return $round;
    }

    private function enter(CompetitionRound $round): void
    {
        $olivia = $this->entityManager()->find(CompetitionParticipant::class, OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNotNull($olivia);
        $this->entityManager()->persist(new CompetitionParticipantRound(Uuid::uuid7(), $olivia, $round));
        $this->entityManager()->flush();
    }

    private function access(): OnlineAccessContext
    {
        $this->entityManager()->clear();
        $access = self::getContainer()->get(OnlineAccess::class);

        return $access->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
    }

    /**
     * @return OnlineState
     */
    private function state(OnlineAccessContext $context): array
    {
        return self::getContainer()->get(OnlineRoundState::class)->forParticipant($context);
    }
}
