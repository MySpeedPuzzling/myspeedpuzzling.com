<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleEmbedding;
use SpeedPuzzling\Web\Query\GetNearestPuzzleEmbeddings;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\NearestPuzzleEmbedding;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Siglip2Payloads;
use SpeedPuzzling\Web\Value\ImageAnalyzer;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Nearest artwork by cosine distance - in the right order, the puzzle itself left out, and never a puzzle a public
 * listing may not show (secret, picture hidden, unapproved) nor an embedding of an older picture.
 */
final class GetNearestPuzzleEmbeddingsTest extends KernelTestCase
{
    private const string SOURCE = PuzzleFixture::PUZZLE_500_01;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);

        // Direction (1, 0) is the source's; the others at a growing angle
        $this->seed(self::SOURCE, [1.0, 0.0]);
        $this->seed(PuzzleFixture::PUZZLE_500_02, [1.0, 0.25]);
        $this->seed(PuzzleFixture::PUZZLE_500_03, [1.0, 1.0]);
        $this->seed(PuzzleFixture::PUZZLE_1000_01, [0.0, 1.0]);
        $this->seed(PuzzleFixture::PUZZLE_1000_02, [-1.0, 0.0]);
        // Identical to the source, yet none may show: a secret puzzle, a hidden picture, an unapproved puzzle, an older
        // picture, and the full-picture analyzer
        $this->seed(PuzzleFixture::PUZZLE_500_05, [1.0, 0.0]);
        $this->seed(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [1.0, 0.0]);
        $this->seed(PuzzleFixture::PUZZLE_UNAPPROVED, [1.0, 0.0]);
        $this->seed(PuzzleFixture::PUZZLE_1000_03, [1.0, 0.0], fingerprintOf: 'an-older-picture.jpg');
        $this->seed(PuzzleFixture::PUZZLE_1000_04, [1.0, 0.0], analyzer: ImageAnalyzer::EmbedSiglip2Full);

        $this->database->executeStatement("UPDATE puzzle SET hide_until = '2099-12-31' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_05]);
    }

    public function testNearestFirstWithoutThePuzzleItselfAndWithoutWhatMustNotShow(): void
    {
        $nearest = $this->query()->toPuzzle(self::SOURCE, 10);

        self::assertSame(
            [PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02],
            array_map(static fn (NearestPuzzleEmbedding $row): string => $row->puzzleId, $nearest),
        );
        self::assertEqualsWithDelta(1 - 1 / sqrt(1.0625), $nearest[0]->distance, 1e-4);
        self::assertEqualsWithDelta(1 - 1 / sqrt(2), $nearest[1]->distance, 1e-4);
        self::assertEqualsWithDelta(1.0, $nearest[2]->distance, 1e-4);
        self::assertEqualsWithDelta(2.0, $nearest[3]->distance, 1e-4);
    }

    public function testLimit(): void
    {
        self::assertCount(2, $this->query()->toPuzzle(self::SOURCE, 2));
    }

    public function testAPuzzleThatMayNotShowHasNoNeighbours(): void
    {
        self::assertSame([], $this->query()->toPuzzle(PuzzleFixture::PUZZLE_500_05, 10));
        self::assertSame([], $this->query()->toPuzzle(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, 10));
        self::assertSame([], $this->query()->toPuzzle(PuzzleFixture::PUZZLE_UNAPPROVED, 10));
        self::assertSame([], $this->query()->toPuzzle(PuzzleFixture::PUZZLE_1000_03, 10));
        self::assertSame([], $this->query()->toPuzzle('not-a-uuid', 10));
    }

    private function query(): GetNearestPuzzleEmbeddings
    {
        return self::getContainer()->get(GetNearestPuzzleEmbeddings::class);
    }

    /**
     * @param list<float> $leading
     */
    private function seed(string $puzzleId, array $leading, null|string $fingerprintOf = null, ImageAnalyzer $analyzer = ImageAnalyzer::EmbedSiglip2): void
    {
        $image = 'nearest-' . $puzzleId . '.jpg';
        $this->database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => $image, 'id' => $puzzleId]);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new PuzzleEmbedding(
            id: Uuid::uuid7(),
            puzzle: self::getContainer()->get(PuzzleRepository::class)->get($puzzleId),
            analyzer: $analyzer,
            analyzerVersion: '1.0.0',
            imageFingerprint: PuzzleImageFingerprint::of($fingerprintOf ?? $image),
            embedding: Siglip2Payloads::vector($leading),
            updatedAt: new \DateTimeImmutable('2026-10-14 12:00:00'),
        ));
        $entityManager->flush();
    }
}
