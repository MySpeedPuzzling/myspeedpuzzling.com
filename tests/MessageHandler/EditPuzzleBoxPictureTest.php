<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleImageNotRestorable;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\EditPuzzle;
use SpeedPuzzling\Web\Message\UseEarlierPictureAsBoxPicture;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\PuzzleHistoryEntry;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\BoxPictureChange;
use SpeedPuzzling\Web\Value\PuzzleImageChoice;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A moderator gives a puzzle a box picture, another one or none, and brings an earlier picture back as the box picture
 * (docs/features/puzzle-pictures.md) - against the real table with its one-box index.
 */
final class EditPuzzleBoxPictureTest extends KernelTestCase
{
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_01;
    private const string MAIN = 'main-picture-500-0a1b2c3d.jpg';

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->database = $container->get(Connection::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->filesystem = $container->get(Filesystem::class);
        $this->mainPicture(self::MAIN);
    }

    public function testABoxPictureIsAddedReplacedInItsRowAndRemoved(): void
    {
        $this->edit(BoxPictureChange::upload(PuzzlePictureSeeding::photo(), ''));

        [$added] = $this->rows();
        self::assertSame('box', $added['kind']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $added['path'], 'the name says nothing about the puzzle');
        self::assertTrue($this->filesystem->fileExists($added['path']));
        self::assertSame(self::MAIN, $this->mainPictureNow());
        self::assertSame([$added['path'] => true], $this->references()->referencedAmong([$added['path']]));

        // The unique index allows one box per puzzle at every moment of the flush
        $this->edit(BoxPictureChange::upload(PuzzlePictureSeeding::photo(), $added['path']));

        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertSame($added['id'], $rows[0]['id']);
        self::assertNotSame($added['path'], $rows[0]['path']);
        self::assertTrue($this->filesystem->fileExists($added['path']), 'the history still shows the old one');
        self::assertSame([$added['path'] => true], $this->references()->neededByHistoryAmong([$added['path']]));

        $this->edit(BoxPictureChange::remove($rows[0]['path']));

        self::assertSame([], $this->rows());
        self::assertTrue($this->filesystem->fileExists($rows[0]['path']));

        $changes = array_map(static fn (PuzzleModerationDecision $decision): array => [
            self::boxImage($decision, 'before'),
            self::boxImage($decision, 'after'),
        ], $this->decisions());
        self::assertSame([[null, $added['path']], [$added['path'], $rows[0]['path']], [$rows[0]['path'], null]], $changes);
    }

    public function testAnEditThatLeavesTheBoxPictureAloneDoesNotNameIt(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, 'kept.jpg');

        $this->edit(null, name: 'Another name');

