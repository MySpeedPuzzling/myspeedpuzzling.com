<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use SpeedPuzzling\Web\Message\BackfillPuzzleEmbeddings;
use SpeedPuzzling\Web\Message\RecordPuzzleImageAnalyses;
use SpeedPuzzling\Web\Message\RecordPuzzleImageAnalysis;
use SpeedPuzzling\Web\MessageHandler\BackfillPuzzleEmbeddingsHandler;
use SpeedPuzzling\Web\Repository\PuzzleEmbeddingRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Siglip2Payloads;
use SpeedPuzzling\Web\Value\ImageAnalyzer;
use SpeedPuzzling\Web\Value\PuzzleImageAnalysisInput;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * puzzle_embedding mirrors the stored SigLIP 2 analyses: the intake writes the row with the analysis (created, replaced
 * by a newer version or picture, deleted when the vector is unusable), the backfill fills what is missing and drops
 * rows of an older picture.
 */
final class PuzzleEmbeddingSyncTest extends KernelTestCase
{
    private const string IMAGE = 'embedding-test-500-01.jpg';

    private const string NEW_IMAGE = 'embedding-test-500-01-new.jpg';

    private const string OTHER_IMAGE = 'embedding-test-500-02.jpg';

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => self::IMAGE, 'id' => PuzzleFixture::PUZZLE_500_01]);
        $this->database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => self::OTHER_IMAGE, 'id' => PuzzleFixture::PUZZLE_500_02]);
    }

    public function testStoringAnEmbeddingAnalysisCreatesTheRowAndANewerVersionReplacesIt(): void
    {
        $this->dispatch(new RecordPuzzleImageAnalysis(self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0, 0.5])));

        $row = $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2);
        self::assertSame('1.0.0', $row['analyzer_version']);
        self::assertSame(PuzzleImageFingerprint::of(self::IMAGE), $row['image_fingerprint']);
        self::assertStringStartsWith('[1,0.5,0,', $row['embedding']);
        self::assertSame('2026-10-14 12:00:00', $row['updated_at']);

        $this->dispatch(new RecordPuzzleImageAnalysis(self::input(ImageAnalyzer::EmbedSiglip2, '1.1.0', [-1.0, 0.25])));

        self::assertSame(1, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
        $row = $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2);
        self::assertSame('1.1.0', $row['analyzer_version']);
        self::assertStringStartsWith('[-1,0.25,0,', $row['embedding']);

        $embedding = self::getContainer()->get(PuzzleEmbeddingRepository::class)->findOne(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2);
        self::assertNotNull($embedding);
        self::assertSame(Siglip2Payloads::vector([-1.0, 0.25]), $embedding->embedding);
    }

    public function testARePushOfTheSameVersionAndPictureWithAnotherVectorReplacesIt(): void
    {
        $this->dispatch(new RecordPuzzleImageAnalysis(self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0])));
        // e.g. the artwork crop moved: same analyzer version, same picture, another vector
        $this->dispatch(new RecordPuzzleImageAnalysis(self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [0.25, -1.0])));

        self::assertSame(1, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
        self::assertStringStartsWith('[0.25,-1,0,', $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2)['embedding']);
    }

    public function testARePushOfTheSameVersionWithAnUnusableVectorDeletesTheRow(): void
    {
        $this->dispatch(new RecordPuzzleImageAnalysis(self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0])));
        $this->captureLogs();

        $this->dispatch(new RecordPuzzleImageAnalysis(new PuzzleImageAnalysisInput(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2, '1.0.0', PuzzleImageFingerprint::of(self::IMAGE), null, Siglip2Payloads::result([], 1152))));

        self::assertSame(0, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
    }

    public function testTheFullPictureHasItsOwnRowAndOtherAnalyzersNone(): void
    {
        $this->dispatch(new RecordPuzzleImageAnalyses([
            self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0]),
            self::input(ImageAnalyzer::EmbedSiglip2Full, '1.0.0', [0.5]),
            new PuzzleImageAnalysisInput(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::Colors, 'v1', PuzzleImageFingerprint::of(self::IMAGE), null, ['palette' => []]),
        ]));

        self::assertSame(2, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
        self::assertStringStartsWith('[0.5,0,', $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2Full)['embedding']);
    }

    public function testTheSamePuzzleTwiceInABatchEndsWithTheLaterVector(): void
    {
        $this->dispatch(new RecordPuzzleImageAnalyses([
            self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0]),
            self::input(ImageAnalyzer::EmbedSiglip2, '1.0.1', [0.25]),
        ]));

        self::assertSame(1, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame('1.0.1', $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2)['analyzer_version']);
    }

    public function testANewPictureLeavesTheOldRowStaleUntilItsAnalysisReplacesIt(): void
    {
        $this->dispatch(new RecordPuzzleImageAnalysis(self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0])));
        $this->changeImage(PuzzleFixture::PUZZLE_500_01, self::NEW_IMAGE);

        // Kept as it was: its fingerprint names the old picture, so every reader (and the backfill) sees it is stale
        self::assertSame(PuzzleImageFingerprint::of(self::IMAGE), $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2)['image_fingerprint']);

        $this->dispatch(new RecordPuzzleImageAnalysis(self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [0.5], self::NEW_IMAGE)));

        self::assertSame(1, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
        $row = $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2);
        self::assertSame(PuzzleImageFingerprint::of(self::NEW_IMAGE), $row['image_fingerprint']);
        self::assertStringStartsWith('[0.5,0,', $row['embedding']);
    }

    public function testAnUnusableVectorIsLoggedAndLeavesNoRowWhileTheAnalysisIsStored(): void
    {
        $this->dispatch(new RecordPuzzleImageAnalysis(self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0])));
        $logs = $this->captureLogs();

        $input = new PuzzleImageAnalysisInput(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2, '2.0.0', PuzzleImageFingerprint::of(self::IMAGE), null, Siglip2Payloads::result([1.0], 768));
        $this->dispatch(new RecordPuzzleImageAnalysis($input));

        self::assertSame(0, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame('2.0.0', $this->database->fetchOne("SELECT analyzer_version FROM puzzle_image_analysis WHERE puzzle_id = :id AND analyzer = 'embed_siglip2'", ['id' => PuzzleFixture::PUZZLE_500_01]));
        self::assertTrue($logs->hasWarningThatContains('Puzzle embedding skipped'));
    }

    public function testTheBackfillFillsWhatIsMissingDropsStaleRowsAndIsIdempotent(): void
    {
        // Analyses stored before the table existed: as the intake left them, then their rows taken away
        $this->dispatch(new RecordPuzzleImageAnalyses([
            self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0]),
            self::input(ImageAnalyzer::EmbedSiglip2Full, '1.0.0', [0.5]),
            new PuzzleImageAnalysisInput(PuzzleFixture::PUZZLE_500_02, ImageAnalyzer::EmbedSiglip2, '1.0.0', PuzzleImageFingerprint::of(self::OTHER_IMAGE), null, Siglip2Payloads::result([0.25])),
        ]));
        $this->database->executeStatement('DELETE FROM puzzle_embedding WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]);
        // PUZZLE_500_02 got a new picture: its analysis and row describe the old one
        $this->changeImage(PuzzleFixture::PUZZLE_500_02, self::NEW_IMAGE);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $synced = $this->backfill();

        self::assertSame(3, $synced);
        self::assertSame(2, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame(0, $this->rowsOf(PuzzleFixture::PUZZLE_500_02));
        self::assertStringStartsWith('[1,0,', $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2)['embedding']);

        $updatedAt = $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2)['updated_at'];
        self::assertSame(0, $this->backfill());
        self::assertSame($updatedAt, $this->row(PuzzleFixture::PUZZLE_500_01, ImageAnalyzer::EmbedSiglip2)['updated_at']);
    }

    public function testTheBackfillWalksEveryBatch(): void
    {
        $this->dispatch(new RecordPuzzleImageAnalyses([
            self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0]),
            new PuzzleImageAnalysisInput(PuzzleFixture::PUZZLE_500_02, ImageAnalyzer::EmbedSiglip2, '1.0.0', PuzzleImageFingerprint::of(self::OTHER_IMAGE), null, Siglip2Payloads::result([0.25])),
        ]));
        $this->database->executeStatement('DELETE FROM puzzle_embedding');
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame(2, $this->backfill(batchSize: 1));
        self::assertSame(1, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame(1, $this->rowsOf(PuzzleFixture::PUZZLE_500_02));
    }

    public function testTheBackfillLeavesAHiddenPuzzleAlone(): void
    {
        $this->dispatch(new RecordPuzzleImageAnalysis(self::input(ImageAnalyzer::EmbedSiglip2, '1.0.0', [1.0])));
        $this->database->executeStatement('DELETE FROM puzzle_embedding');
        // Hidden after its analysis was stored (the intake would refuse a new one now)
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-12-31' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_01]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame(0, $this->backfill());
        self::assertSame(0, $this->rowsOf(PuzzleFixture::PUZZLE_500_01));
    }

    private function backfill(int $batchSize = BackfillPuzzleEmbeddings::DEFAULT_BATCH_SIZE): int
    {
        return self::getContainer()->get(BackfillPuzzleEmbeddingsHandler::class)(new BackfillPuzzleEmbeddings($batchSize));
    }

    /**
     * @param list<float> $leading
     */
    private static function input(ImageAnalyzer $analyzer, string $version, array $leading, string $image = self::IMAGE): PuzzleImageAnalysisInput
    {
        return new PuzzleImageAnalysisInput(PuzzleFixture::PUZZLE_500_01, $analyzer, $version, PuzzleImageFingerprint::of($image), null, Siglip2Payloads::result($leading));
    }

    private function changeImage(string $puzzleId, string $image): void
    {
        $this->database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => $image, 'id' => $puzzleId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    private function rowsOf(string $puzzleId): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM puzzle_embedding WHERE puzzle_id = :id', ['id' => $puzzleId]);
        assert(is_int($count));

        return $count;
    }

    /**
     * @return array{analyzer_version: string, image_fingerprint: string, embedding: string, updated_at: string}
     */
    private function row(string $puzzleId, ImageAnalyzer $analyzer): array
    {
        $row = $this->database->fetchAssociative(
            'SELECT analyzer_version, image_fingerprint, embedding::text AS embedding, updated_at FROM puzzle_embedding WHERE puzzle_id = :id AND analyzer = :analyzer',
            ['id' => $puzzleId, 'analyzer' => $analyzer->value],
        );
        self::assertIsArray($row);

        /** @var array{analyzer_version: string, image_fingerprint: string, embedding: string, updated_at: string} $row */
        return $row;
    }

    private function captureLogs(): TestHandler
    {
        $handler = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($handler);

        return $handler;
    }
}
