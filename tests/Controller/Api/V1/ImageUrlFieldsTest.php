<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Api\V1;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OpenApiAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The _url fields next to the storage paths (docs/features/api/README.md "Image URLs") where no endpoint test of its
 * own has a picture to look at: avatars, logos, the created collection item, the documentation. The puzzle lists,
 * results, the puzzle detail, round puzzles and the organisers' rounds assert theirs in their own tests (assertImage()).
 */
final class ImageUrlFieldsTest extends WebTestCase
{
    use ImageUrlAssertions;
    use OpenApiAssertions;
    use PuzzleLibraryEndpointTestHelpers;

    private const string AVATAR = 'avatars/regular-1774311634.png';
    private const string PRIVATE_AVATAR = 'avatars/private-1774311634.png';

    public function testAvatarsAndAPrivatePlayersIsNeverGiven(): void
    {
        $browser = self::createClient();
        $database = self::database();
        $database->executeStatement('DELETE FROM user_block');
        $database->executeStatement('UPDATE player SET avatar = :avatar WHERE id = :id', ['avatar' => self::AVATAR, 'id' => PlayerFixture::PLAYER_REGULAR]);
        $database->executeStatement('UPDATE player SET avatar = :avatar WHERE id = :id', ['avatar' => self::PRIVATE_AVATAR, 'id' => PlayerFixture::PLAYER_PRIVATE]);
        // The viewer follows both and both follow the viewer
        $database->executeStatement('UPDATE player SET favorite_players = :ids WHERE id = :id', ['ids' => json_encode([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE]), 'id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $database->executeStatement('UPDATE player SET favorite_players = :ids WHERE id IN (:regular, :private)', ['ids' => json_encode([PlayerFixture::PLAYER_WITH_STRIPE]), 'regular' => PlayerFixture::PLAYER_REGULAR, 'private' => PlayerFixture::PLAYER_PRIVATE]);

        $this->authenticateOAuth2($browser, PlayerFixture::PLAYER_WITH_STRIPE, ['profile:read']);

        self::assertImage(self::AVATAR, $this->fetch($browser, '/api/v1/players/' . PlayerFixture::PLAYER_REGULAR), 'avatar');

        self::assertImage(null, $this->fetch($browser, '/api/v1/players/' . PlayerFixture::PLAYER_PRIVATE), 'avatar');
        self::assertStringNotContainsString(self::PRIVATE_AVATAR, (string) $browser->getResponse()->getContent());

        foreach (['/api/v1/me/favorites', '/api/v1/me/followers'] as $path) {
            $this->fetch($browser, $path);
            $items = array_column($this->items($browser, PlayerFixture::PLAYER_WITH_STRIPE, 2), null, 'id');

            self::assertImage(self::AVATAR, $items[PlayerFixture::PLAYER_REGULAR], 'avatar');
            self::assertImage(null, $items[PlayerFixture::PLAYER_PRIVATE], 'avatar');
            self::assertStringNotContainsString(self::PRIVATE_AVATAR, (string) $browser->getResponse()->getContent());
        }

        // No avatar set
        self::assertImage(null, $this->fetch($browser, '/api/v1/me'), 'avatar');

        // Their own is theirs, private or not
        $this->authenticateOAuth2($browser, PlayerFixture::PLAYER_PRIVATE, ['profile:read']);
        self::assertImage(self::PRIVATE_AVATAR, $this->fetch($browser, '/api/v1/me'), 'avatar');
        self::assertImage(self::PRIVATE_AVATAR, $this->fetch($browser, '/api/v1/players/' . PlayerFixture::PLAYER_PRIVATE), 'avatar');

        // Deprecated in the documentation only
        self::assertFalse($browser->getResponse()->headers->has('Deprecation'));
        self::assertFalse($browser->getResponse()->headers->has('Sunset'));
    }

    public function testLogosOwnAndInherited(): void
    {
        $browser = self::createClient();
        $database = self::database();
        $database->executeStatement("UPDATE competition_series SET logo = 'competitions/jam.png' WHERE id = :id", ['id' => CompetitionSeriesFixture::SERIES_EJJ]);
        $database->executeStatement('UPDATE competition SET logo = NULL WHERE id = :id', ['id' => CompetitionSeriesFixture::EDITION_EJJ_68]);
        $database->executeStatement("UPDATE organization SET logo = 'organizations/riverbend.png' WHERE id = :id", ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        $database->executeStatement("UPDATE organization SET logo = 'organizations/harbor-draft.png' WHERE id = :id", ['id' => OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT]);
        $this->authenticatePat($browser, PlayerFixture::PLAYER_REGULAR);

        $competition = $this->fetch($browser, '/api/v1/competitions/' . CompetitionApiFixture::COMPETITION_API);
        self::assertImage('api-reveal-logo.png', $competition, 'logo');
        self::assertImage('api-reveal-logo.png', $competition, 'effective_logo');

        $edition = $this->fetch($browser, '/api/v1/competitions/' . CompetitionSeriesFixture::EDITION_EJJ_68);
        self::assertImage(null, $edition, 'logo');
        self::assertImage('competitions/jam.png', $edition, 'effective_logo');

        $competitions = $this->listed($browser, '/api/v1/competitions', 'competitions');
        self::assertImage('api-reveal-logo.png', $competitions[CompetitionApiFixture::COMPETITION_API], 'logo');
        self::assertImage('api-reveal-logo.png', $competitions[CompetitionApiFixture::COMPETITION_API], 'effective_logo');
        self::assertImage(null, $competitions[OrganizationFixture::COMPETITION_RIVERBEND_OPEN], 'logo');
        self::assertImage('organizations/riverbend.png', $competitions[OrganizationFixture::COMPETITION_RIVERBEND_OPEN], 'effective_logo');

        $series = $this->listed($browser, '/api/v1/series', 'series');
        self::assertImage('competitions/jam.png', $series[CompetitionSeriesFixture::SERIES_EJJ], 'logo');
        self::assertImage('competitions/jam.png', $series[CompetitionSeriesFixture::SERIES_EJJ], 'effective_logo');
        self::assertImage(null, $series[OrganizationFixture::SERIES_LANTERN_NIGHTS], 'logo');
        self::assertImage('organizations/riverbend.png', $series[OrganizationFixture::SERIES_LANTERN_NIGHTS], 'effective_logo');
        // A public series of an organization that is still a draft: its logo is not lent
        self::assertImage(null, $series[OrganizationFixture::SERIES_HARBOR_CLUB_MEETS], 'effective_logo');
        self::assertStringNotContainsString('harbor-draft', (string) $browser->getResponse()->getContent());
    }

    public function testTheCreatedCollectionItem(): void
    {
        $browser = self::createClient();
        $this->setImage($browser, PuzzleFixture::PUZZLE_1000_01, 'puzzles/test/box.jpg', hideUntil: null);
        $this->setImage($browser, PuzzleFixture::PUZZLE_1000_02, 'puzzles/test/secret.jpg', hideUntil: TestClock::now()->modify('+30 days'));
        $this->authenticatePat($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ([PuzzleFixture::PUZZLE_1000_01 => 'puzzles/test/box.jpg', PuzzleFixture::PUZZLE_1000_02 => null] as $puzzleId => $expectedPath) {
            $browser->request(
                'POST',
                '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/items',
                server: ['CONTENT_TYPE' => 'application/json'],
                content: (string) json_encode(['puzzle_id' => $puzzleId]),
            );
            self::assertResponseIsSuccessful();
            self::assertImage($expectedPath, $this->decodeJson($browser));
        }
    }

    /**
     * Every path field of the documentation is deprecated and has its _url sibling right after it - a new response with
     * a bare path fails here
     */
    public function testTheDocumentationDeprecatesThePathsAndDescribesTheUrls(): void
    {
        $document = $this->openApiDocument(self::createClient());

        /** @var array{schemas: array<string, array{properties?: array<string, array{description?: string, deprecated?: bool}>}>} $components */
        $components = $document['components'];
        $found = [];

        foreach ($components['schemas'] as $schema => $definition) {
            $properties = $definition['properties'] ?? [];
            $names = array_keys($properties);

            foreach (['avatar', 'image', 'puzzle_image', 'logo', 'effective_logo'] as $field) {
                if (array_key_exists($field, $properties) === false) {
                    continue;
                }

                $url = $field . '_url';
                self::assertSame($url, $names[(int) array_search($field, $names, true) + 1] ?? null, "{$schema}.{$field}");
                self::assertTrue($properties[$field]['deprecated'] ?? false, "{$schema}.{$field}");
                self::assertStringContainsString('storage path', $properties[$field]['description'] ?? '', "{$schema}.{$field}");
                self::assertArrayNotHasKey('deprecated', $properties[$url], "{$schema}.{$url}");
                self::assertStringContainsString('opaque', $properties[$url]['description'] ?? '', "{$schema}.{$url}");
                $found[$field] = true;
            }
        }

        self::assertEqualsCanonicalizing(['avatar', 'image', 'puzzle_image', 'logo', 'effective_logo'], array_keys($found));
    }

    private static function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(KernelBrowser $browser, string $path): array
    {
        $browser->request('GET', $path);
        self::assertResponseIsSuccessful();

        return $this->decodeJson($browser);
    }

    /**
     * @return array<string, array<string, mixed>> by id
     */
    private function listed(KernelBrowser $browser, string $path, string $key): array
    {
        /** @var list<array{id: string}> $items */
        $items = $this->fetch($browser, $path)[$key];

        return array_column($items, null, 'id');
    }
}
