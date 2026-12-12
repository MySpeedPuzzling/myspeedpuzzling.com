<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use League\Flysystem\Filesystem;
use SpeedPuzzling\Web\Exceptions\HiddenResultAlreadySaved;
use SpeedPuzzling\Web\Exceptions\HiddenResultRefused;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdTaken;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Query\GetHiddenUntilRounds;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Value\HiddenResultLimits;
use SpeedPuzzling\Web\Value\HiddenUntil;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * "Don't show this result yet" - the save (docs/features/hidden-results.md §15): a row in hidden_result, never a
 * result, refused before anything is written when the moment or the player's other waiting results say no.
 */
final class SaveHiddenResultHandlerTest extends KernelTestCase
{
    use HiddenResultScenario;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testASaveIsARowAndNoResultAndQueuesItsRelease(): void
    {
        $until = $this->inDays(3);
        $id = $this->saveHidden($until);

        $row = $this->hiddenRow($id);
        self::assertNotNull($row);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $row['player_id']);
        self::assertSame(PuzzleFixture::PUZZLE_1500_02, $row['puzzle_id']);
        self::assertSame('waiting', $row['status']);
        self::assertSame('Europe/Prague', $row['timezone']);
        self::assertNull($this->resultRow($id), 'A hidden result is no result before its moment.');

        $payload = $this->jsonOf($id);
        self::assertSame(1, $payload['v']);
        self::assertSame('01:10:00', $payload['time']);

