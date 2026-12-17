<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ConfirmPuzzlePicture;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Query\GetPuzzlesNeedingImprovement;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\SeedsCropTrustAnalyses;
use SpeedPuzzling\Web\Value\PuzzleHistoryEntryKind;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzlePictureCheck;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Picture is fine" (docs/features/puzzles-needing-improvement.md "Check the picture"): the puzzle remembers the
 * confirmed picture, the decision log and the puzzle's history name the moderator, and a confirmation repeated changes
 * nothing.
 */
final class ConfirmPuzzlePictureHandlerTest extends KernelTestCase
{
    use SeedsCropTrustAnalyses;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1500_01;

    protected function setUp(): void
    {
        self::bootKernel();
        self::seedImageMarks(self::getContainer()->get(Connection::class));
    }

    public function testTheConfirmedPictureLeavesTheListAndTheHistoryNamesTheModerator(): void
    {
        self::assertTrue(self::getContainer()->get(GetPuzzlesNeedingImprovement::class)->hintForPuzzle(self::PUZZLE, true)?->wrongPicture);

        $this->confirm();
        $this->confirm();

        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE);
        self::assertSame(PuzzleImageFingerprint::of('improve-1500-01.jpg'), $puzzle->pictureConfirmedFingerprint);

        $decisions = self::getContainer()->get(EntityManagerInterface::class)->getRepository(PuzzleModerationDecision::class)
            ->findBy(['puzzleId' => Uuid::fromString(self::PUZZLE), 'action' => PuzzleModerationAction::PictureConfirmed]);
        self::assertCount(1, $decisions, 'confirming the same picture again logs nothing');
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $decisions[0]->decidedById?->toString());
        self::assertSame(['image' => 'improve-1500-01.jpg'], $decisions[0]->details);

        $history = self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(self::PUZZLE);
        self::assertSame(PuzzleHistoryEntryKind::PictureConfirmed, $history[0]->kind);

        self::assertFalse(self::getContainer()->get(GetPuzzlesNeedingImprovement::class)->hintForPuzzle(self::PUZZLE, true)?->wrongPicture);
    }

    /**
     * The picture may not show the puzzle AND is too small: each claim is confirmed on its own.
     */
    public function testConfirmingOneMarkLeavesTheOther(): void
    {
        self::seedCropTrust(self::getContainer()->get(Connection::class), self::PUZZLE, 'improve-1500-01.jpg', ['resolution' => ['low_resolution_artwork'], 'notThePicture' => true]);
        $query = self::getContainer()->get(GetPuzzlesNeedingImprovement::class);

        $this->confirm(PuzzlePictureCheck::GoodResolution);
        $this->confirm(PuzzlePictureCheck::GoodResolution);

        $hint = $query->hintForPuzzle(self::PUZZLE, true);
        self::assertNotNull($hint);
        self::assertFalse($hint->imageNeedsImprovement);
        self::assertTrue($hint->wrongPicture);

        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE);
        self::assertSame(PuzzleImageFingerprint::of('improve-1500-01.jpg'), $puzzle->pictureResolutionConfirmedFingerprint);
        self::assertNull($puzzle->pictureConfirmedFingerprint);

        $history = self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(self::PUZZLE);
        self::assertSame(PuzzleHistoryEntryKind::PictureResolutionConfirmed, $history[0]->kind);
        self::assertCount(1, array_filter($history, static fn ($entry): bool => $entry->kind === PuzzleHistoryEntryKind::PictureResolutionConfirmed));

        $this->confirm();
        self::assertTrue($query->hintForPuzzle(self::PUZZLE, true)?->isEmpty());
    }

    public function testAHiddenPictureCannotBeConfirmed(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET hide_image_until = '2099-01-01 00:00:00' WHERE id = :id",
            ['id' => self::PUZZLE],
        );

        try {
            $this->confirm();
            self::fail('A hidden picture must not be confirmed.');
        } catch (PuzzleNotFound) {
            // refused
        }

        self::assertNull(self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE)->pictureConfirmedFingerprint);
    }

    private function confirm(PuzzlePictureCheck $check = PuzzlePictureCheck::ShowsPuzzle): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ConfirmPuzzlePicture(
            puzzleId: self::PUZZLE,
            moderatorId: PlayerFixture::PLAYER_ADMIN,
            check: $check,
        ));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }
}
