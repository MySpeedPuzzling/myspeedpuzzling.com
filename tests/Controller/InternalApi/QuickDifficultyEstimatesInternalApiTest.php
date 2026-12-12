<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\InternalApi;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Siglip2Payloads;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * docs/features/internal-api.md, "Puzzle difficulty labels and estimates" + image-pipeline.md "lily": the puzzles
 * missing an estimate of their current picture, `onlyIfMissing` (a quick estimate never replaces the nightly model's)
 * and the image pipeline's scoped token (INTERNAL_API_VISION_TOKEN): only its routes, only `embed_siglip2_full`, every
 * estimate push only-if-missing.
 */
final class QuickDifficultyEstimatesInternalApiTest extends WebTestCase
{
    use InternalApiRequests;

    private const string VISION_TOKEN = 'test-internal-api-vision-token';

    private const string MISSING = '/internal-api/puzzle-difficulty-estimates/missing';

    private const array IMAGES = [
        PuzzleFixture::PUZZLE_500_01 => 'box-500-01-018d0003-eeee0001.jpg',
        PuzzleFixture::PUZZLE_500_02 => 'box-500-02-018d0003-eeee0002.jpg',
        PuzzleFixture::PUZZLE_500_03 => 'box-500-03-018d0003-eeee0003.jpg',
        PuzzleFixture::PUZZLE_HIDDEN_IMAGE => 'fedcba9876543210fedcba9876543211.jpg',
    ];

    public function testListsThePuzzlesWithoutAnEstimateOfTheirCurrentPictureWithLabelAndAnalyses(): void
    {
        $browser = self::createClient();
        $this->giveImages();

        // 500_01: estimated for its current picture - not listed; 500_02: an estimate of an older picture - listed
        self::callInternalApi($browser, 'PUT', '/internal-api/puzzle-difficulty-estimates', ['items' => [
            self::estimate(PuzzleFixture::PUZZLE_500_01),
        ]]);
        self::assertResponseIsSuccessful();
        $this->database()->executeStatement(
            "INSERT INTO puzzle_difficulty_estimate (puzzle_id, model, model_version, log_difficulty, log_p10, log_p90, out_of_fold, training_size, image_fingerprint, computed_at, received_at)
             VALUES (:id, 'ridge-siglip2-dinov2', '1.3.0', 0.1, -0.2, 0.3, true, 100, 'an-older-picture', " . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')',
            ['id' => PuzzleFixture::PUZZLE_500_02],
        );
        $this->difficulty(PuzzleFixture::PUZZLE_500_02, sampleSize: 3, sumLogIndices: -0.3);

        self::callInternalApi($browser, 'POST', '/internal-api/puzzle-image-analyses', ['items' => [
            self::analysis(PuzzleFixture::PUZZLE_500_02, 'embed_siglip2_full'),
            self::analysis(PuzzleFixture::PUZZLE_500_02, 'embed_siglip2'),
        ]]);
        self::assertResponseIsSuccessful();

        $listed = [];
        $after = null;
        $pages = 0;

        do {
            $page = self::callInternalApi($browser, 'GET', self::MISSING . '?limit=50&analyses=embed_siglip2_full,artwork' . ($after !== null ? '&after=' . $after : ''));
            self::assertResponseIsSuccessful();
            self::assertIsArray($page['puzzles']);

            foreach ($page['puzzles'] as $puzzle) {
                self::assertIsArray($puzzle);
                self::assertIsString($puzzle['puzzleId']);
                $listed[$puzzle['puzzleId']] = $puzzle;
            }

            $after = $page['nextCursor'];
            $pages++;
        } while (is_string($after) && $pages < 50);

        self::assertArrayNotHasKey(PuzzleFixture::PUZZLE_500_01, $listed, 'estimated for its current picture');
        self::assertArrayNotHasKey(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, $listed, 'a secret picture is never listed');
        self::assertArrayNotHasKey(CompetitionApiFixture::PUZZLE_PLATFORM_HIDDEN, $listed);
        self::assertArrayHasKey(PuzzleFixture::PUZZLE_500_03, $listed, 'no estimate at all');
        self::assertArrayHasKey(PuzzleFixture::PUZZLE_500_02, $listed, 'an estimate of an older picture only');
        self::assertSame(array_keys($listed), self::sorted(array_keys($listed)), 'in puzzle id order');

        $item = $listed[PuzzleFixture::PUZZLE_500_02];
        self::assertSame(PuzzleImageFingerprint::of(self::IMAGES[PuzzleFixture::PUZZLE_500_02]), $item['imageFingerprint']);
        self::assertSame(500, $item['piecesCount']);
        self::assertIsArray($item['label']);
        self::assertSame(3, $item['label']['indexCount']);
        self::assertEqualsWithDelta(-0.1, $item['label']['logDifficulty'], 0.000001);
        self::assertIsArray($item['analyses']);
        self::assertSame(['embed_siglip2_full'], array_keys($item['analyses']), 'only the analyzers asked for');
        self::assertIsArray($item['analyses']['embed_siglip2_full']);
        self::assertSame('1.0.0+so400m-14-384', $item['analyses']['embed_siglip2_full']['analyzerVersion']);
        self::assertIsArray($item['analyses']['embed_siglip2_full']['result']);
        self::assertSame(1152, $item['analyses']['embed_siglip2_full']['result']['dim']);

        self::assertSame([], $listed[PuzzleFixture::PUZZLE_500_03]['analyses']);

        $answer = self::callInternalApi($browser, 'GET', self::MISSING . '?limit=501&after=nope&analyses=nope&x=1');
        self::assertResponseStatusCodeSame(400);
        self::assertIsArray($answer['errors']);
        self::assertSame(['after', 'analyses', 'limit', 'x'], self::sorted(array_map(strval(...), array_keys($answer['errors']))));
    }

    public function testOnlyIfMissingKeepsAnEstimateOfTheSamePictureAndReplacesAnOlderPictures(): void
    {
        $browser = self::createClient();
        $this->giveImages();

        self::callInternalApi($browser, 'PUT', '/internal-api/puzzle-difficulty-estimates', ['items' => [self::estimate(PuzzleFixture::PUZZLE_500_01)]]);
        self::assertResponseIsSuccessful();
        $this->database()->executeStatement(
            "UPDATE puzzle_difficulty_estimate SET image_fingerprint = 'an-older-picture' WHERE puzzle_id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_01],
        );
        self::callInternalApi($browser, 'PUT', '/internal-api/puzzle-difficulty-estimates', ['items' => [self::estimate(PuzzleFixture::PUZZLE_500_02)]]);

        $answer = self::callInternalApi($browser, 'PUT', '/internal-api/puzzle-difficulty-estimates', ['items' => [
            self::quick(PuzzleFixture::PUZZLE_500_01) + ['onlyIfMissing' => true],
            self::quick(PuzzleFixture::PUZZLE_500_02) + ['onlyIfMissing' => true],
            self::quick(PuzzleFixture::PUZZLE_500_03) + ['onlyIfMissing' => true],
            self::quick(PuzzleFixture::PUZZLE_500_04) + ['onlyIfMissing' => 'yes'],
        ]]);
        self::assertResponseIsSuccessful();
        self::assertSame(['stored' => 2, 'stale_fingerprint' => 0, 'hidden' => 0, 'unknown_puzzle' => 0, 'already_estimated' => 1, 'invalid' => 1], $answer['counts']);
        self::assertIsArray($answer['items']);
        self::assertSame(
            ['stored', 'already_estimated', 'stored', 'invalid'],
            array_map(static fn (mixed $item): mixed => is_array($item) ? $item['status'] : null, $answer['items']),
        );

        self::assertSame('ridge-siglip2-full', $this->modelOf(PuzzleFixture::PUZZLE_500_01), 'an older picture\'s estimate is replaced');
        self::assertSame('ridge-siglip2-dinov2', $this->modelOf(PuzzleFixture::PUZZLE_500_02), 'the nightly model\'s estimate stays');
        self::assertSame('ridge-siglip2-full', $this->modelOf(PuzzleFixture::PUZZLE_500_03));

        // Without the flag (the nightly derive) the nightly model replaces a quick estimate as before
        self::callInternalApi($browser, 'PUT', '/internal-api/puzzle-difficulty-estimates', ['items' => [self::estimate(PuzzleFixture::PUZZLE_500_03)]]);
        self::assertSame('ridge-siglip2-dinov2', $this->modelOf(PuzzleFixture::PUZZLE_500_03));
    }

    public function testTheVisionTokenOpensOnlyItsRoutes(): void
    {
        $browser = self::createClient();
        $this->giveImages();

        foreach (
            [
                ['GET', self::MISSING],
                ['GET', '/internal-api/puzzle-images?limit=1'],
                ['GET', '/internal-api/puzzle-image-analyses?analyzer=embed_siglip2_full&limit=1'],
                ['GET', '/internal-api/puzzle-difficulty-labels?limit=1'],
                ['GET', '/internal-api/puzzle-difficulty-estimates/model'],
            ] as [$method, $uri]
        ) {
            self::callInternalApi($browser, $method, $uri, token: self::VISION_TOKEN);
            self::assertResponseIsSuccessful("$method $uri");
        }

        foreach (
            [
                ['POST', '/internal-api/puzzle-difficulty-estimates/model', ['model' => 'x']],
                ['GET', '/internal-api/puzzles/' . PuzzleFixture::PUZZLE_500_01 . '/image-analysis', null],
                ['PUT', '/internal-api/puzzles/' . PuzzleFixture::PUZZLE_500_01 . '/image-analysis/embed_siglip2_full', ['result' => []]],
                ['POST', '/internal-api/feature-requests/018d0000-0000-0000-0000-000000000001/mark-in-progress', []],
                ['GET', '/internal-api/ai/exports/solves', null],
                ['GET', '/internal-api/competitions', null],
            ] as [$method, $uri, $body]
        ) {
            self::callInternalApi($browser, $method, $uri, $body, token: self::VISION_TOKEN);
            self::assertResponseStatusCodeSame(401, "$method $uri");
        }
    }

    public function testTheVisionTokenStoresAndClaimsOnlyTheWholePictureEmbedding(): void
    {
        $browser = self::createClient();
        $this->giveImages();

        $answer = self::callInternalApi($browser, 'POST', '/internal-api/puzzle-image-analyses', ['items' => [
            self::analysis(PuzzleFixture::PUZZLE_500_01, 'embed_siglip2_full'),
            self::analysis(PuzzleFixture::PUZZLE_500_02, 'embed_siglip2'),
        ]], token: self::VISION_TOKEN);
        self::assertResponseIsSuccessful();
        self::assertIsArray($answer['items']);
        self::assertSame(['stored', 'invalid'], array_map(static fn (mixed $item): mixed => is_array($item) ? $item['status'] : null, $answer['items']));
        self::assertIsArray($answer['items'][1]);
        self::assertIsArray($answer['items'][1]['errors']);
        self::assertArrayHasKey('analyzer', $answer['items'][1]['errors']);

        self::callInternalApi($browser, 'POST', '/internal-api/puzzle-image-claims', [
            'analyzer' => 'embed_siglip2_full', 'version' => '1.0.0+so400m-14-384', 'worker' => 'lily-lily', 'limit' => 1,
        ], token: self::VISION_TOKEN);
        self::assertResponseIsSuccessful();

        $answer = self::callInternalApi($browser, 'POST', '/internal-api/puzzle-image-claims', [
            'analyzer' => 'describe', 'version' => '1.1.0+qwen35-9b-4bit', 'worker' => 'lily-lily', 'limit' => 1,
        ], token: self::VISION_TOKEN);
        self::assertResponseStatusCodeSame(400);
        self::assertIsArray($answer['errors']);
        self::assertArrayHasKey('analyzer', $answer['errors']);

        self::callInternalApi($browser, 'POST', '/internal-api/puzzle-image-claims/release', ['worker' => 'lily-lily'], token: self::VISION_TOKEN);
        self::assertResponseIsSuccessful();
    }

    public function testEveryEstimateOfTheVisionTokenIsOnlyIfMissing(): void
    {
        $browser = self::createClient();
        $this->giveImages();

        self::callInternalApi($browser, 'PUT', '/internal-api/puzzle-difficulty-estimates', ['items' => [self::estimate(PuzzleFixture::PUZZLE_500_01)]]);
        self::assertResponseIsSuccessful();

        // It does not send the flag - the server applies it anyway
        $answer = self::callInternalApi($browser, 'PUT', '/internal-api/puzzle-difficulty-estimates', ['items' => [
            self::quick(PuzzleFixture::PUZZLE_500_01),
            self::quick(PuzzleFixture::PUZZLE_500_02),
        ]], token: self::VISION_TOKEN);
        self::assertResponseIsSuccessful();
        self::assertIsArray($answer['counts']);
        self::assertSame(1, $answer['counts']['stored']);
        self::assertSame(1, $answer['counts']['already_estimated']);
        self::assertSame('ridge-siglip2-dinov2', $this->modelOf(PuzzleFixture::PUZZLE_500_01));
        self::assertSame('ridge-siglip2-full', $this->modelOf(PuzzleFixture::PUZZLE_500_02));
    }

    private function giveImages(): void
    {
        foreach (self::IMAGES as $puzzleId => $image) {
            $this->database()->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => $image, 'id' => $puzzleId]);
        }
    }

    private function difficulty(string $puzzleId, int $sampleSize, float $sumLogIndices): void
    {
        $now = TestClock::SQL_NOW;
        $this->database()->executeStatement('DELETE FROM puzzle_difficulty WHERE puzzle_id = :puzzleId', ['puzzleId' => $puzzleId]);
        $this->database()->executeStatement(
            <<<SQL
INSERT INTO puzzle_difficulty (puzzle_id, difficulty_score, confidence, sample_size, sum_log_indices, computed_at)
VALUES (:puzzleId, NULL, 'low', :sampleSize, :sumLogIndices, {$now})
SQL,
            ['puzzleId' => $puzzleId, 'sampleSize' => $sampleSize, 'sumLogIndices' => $sumLogIndices],
        );
    }

    private function modelOf(string $puzzleId): mixed
    {
        return $this->database()->fetchOne('SELECT model FROM puzzle_difficulty_estimate WHERE puzzle_id = :id', ['id' => $puzzleId]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function analysis(string $puzzleId, string $analyzer): array
    {
        return [
            'puzzleId' => $puzzleId,
            'analyzer' => $analyzer,
            'analyzerVersion' => $analyzer === 'embed_siglip2_full' ? '1.0.0+so400m-14-384' : '1.0.1+so400m-14-384',
            'imageFingerprint' => PuzzleImageFingerprint::of(self::IMAGES[$puzzleId]),
            'result' => Siglip2Payloads::result([1.0]),
        ];
    }

    /**
     * The nightly model's estimate of the puzzle's current picture
     *
     * @return array<string, mixed>
     */
    private static function estimate(string $puzzleId): array
    {
        return [
            'puzzleId' => $puzzleId,
            'model' => 'ridge-siglip2-dinov2',
            'modelVersion' => '1.3.0',
            'logDifficulty' => 0.12,
            'logP10' => -0.15,
            'logP90' => 0.4,
            'outOfFold' => true,
            'trainingSize' => 4979,
            'imageFingerprint' => PuzzleImageFingerprint::of(self::IMAGES[$puzzleId] ?? 'none'),
        ];
    }

    /**
     * A quick estimate (the fallback model, lily) of the puzzle's current picture
     *
     * @return array<string, mixed>
     */
    private static function quick(string $puzzleId): array
    {
        return [
            'model' => 'ridge-siglip2-full',
            'modelVersion' => '1.2.0',
            'outOfFold' => false,
            'imageFingerprint' => PuzzleImageFingerprint::of(self::IMAGES[$puzzleId] ?? self::imageOf($puzzleId)),
        ] + self::estimate($puzzleId);
    }

    private static function imageOf(string $puzzleId): string
    {
        $image = self::getContainer()->get(Connection::class)->fetchOne('SELECT image FROM puzzle WHERE id = :id', ['id' => $puzzleId]);

        return is_string($image) ? $image : 'none';
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
