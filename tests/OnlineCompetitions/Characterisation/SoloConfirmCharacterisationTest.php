<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\Characterisation;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ConfirmOnlineResult;
use SpeedPuzzling\Web\Results\ConfirmedOnlineResult;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChangeStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * CHARACTERISATION - pins today (2026-12-09, before the join link streams of docs/features/online-competitions/
 * join-link.md) and must stay UNCHANGED through every later stream (contract §5).
 *
 * The reviewer confirms a solo participant's Finished tap (ConfirmOnlineResult): the official result is written on the
 * participant's round entry (`competition_participant_round`, `participant_round:<id>`), the decision on the online
 * entry - and no team, and no "recorded automatically" mark (a reviewer's confirmation is never an automatic one).
 */
final class SoloConfirmCharacterisationTest extends KernelTestCase
{
    use OnlineReviewSeeding;

    private const string ENTRY = OnlineRoundsFixture::ENTRY_CONNECTED;
    private const string REVIEWER = PlayerFixture::PLAYER_ADMIN;

    public function testAConfirmedTapIsTheParticipantRoundsOfficialResult(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);

        $startMs = $this->startOnlineRound();
        $tapMs = $startMs + 754_321;
        $this->finishTap($this->onlineEntryOf(self::ENTRY), $tapMs);

        $confirmed = self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmOnlineResult(
            OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            OnlineRoundsFixture::PARTICIPANT_CONNECTED,
            $tapMs,
            OnlineConfirmedSource::Button,
            null,
            self::REVIEWER,
            RoundEntryResult::none(),
        ))->last(HandledStamp::class)?->getResult();

        self::assertInstanceOf(ConfirmedOnlineResult::class, $confirmed);
        self::assertSame(RoundResultChangeStatus::Applied, $confirmed->status);
        self::assertSame(['seconds' => 754], $confirmed->result->toWire());
        self::assertSame(['participant_round:' . self::ENTRY], $confirmed->changedEntryRefs);
        self::assertTrue($confirmed->reviewRecorded);

        $official = $connection->fetchAssociative(
            'SELECT result_seconds, result_pieces_placed, result_entered_by_id, result_entered_at FROM competition_participant_round WHERE id = :id',
            ['id' => self::ENTRY],
        );
        self::assertIsArray($official);
        self::assertSame(754, $official['result_seconds']);
        self::assertNull($official['result_pieces_placed']);
        self::assertSame(self::REVIEWER, $official['result_entered_by_id']);
        self::assertNotNull($official['result_entered_at']);

        $review = $connection->fetchAssociative(
            'SELECT confirmed_moment_ms, confirmed_source, review_status, reviewed_by_id, auto_confirmed_at FROM online_entry WHERE entry_id = :entry',
            ['entry' => self::ENTRY],
        );
        self::assertIsArray($review);
        self::assertSame($tapMs, $review['confirmed_moment_ms']);
        self::assertSame('button', $review['confirmed_source']);
        self::assertSame('confirmed', $review['review_status']);
        self::assertSame(self::REVIEWER, $review['reviewed_by_id']);
        self::assertNull($review['auto_confirmed_at']);

        // A solo round has no team - nothing written there
        self::assertSame(0, $connection->fetchOne(
            'SELECT COUNT(*) FROM competition_team WHERE round_id = :round',
            ['round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        ));
    }
}