        $sent = $this->asyncTransport()->getSent();
        $queued = array_values(array_filter($sent, static fn ($envelope): bool => $envelope->getMessage() instanceof ReleaseHiddenResultWhenDue));
        self::assertCount(1, $queued);
        $message = $queued[0]->getMessage();
        self::assertInstanceOf(ReleaseHiddenResultWhenDue::class, $message);
        self::assertSame($id, $message->hiddenResultId);
        self::assertEquals($until->releaseAt, $message->dueAt);
        self::assertSame(3 * 86400 * 1000, $queued[0]->last(DelayStamp::class)?->getDelay());
    }

    public function testMoreThan90DaysAheadIsRefused(): void
    {
        $now = $this->clock()->now();
        $refusal = $this->refusalOf(static fn () => HiddenUntil::at($now->modify('+91 days'), 'UTC', $now));

        self::assertInstanceOf(InvalidHiddenUntil::class, $refusal);
        self::assertSame(InvalidHiddenUntil::TOO_LATE, $refusal->reason);
    }

    public function testAMomentInThePastIsRefused(): void
    {
        $now = $this->clock()->now();
        $refusal = $this->refusalOf(static fn () => HiddenUntil::fromLocal($now->modify('-1 hour')->format('Y-m-d\TH:i'), 'UTC', $now));

        self::assertInstanceOf(InvalidHiddenUntil::class, $refusal);
        self::assertSame(InvalidHiddenUntil::TOO_SOON, $refusal->reason);
    }

    public function testAnUnknownZoneIsRefused(): void
    {
        $refusal = $this->refusalOf(fn () => HiddenUntil::fromLocal('2026-10-20T10:00', 'Mars/Olympus_Mons', $this->clock()->now()));

        self::assertInstanceOf(InvalidHiddenUntil::class, $refusal);
        self::assertSame(InvalidHiddenUntil::UNKNOWN_ZONE, $refusal->reason);
    }

    public function testTheWindowIsCheckedAgainInTheHandler(): void
    {
        $now = $this->clock()->now();
        $until = HiddenUntil::at($now->modify('+2 days'), 'UTC', $now);
        // The form was opened, the player waited three days before Save
        $this->clock()->sleep(3 * 86400);

        $refusal = $this->refusalOf(fn () => $this->saveHidden($until));

        self::assertInstanceOf(InvalidHiddenUntil::class, $refusal);
        self::assertSame(InvalidHiddenUntil::TOO_SOON, $refusal->reason);
    }

    public function testAnUpcomingPublicRoundCanBePicked(): void
    {
        $round = self::getContainer()->get(GetHiddenUntilRounds::class)->pickable(PlayerFixture::PLAYER_REGULAR, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $this->clock()->now());
        self::assertNotNull($round);

        $id = $this->saveHidden(HiddenUntil::ofRound($round->roundId, $round->startsAt, $this->clock()->now()));

        $row = $this->hiddenRow($id);
        self::assertNotNull($row);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $row['release_round_id']);
    }

    public function testARoundThatCannotBePickedIsRefused(): void
    {
        $now = $this->clock()->now();
        // A real round, but not within the window any more (a stale form)
        $until = HiddenUntil::ofRound(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $now->modify('+30 days'), $now);
        $this->clock()->sleep(31 * 86400);

        $refusal = $this->refusalOf(fn () => $this->saveHidden($until));

        self::assertInstanceOf(InvalidHiddenUntil::class, $refusal);
        self::assertSame(InvalidHiddenUntil::ROUND_NOT_PICKABLE, $refusal->reason);
    }

    public function testTheSameFormArrivingTwiceSavesOnce(): void
    {
        $id = $this->saveHidden();

        $refusal = $this->refusalOf(fn () => $this->saveHidden(id: $id));

        self::assertInstanceOf(HiddenResultAlreadySaved::class, $refusal);
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM hidden_result WHERE id = :id', ['id' => $id]));
    }

    public function testAnIdOfAnotherPlayersHiddenResultIsRefused(): void
    {
        $id = $this->saveHidden(playerId: PlayerFixture::PLAYER_WITH_FAVORITES);

        $refusal = $this->refusalOf(fn () => $this->saveHidden(id: $id));

        self::assertInstanceOf(SolvingTimeIdTaken::class, $refusal);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->hiddenRow($id)['player_id'] ?? null);
    }

    public function testAnIdOfAnotherPlayersResultIsRefused(): void
    {
        $refusal = $this->refusalOf(fn () => $this->saveHidden(id: PuzzleSolvingTimeFixture::TIME_02));

        self::assertInstanceOf(SolvingTimeIdTaken::class, $refusal);
        self::assertNull($this->hiddenRow(PuzzleSolvingTimeFixture::TIME_02));
    }

    public function testAStopwatchSaveFinishesTheStopwatchNow(): void
    {
        $this->saveHidden(stopwatchId: StopwatchFixture::STOPWATCH_RUNNING);

        self::assertSame('finished', $this->db()->fetchOne('SELECT status FROM stopwatch WHERE id = :id', ['id' => StopwatchFixture::STOPWATCH_RUNNING]));
    }

    public function testTheCoverIsCopiedToPrivateStorage(): void
    {
        $id = $this->saveHidden(cover: $this->jpeg());

        $payload = $this->jsonOf($id);
        self::assertIsArray($payload['cover']);
        $path = self::text($payload['cover']['path']);
        self::assertTrue(str_starts_with($path, HiddenResultLimits::directoryOf(PlayerFixture::PLAYER_REGULAR)), $path);
        self::assertTrue(self::getContainer()->get(Filesystem::class)->fileExists($path));
    }

    public function testTwentyWaitingResultsAreTheMost(): void
    {
        for ($i = 0; $i < HiddenResultLimits::MAX_PER_PLAYER; $i++) {
            $this->saveHidden();
        }

        $refusal = $this->refusalOf(fn () => $this->saveHidden());

        self::assertInstanceOf(HiddenResultRefused::class, $refusal);
        self::assertSame(HiddenResultRefused::TOO_MANY, $refusal->reason);
        self::assertSame(HiddenResultLimits::MAX_PER_PLAYER, $this->rowCount('SELECT COUNT(*) FROM hidden_result WHERE player_id = :p', ['p' => PlayerFixture::PLAYER_REGULAR]));
    }

    public function testASecondWaitingFirstTryOfThePuzzleIsRefused(): void
    {
        $this->saveHidden(payloadOverrides: ['firstAttempt' => true]);

        $refusal = $this->refusalOf(fn () => $this->saveHidden(payloadOverrides: ['firstAttempt' => true]));

        self::assertInstanceOf(HiddenResultRefused::class, $refusal);
        self::assertSame(HiddenResultRefused::FIRST_TRY_WAITING, $refusal->reason);
        // Not a first try: fine
        self::assertNotNull($this->hiddenRow($this->saveHidden()));
    }

    public function testARegisteredCoPuzzlerIsAMemberOfTheRow(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES), 'A guest']]);

        self::assertSame([PlayerFixture::PLAYER_WITH_FAVORITES], $this->jsonOf($id, 'member_player_ids'));
    }

    private function codeOf(string $playerId): string
    {
        $code = $this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($code);

        return $code;
    }
}
