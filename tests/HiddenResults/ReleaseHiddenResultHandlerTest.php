<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use DateTimeImmutable;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\DeleteHiddenResultObjects;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Message\ShowHiddenResultAsNotFirstTry;
use SpeedPuzzling\Web\MessageHandler\DeleteHiddenResultObjectsHandler;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultReleaseOutcome;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\ResultPhotoRef;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The release (docs/features/hidden-results.md §15): exactly the normal add with the stored id, at the moment - a set
 * time or the round's start as it is then - and the row with its private photos gone afterwards.
 */
final class ReleaseHiddenResultHandlerTest extends KernelTestCase
{
    use HiddenResultScenario;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testNotDueStaysWaiting(): void
    {
        $id = $this->saveHidden($this->inDays(2));

        self::assertSame(HiddenResultReleaseOutcome::StillWaiting, $this->release($id));
        self::assertNotNull($this->hiddenRow($id));
        self::assertNull($this->resultRow($id));
    }

    public function testDueIsTheNormalAddWithTheStoredIdAndTheRowGoes(): void
    {
        $until = $this->inDays(2);
        $id = $this->saveHidden($until);
        $this->moveClockTo($until->releaseAt->modify('+5 seconds'));

        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($id));

        $result = $this->resultRow($id);
        self::assertNotNull($result);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $result['player_id']);
        self::assertSame(4200, $result['seconds_to_solve']);
        self::assertSame('Kept quiet until the event', $result['comment']);
        // Counted from the release: tracked now, not at the save
        self::assertSame($this->clock()->now()->format('Y-m-d H:i'), (new DateTimeImmutable(self::text($result['tracked_at'])))->format('Y-m-d H:i'));
        self::assertNull($this->hiddenRow($id));
        self::assertSame('HiddenResultShown', $this->db()->fetchOne(
            'SELECT type FROM notification WHERE player_id = :p AND target_solving_time_id = :t',
            ['p' => PlayerFixture::PLAYER_REGULAR, 't' => $id],
        ));
    }

    public function testWhoSolvedItTooHearsOfItWhenItIsShownNotBefore(): void
    {
        $this->db()->executeStatement("UPDATE player SET favorite_players = '[]'");
        $told = "SELECT COUNT(*) FROM notification WHERE type = 'TimeAddedWithYou' AND player_id = :p";
        $until = $this->inDays(2);
        $id = $this->saveHidden($until, payloadOverrides: ['groupPlayers' => ['#admin']]);
        self::assertSame(0, $this->rowCount($told, ['p' => PlayerFixture::PLAYER_ADMIN]));

        $this->moveClockTo($until->releaseAt->modify('+5 seconds'));
        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($id));

        self::assertSame(1, $this->rowCount($told . ' AND target_solving_time_id = :t', ['p' => PlayerFixture::PLAYER_ADMIN, 't' => $id]));
    }

    public function testShowNowReleasesBeforeTheMoment(): void
    {
        $id = $this->saveHidden($this->inDays(5));

        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($id, evenIfNotDue: true));
        self::assertNotNull($this->resultRow($id));
    }

    public function testARelaxAndAnUnfinishedResultAreReleasedByTheirOwnAdd(): void
    {
        $until = $this->inDays(1);
        $relax = $this->saveHidden($until, payloadOverrides: ['kind' => HiddenResultKind::Relax, 'time' => null]);
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($relax));
        $row = $this->resultRow($relax);
        self::assertNotNull($row);
        self::assertNull($row['seconds_to_solve']);
    }

    public function testARoundMovedLaterKeepsItWaiting(): void
    {
        $id = $this->saveRoundHidden();
        $this->db()->executeStatement("UPDATE competition_round SET starts_at = starts_at + INTERVAL '5 days' WHERE id = :id", ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        $this->moveClockTo($this->clock()->now()->modify('+31 days'));

        self::assertSame(HiddenResultReleaseOutcome::StillWaiting, $this->release($id));
        self::assertNull($this->resultRow($id));
    }

    public function testARoundMovedEarlierReleasesAtItsNewStart(): void
    {
        $id = $this->saveRoundHidden();
        $this->db()->executeStatement("UPDATE competition_round SET starts_at = starts_at - INTERVAL '20 days' WHERE id = :id", ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        $this->moveClockTo($this->clock()->now()->modify('+11 days'));

        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($id));
    }

    public function testARoundGoneFallsBackToTheStoredTime(): void
    {
        $id = $this->saveRoundHidden();
        // What ON DELETE SET NULL leaves behind when the organiser deletes the round
        $this->db()->executeStatement('UPDATE hidden_result SET release_round_id = NULL WHERE id = :id', ['id' => $id]);

        $this->moveClockTo($this->clock()->now()->modify('+29 days'));
        self::assertSame(HiddenResultReleaseOutcome::StillWaiting, $this->release($id));

        $this->moveClockTo($this->clock()->now()->modify('+1 day +1 minute'));
        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($id));
    }

    public function testAResultAlreadySavedWithTheIdCountsAsShown(): void
    {
        $until = $this->inDays(1);
        $id = $this->saveHidden($until);
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        // The same add arrived already (a release whose answer was lost)
        $this->bus()->dispatch($this->addOf($id));

        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($id));
        self::assertNull($this->hiddenRow($id));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM puzzle_solving_time WHERE id = :id', ['id' => $id]));
    }

    public function testAFirstTryTakenMeanwhileNeedsTheOwnersLookAndTellsThem(): void
    {
        $until = $this->inDays(1);
        $id = $this->saveHidden($until, payloadOverrides: ['firstAttempt' => true]);

        // Meanwhile a first try of the same puzzle was saved the normal way
        $other = Uuid::uuid7()->toString();
        $this->bus()->dispatch($this->addOf($other, firstAttempt: true));
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        self::assertSame(HiddenResultReleaseOutcome::NeedsAttention, $this->release($id));
        $row = $this->hiddenRow($id);
        self::assertNotNull($row);
        self::assertSame('needs_attention', $row['status']);
        self::assertSame('first_try_taken', $row['failure']);
        self::assertNull($this->resultRow($id));
        self::assertSame(1, $this->rowCount(
            "SELECT COUNT(*) FROM notification WHERE type = 'HiddenResultNeedsAttention' AND target_hidden_result_id = :id",
            ['id' => $id],
        ));

        // Never tried again by itself
        self::assertSame(HiddenResultReleaseOutcome::Nothing, $this->release($id));

        // "Show it as not a first try": back to waiting without the tag, then shown
        $this->bus()->dispatch(new ShowHiddenResultAsNotFirstTry($id, PlayerFixture::PLAYER_REGULAR));
        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($id));
        $result = $this->resultRow($id);
        self::assertNotNull($result);
        self::assertFalse((bool) $result['first_attempt']);
        // The notification went with the row (ON DELETE CASCADE)
        self::assertSame(0, $this->rowCount("SELECT COUNT(*) FROM notification WHERE type = 'HiddenResultNeedsAttention' AND target_hidden_result_id = :id", ['id' => $id]));
    }

    public function testASecretPuzzleKeepsItWaiting(): void
    {
        $until = $this->inDays(1);
        $id = $this->saveHidden($until);
        // The puzzle became a secret (not yet approved) competition puzzle of somebody else meanwhile
        $this->db()->executeStatement("UPDATE puzzle SET hide_until = :later, approved = false, added_by_user_id = :other WHERE id = :id", [
            'other' => PlayerFixture::PLAYER_PRIVATE,
            'later' => $this->clock()->now()->modify('+10 days')->format('Y-m-d H:i:s'),
            'id' => PuzzleFixture::PUZZLE_1500_02,
        ]);
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        self::assertSame(HiddenResultReleaseOutcome::WaitingForReveal, $this->release($id));
        self::assertSame('waiting', $this->hiddenRow($id)['status'] ?? null);
        self::assertNull($this->resultRow($id));
    }

    public function testThePhotosAreReplayedAndThePrivateObjectsGo(): void
    {
        $until = $this->inDays(1);
        $stashed = self::getContainer()->get(PhotoStash::class)->keep($this->jpeg(), PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($stashed);
        $id = $this->saveHidden(
            $until,
            cover: $this->jpeg(),
            photoRefs: [ResultPhotoRef::form()->toString(), ResultPhotoRef::upload($stashed->token)->toString()],
        );
        $payload = $this->jsonOf($id);
        self::assertIsArray($payload['photos']);
        self::assertCount(1, $payload['photos']);
        self::assertIsArray($payload['cover']);
        self::assertIsArray($payload['photos'][0]);
        $privatePaths = [self::text($payload['cover']['path']), self::text($payload['photos'][0]['path'])];
        $this->moveClockTo($until->releaseAt->modify('+1 second'));

        self::assertSame(HiddenResultReleaseOutcome::Released, $this->release($id));

        self::assertNotNull($this->db()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $id]));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM result_photo WHERE puzzle_solving_time_id = :id', ['id' => $id]));

        $deletes = array_values(array_filter(
            $this->asyncTransport()->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof DeleteHiddenResultObjects,
        ));
        self::assertCount(1, $deletes);
        $message = $deletes[0]->getMessage();
        self::assertInstanceOf(DeleteHiddenResultObjects::class, $message);
        self::assertEqualsCanonicalizing($privatePaths, $message->paths);

        (self::getContainer()->get(DeleteHiddenResultObjectsHandler::class))($message);
        $filesystem = self::getContainer()->get(Filesystem::class);
        foreach ($privatePaths as $path) {
            self::assertFalse($filesystem->fileExists($path));
        }
    }

    private function release(string $id, bool $evenIfNotDue = false): mixed
    {
        $outcome = $this->bus()->dispatch(new ReleaseHiddenResult($id, $evenIfNotDue))->last(HandledStamp::class)?->getResult();
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();

        return $outcome;
    }

    private function saveRoundHidden(): string
    {
        $startsAt = $this->db()->fetchOne('SELECT starts_at FROM competition_round WHERE id = :id', ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);
        self::assertIsString($startsAt);
        $now = $this->clock()->now();

        return $this->saveHidden(HiddenUntil::ofRound(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, new DateTimeImmutable($startsAt, new \DateTimeZone('UTC')), $now));
    }

    private function addOf(string $id, bool $firstAttempt = false): AddPuzzleSolvingTime
    {
        return new AddPuzzleSolvingTime(
            timeId: Uuid::fromString($id),
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: PuzzleFixture::PUZZLE_1500_02,
            competitionId: null,
            time: '01:10:00',
            comment: 'Kept quiet until the event',
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: $firstAttempt,
            unboxed: false,
        );
    }
}