        self::assertSame(['kept.jpg'], array_column($this->rows(), 'path'));
        [$decision] = $this->decisions();
        self::assertIsArray($decision->details);
        self::assertIsArray($decision->details['before']);
        self::assertArrayNotHasKey('boxImage', $decision->details['before']);
    }

    public function testABoxPictureSomebodyElseChangedMeanwhileStaysAndNothingIsSaved(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, 'theirs.jpg');

        foreach ([BoxPictureChange::upload(PuzzlePictureSeeding::photo(), ''), BoxPictureChange::remove('the-one-before.jpg')] as $change) {
            try {
                $this->edit($change, name: 'Typed name');
                self::fail('The form showed another box picture');
            } catch (BoxPictureChangedMeanwhile) {
                $this->entityManager->clear();
            }
        }

        self::assertSame(['theirs.jpg'], array_column($this->rows(), 'path'));
        self::assertSame('Puzzle 1', self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE)->name);
        self::assertSame([], $this->decisions());
    }

    public function testNoBoxPictureIsAddedWhileTheMainOneIsHiddenButOneIsTakenAway(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, 'before-the-event.jpg');
        $this->database->executeStatement('UPDATE puzzle SET hide_image_until = :until WHERE id = :id', [
            'until' => TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'),
            'id' => self::PUZZLE,
        ]);
        $this->entityManager->clear();

        try {
            $this->edit(BoxPictureChange::upload(PuzzlePictureSeeding::photo()));
            self::fail('A box says what the picture is');
        } catch (PuzzleIsStillSecret) {
            $this->entityManager->clear();
        }

        self::assertSame(['before-the-event.jpg'], array_column($this->rows(), 'path'));

        $this->edit(BoxPictureChange::remove());
        self::assertSame([], $this->rows());
    }

    public function testAPhotoOfTheBoxIsTheMainPictureOfAPuzzleWithoutAny(): void
    {
        $this->mainPicture(null);

        $this->edit(BoxPictureChange::upload(PuzzlePictureSeeding::photo(), ''));

        self::assertSame([], $this->rows());
        $main = $this->mainPictureNow();
        self::assertNotNull($main);
        self::assertTrue($this->filesystem->fileExists($main));
        [$decision] = $this->decisions();
        self::assertSame(PuzzleImageChoice::Upload->value, $decision->details['image'] ?? null);
    }

    public function testAnEarlierMainPictureComesBackAsTheBoxPicture(): void
    {
        $this->filesystem->write(self::MAIN, 'a photo of the box');
        $this->edit(null, image: PuzzleImageChoice::Upload);
        $main = $this->mainPictureNow();
        self::assertNotSame(self::MAIN, $main);
        $line = $this->historyLine(static fn (PuzzleHistoryEntry $entry): bool => $entry->previousImage === self::MAIN);

        $this->useAsBoxPicture($line);

        [$box] = $this->rows();
        self::assertSame('box', $box['kind']);
        self::assertNotSame(self::MAIN, $box['path'], 'a copy under a new name');
        self::assertSame('a photo of the box', $this->filesystem->read($box['path']));
        self::assertSame($main, $this->mainPictureNow(), 'the main picture stays');

        // Removed, then back again from its own line
        $this->edit(BoxPictureChange::remove($box['path']));
        $removal = $this->historyLine(static fn (PuzzleHistoryEntry $entry): bool => $entry->previousBoxImage === $box['path']);
        $this->useAsBoxPicture($removal, wasBoxPicture: true);

        [$again] = $this->rows();
        self::assertSame('a photo of the box', $this->filesystem->read($again['path']));

        // A line that replaced no box picture gives none
        $this->expectException(PuzzleImageNotRestorable::class);
        $this->useAsBoxPicture($line, wasBoxPicture: true);
    }

    public function testAPictureStaysWhenTheAccountOfWhoAddedItIsDeleted(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, 'added-by-a-player.jpg', addedBy: PlayerFixture::PLAYER_WITH_FAVORITES);

        $this->messageBus->dispatch(new DeletePlayer(PlayerFixture::PLAYER_WITH_FAVORITES));

        self::assertSame(['added-by-a-player.jpg'], array_column($this->rows(), 'path'));
        self::assertNull($this->database->fetchOne("SELECT added_by_id FROM puzzle_picture WHERE path = 'added-by-a-player.jpg'"));
    }

    private function edit(null|BoxPictureChange $boxPicture, null|string $name = null, PuzzleImageChoice $image = PuzzleImageChoice::Keep): void
    {
        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE);
        $values = new PuzzleRecordValues(
            name: $name ?? $puzzle->name,
            nameLanguage: $puzzle->nameLanguage,
            alternativeNames: $puzzle->alternativeNames(),
            manufacturerId: $puzzle->manufacturer?->id->toString(),
            piecesCount: $puzzle->piecesCount,
            eans: $puzzle->eans(),
            brandCodes: $puzzle->brandCodes(),
            image: $image,
            uploadedImage: $image === PuzzleImageChoice::Upload ? PuzzlePictureSeeding::photo() : null,
            boxPicture: $boxPicture,
        );

        $this->messageBus->dispatch(new EditPuzzle(self::PUZZLE, PlayerFixture::PLAYER_ADMIN, $values));
        $this->entityManager->clear();
    }

    private function useAsBoxPicture(string $decisionId, bool $wasBoxPicture = false): void
    {
        $this->messageBus->dispatch(new UseEarlierPictureAsBoxPicture(self::PUZZLE, $decisionId, PlayerFixture::PLAYER_ADMIN, $wasBoxPicture));
        $this->entityManager->clear();
    }

    /**
     * @param callable(PuzzleHistoryEntry): bool $is
     */
    private function historyLine(callable $is): string
    {
        foreach (self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(self::PUZZLE) as $entry) {
            if ($is($entry)) {
                return $entry->decisionId ?? self::fail('The line has no decision');
            }
        }

        self::fail('The history has no such line');
    }

    private function mainPicture(null|string $path): void
    {
        $this->database->executeStatement('UPDATE puzzle SET image = :image, hide_until = NULL, hide_image_until = NULL WHERE id = :id', ['image' => $path, 'id' => self::PUZZLE]);
        $this->entityManager->clear();
    }

    private function mainPictureNow(): null|string
    {
        return self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE)->image;
    }

    /**
     * @return list<array{id: string, puzzle: string, kind: string, path: string, position: int}>
     */
    private function rows(): array
    {
        return PuzzlePictureSeeding::rows($this->database, self::PUZZLE);
    }

    private function references(): GetStoredFileReferences
    {
        return self::getContainer()->get(GetStoredFileReferences::class);
    }

    /**
     * @return list<PuzzleModerationDecision> the oldest first
     */
    private function decisions(): array
    {
        return $this->entityManager->getRepository(PuzzleModerationDecision::class)->findBy([
            'puzzleId' => Uuid::fromString(self::PUZZLE),
            'action' => PuzzleModerationAction::PuzzleEdited,
        ], ['id' => 'ASC']);
    }

    private static function boxImage(PuzzleModerationDecision $decision, string $when): mixed
    {
        self::assertIsArray($decision->details);
        self::assertIsArray($decision->details[$when]);
        self::assertArrayHasKey('boxImage', $decision->details[$when]);

        return $decision->details[$when]['boxImage'];
    }
}
