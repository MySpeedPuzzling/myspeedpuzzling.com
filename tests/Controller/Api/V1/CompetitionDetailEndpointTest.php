<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Api\V1;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class CompetitionDetailEndpointTest extends WebTestCase
{
    use ImageUrlAssertions;

    public function testWithValidTokenReturnsCompetitionWithRounds(): void
    {
        $response = $this->requestDetail(CompetitionFixture::COMPETITION_WJPC_2024);

        $this->assertSame(CompetitionFixture::COMPETITION_WJPC_2024, $response['id']);
        $this->assertArrayHasKey('name', $response);
        $this->assertArrayHasKey('rounds', $response);

        // A standalone competition has no parent series.
        $this->assertArrayHasKey('series', $response);
        $this->assertNull($response['series']);

        /** @var array<int, array<string, mixed>> $rounds */
        $rounds = $response['rounds'];

        // Each round exposes its identity and puzzles, never participants.
        foreach ($rounds as $round) {
            $this->assertArrayHasKey('id', $round);
            $this->assertArrayHasKey('name', $round);
            $this->assertArrayHasKey('puzzles', $round);
        }
    }

    public function testResponseDoesNotExposeParticipants(): void
    {
        $response = $this->requestDetail(CompetitionFixture::COMPETITION_WJPC_2024);

        $this->assertArrayNotHasKey('participants', $response);

        /** @var array<int, array<string, mixed>> $rounds */
        $rounds = $response['rounds'];

        foreach ($rounds as $round) {
            $this->assertArrayNotHasKey('participants', $round);
        }
    }

    public function testWithoutTokenReturnsUnauthorized(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/api/v1/competitions/' . CompetitionFixture::COMPETITION_WJPC_2024);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    public function testNonExistentCompetitionReturnsNotFound(): void
    {
        $browser = $this->authenticatedClient();
        $browser->request('GET', '/api/v1/competitions/00000000-0000-0000-0000-000000000000');

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testInvalidUuidReturnsNotFound(): void
    {
        $browser = $this->authenticatedClient();
        $browser->request('GET', '/api/v1/competitions/not-a-uuid');

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testUnapprovedCompetitionReturnsNotFound(): void
    {
        // Privacy: unapproved competitions (and their potentially secret puzzles) must not leak.
        $browser = $this->authenticatedClient();
        $browser->request('GET', '/api/v1/competitions/' . CompetitionFixture::COMPETITION_UNAPPROVED);

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testEntirelyHiddenPuzzleIsOmittedBeforeReveal(): void
    {
        $puzzles = $this->puzzlesForRound(CompetitionApiFixture::ROUND_FUTURE);

        $puzzleIds = array_column($puzzles, 'id');

        // hideMode = Entirely + before reveal → the puzzle row must be absent completely.
        $this->assertNotContains(CompetitionApiFixture::PUZZLE_HIDDEN_ENTIRELY, $puzzleIds);

        // The fixture image must not leak through any other puzzle either.
        $images = array_column($puzzles, 'image');
        $this->assertNotContains(CompetitionApiFixture::IMAGE_HIDDEN_ENTIRELY, $images);
        $this->assertStringNotContainsString(CompetitionApiFixture::IMAGE_HIDDEN_ENTIRELY, (string) json_encode($puzzles, JSON_UNESCAPED_SLASHES));
    }

    public function testImageOnlyHiddenPuzzleHasNullImageBeforeReveal(): void
    {
        $puzzles = $this->puzzlesForRound(CompetitionApiFixture::ROUND_FUTURE);

        $hiddenImagePuzzle = $this->findPuzzle($puzzles, CompetitionApiFixture::PUZZLE_HIDDEN_IMAGE);

        // hideMode = ImageOnly + before reveal → puzzle is present, but image is stripped.
        $this->assertNotNull($hiddenImagePuzzle, 'Image-only hidden puzzle must still be returned.');
        self::assertImage(null, $hiddenImagePuzzle);

        // Non-sensitive metadata is still exposed.
        $this->assertSame('API Hidden Image', $hiddenImagePuzzle['name']);
        $this->assertSame(500, $hiddenImagePuzzle['pieces_count']);
        $this->assertSame('Ravensburger', $hiddenImagePuzzle['manufacturer_name']);
    }

    public function testNonHiddenPuzzleIsFullyVisible(): void
    {
        $puzzles = $this->puzzlesForRound(CompetitionApiFixture::ROUND_FUTURE);

        $visiblePuzzle = $this->findPuzzle($puzzles, CompetitionApiFixture::PUZZLE_VISIBLE);

        $this->assertNotNull($visiblePuzzle);
        self::assertImage(CompetitionApiFixture::IMAGE_VISIBLE, $visiblePuzzle);
    }

    public function testRevealedPuzzleIsFullyVisibleAfterReveal(): void
    {
        $puzzles = $this->puzzlesForRound(CompetitionApiFixture::ROUND_PAST);

        $revealedPuzzle = $this->findPuzzle($puzzles, CompetitionApiFixture::PUZZLE_PAST);

        // The round started in the past, so a hide-until-round-starts puzzle is now revealed,
        // image included.
        $this->assertNotNull($revealedPuzzle);
        self::assertImage(CompetitionApiFixture::IMAGE_PAST, $revealedPuzzle);
    }

    public function testPlatformEmbargoedPuzzleIsOmitted(): void
    {
        $puzzles = $this->puzzlesForRound(CompetitionApiFixture::ROUND_FUTURE);

        $puzzleIds = array_column($puzzles, 'id');
        $images = array_column($puzzles, 'image');

        // The puzzle carries a platform-wide hide_until embargo (independent of the round-level
        // flag), so it must be dropped entirely — neither id nor image may appear.
        $this->assertNotContains(CompetitionApiFixture::PUZZLE_PLATFORM_HIDDEN, $puzzleIds);
        $this->assertNotContains(CompetitionApiFixture::IMAGE_PLATFORM_HIDDEN, $images);
    }

    public function testPlatformImageEmbargoedPuzzleHasNullImage(): void
    {
        $puzzles = $this->puzzlesForRound(CompetitionApiFixture::ROUND_FUTURE);

        $puzzle = $this->findPuzzle($puzzles, CompetitionApiFixture::PUZZLE_PLATFORM_IMAGE_HIDDEN);

        // hide_image_until embargo → puzzle stays listed, but its image is stripped.
        $this->assertNotNull($puzzle);
        self::assertImage(null, $puzzle);
        $this->assertSame('API Platform Image Hidden', $puzzle['name']);
    }

    public function testRejectedCompetitionReturnsNotFound(): void
    {
        // Approved-then-rejected competitions must not leak (rejected vetoes a stale approval).
        $browser = $this->authenticatedClient();
        $browser->request('GET', '/api/v1/competitions/' . CompetitionApiFixture::COMPETITION_API_REJECTED);

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testEditionOfApprovedSeriesIsReadable(): void
    {
        // An edition is never approved on its own (approved_at stays NULL) — the approval of its
        // series is what makes it public, and the detail carries the series so clients can
        // build the /series/{seriesSlug}/{editionSlug} link.
        $response = $this->requestDetail(CompetitionSeriesFixture::EDITION_EJJ_68);

        $this->assertSame(CompetitionSeriesFixture::EDITION_EJJ_68, $response['id']);
        $this->assertSame('EJJ #68 — February 2026', $response['name']);

        /** @var array<int, array<string, mixed>> $rounds */
        $rounds = $response['rounds'];
        $this->assertContains(CompetitionSeriesFixture::ROUND_EJJ_68, array_column($rounds, 'id'));

        /** @var array{id: string, name: string, slug: null|string} $series */
        $series = $response['series'];
        $this->assertSame(CompetitionSeriesFixture::SERIES_EJJ, $series['id']);
        $this->assertSame('Euro Jigsaw Jam', $series['name']);
        $this->assertSame('euro-jigsaw-jam-series', $series['slug']);
    }

    public function testEditionOfRejectedSeriesReturnsNotFound(): void
    {
        $browser = $this->authenticatedClient();

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE competition_series SET rejected_at = ' . TestClock::SQL_NOW . ' WHERE id = :seriesId',
            ['seriesId' => CompetitionSeriesFixture::SERIES_EJJ],
        );

        $browser->request('GET', '/api/v1/competitions/' . CompetitionSeriesFixture::EDITION_EJJ_68);

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testEditionOfUnapprovedSeriesReturnsNotFound(): void
    {
        $browser = $this->authenticatedClient();
        $browser->request('GET', '/api/v1/competitions/' . CompetitionSeriesFixture::EDITION_UNAPPROVED_1);

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    /**
     * @return array<string, mixed>
     */
    private function requestDetail(string $competitionId): array
    {
        $browser = $this->authenticatedClient();
        $browser->request('GET', '/api/v1/competitions/' . $competitionId);

        $this->assertResponseIsSuccessful();

        $responseContent = $browser->getResponse()->getContent();
        $this->assertIsString($responseContent);

        /** @var array<string, mixed> $response */
        $response = json_decode($responseContent, true, 512, JSON_THROW_ON_ERROR);

        return $response;
    }

    /**
     * @return array<array{id: string, name: string, pieces_count: int, image: null|string, manufacturer_name: null|string}>
     */
    private function puzzlesForRound(string $roundId): array
    {
        $response = $this->requestDetail(CompetitionApiFixture::COMPETITION_API);

        /** @var array<array{id: string, name: string, starts_at: null|string, minutes_limit: int, category: string, puzzles: array<array{id: string, name: string, pieces_count: int, image: null|string, manufacturer_name: null|string}>}> $rounds */
        $rounds = $response['rounds'];

        foreach ($rounds as $round) {
            if ($round['id'] === $roundId) {
                return $round['puzzles'];
            }
        }

        self::fail(sprintf('Round "%s" not found in competition detail response.', $roundId));
    }

    /**
     * @param array<array{id: string, name: string, pieces_count: int, image: null|string, manufacturer_name: null|string}> $puzzles
     * @return null|array{id: string, name: string, pieces_count: int, image: null|string, manufacturer_name: null|string}
     */
    private function findPuzzle(array $puzzles, string $puzzleId): null|array
    {
        foreach ($puzzles as $puzzle) {
            if ($puzzle['id'] === $puzzleId) {
                return $puzzle;
            }
        }

        return null;
    }

    private function authenticatedClient(): KernelBrowser
    {
        $browser = self::createClient();

        $token = OAuth2TestHelper::createAccessToken(
            $browser,
            OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
            PlayerFixture::PLAYER_REGULAR,
            ['profile:read'],
        );

        OAuth2TestHelper::addBearerToken($browser, $token);

        return $browser;
    }
}
