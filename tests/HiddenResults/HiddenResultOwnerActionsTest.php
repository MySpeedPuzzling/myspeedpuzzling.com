<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;
use SpeedPuzzling\Web\Message\ChangeHiddenResultRelease;
use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Message\DeleteHiddenResultObjects;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Message\ShowHiddenResultAsNotFirstTry;
use SpeedPuzzling\Web\Query\GetHiddenResults;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\HiddenUntil;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Change time / Delete / "Show it as not a first try" (docs/features/hidden-results.md §6) - the tracker's alone: a
 * co-puzzler in the row and anybody else get a 404.
 */
final class HiddenResultOwnerActionsTest extends KernelTestCase
{
    use HiddenResultScenario;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testChangeTimeMovesTheMomentAndQueuesItsRelease(): void
    {
        $id = $this->saveHidden($this->inDays(2));
        $this->asyncTransport()->reset();
        $later = $this->inDays(10);

        $this->bus()->dispatch(new ChangeHiddenResultRelease($id, PlayerFixture::PLAYER_REGULAR, $later));

        self::assertSame($later->releaseAt->format('Y-m-d H:i:s'), $this->hiddenRow($id)['release_at'] ?? null);
        $queued = array_values(array_filter($this->asyncTransport()->getSent(), static fn ($e): bool => $e->getMessage() instanceof ReleaseHiddenResultWhenDue));
        self::assertCount(1, $queued);
    }

    public function testDeleteRemovesTheRowAndItsObjects(): void
    {
        $id = $this->saveHidden(cover: $this->jpeg());
        $this->asyncTransport()->reset();

        $this->bus()->dispatch(new DeleteHiddenResult($id, PlayerFixture::PLAYER_REGULAR));

        self::assertNull($this->hiddenRow($id));
        self::assertNull($this->resultRow($id));
        $deletes = array_values(array_filter($this->asyncTransport()->getSent(), static fn ($e): bool => $e->getMessage() instanceof DeleteHiddenResultObjects));
        self::assertCount(1, $deletes);
    }

    public function testOnlyTheTrackerMayChangeDeleteOrDropTheFirstTry(): void
    {
        $code = $this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        self::assertIsString($code);
        $id = $this->saveHidden(payloadOverrides: ['groupPlayers' => ['#' . $code], 'firstAttempt' => true]);

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_PRIVATE] as $notTracker) {
            foreach (
                [
                new ChangeHiddenResultRelease($id, $notTracker, $this->inDays(4)),
                new DeleteHiddenResult($id, $notTracker),
                new ShowHiddenResultAsNotFirstTry($id, $notTracker),
                ] as $message
            ) {
                self::assertInstanceOf(HiddenResultNotFound::class, $this->refusalOf(fn () => $this->bus()->dispatch($message)));
            }
        }

        self::assertTrue($this->jsonOf($id)['first_attempt']);
    }

    public function testACoPuzzlerSeesTheEventOnlyWhileItIsPublic(): void
    {
        $now = $this->clock()->now();
        $startsAt = $this->db()->fetchOne('SELECT starts_at FROM competition_round WHERE id = :id', ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        self::assertIsString($startsAt);
        $code = $this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_FAVORITES]);
        self::assertIsString($code);
        $id = $this->saveHidden(
            HiddenUntil::ofRound(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, new DateTimeImmutable($startsAt, new \DateTimeZone('UTC')), $now),
            payloadOverrides: ['groupPlayers' => ['#' . $code]],
        );
        // The event becomes a draft of its organiser (a round of an own draft is pickable too)
        $this->db()->executeStatement(
            'UPDATE competition SET is_draft = true WHERE id = (SELECT competition_id FROM competition_round WHERE id = :id)',
            ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );
        $query = self::getContainer()->get(GetHiddenResults::class);

        $members = array_values(array_filter($query->forPlayer(PlayerFixture::PLAYER_WITH_FAVORITES), static fn ($row): bool => $row->id === $id));
        self::assertCount(1, $members);
        self::assertNull($members[0]->roundId);
        self::assertNull($members[0]->roundName);
        self::assertNull($members[0]->competitionName);

        $own = array_values(array_filter($query->forPlayer(PlayerFixture::PLAYER_REGULAR), static fn ($row): bool => $row->id === $id));
        self::assertCount(1, $own);
        self::assertNotNull($own[0]->competitionName);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $own[0]->roundId);
    }
}
