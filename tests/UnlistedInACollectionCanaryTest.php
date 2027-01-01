<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Message\AddUnlistedSolve;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedCollectionPlace;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedSolve;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A puzzle only its player sees, put into a public collection (docs/features/data-import/unlisted-puzzles.md "In a
 * collection"): the owner's own page of the collection shows it, and nothing else says that it - or how many - is there:
 * not to a visitor, the people it is shared with or a club's team, not in the list's data, on paper, in an export or an API.
 */
final class UnlistedInACollectionCanaryTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string CHOSEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string STRANGER = PlayerFixture::PLAYER_ADMIN;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string IN_IT = PuzzleFixture::PUZZLE_1000_04;

    private const string CUSTOM_URL = '/en/collection/' . self::COLLECTION;
    private const string MAIN_URL = '/en/puzzle-collection/' . self::OWNER;
    private const string SECRET = 'Zqsecret';

    public function testNobodyButTheOwnerLearnsOfIt(): void
    {
        $browser = self::createClient();
        $this->visibility('public');
        $before = $this->countsOf($browser);
        $this->putSecrets();

        foreach ([null, self::STRANGER, self::CHOSEN] as $viewer) {
            $this->signIn($browser, $viewer);
            $this->assertNothing($browser, $viewer ?? 'a guest');
        }

        // Only for chosen people: the one who is chosen opens both, and still sees nothing of it
        $this->visibility('shared');

        foreach ([self::COLLECTION, null] as $collection) {
            $this->database()->executeStatement(
                "INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (:id, :owner, :collection, :viewer, TIMESTAMP '2026-01-01 12:00') ON CONFLICT DO NOTHING",
                ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'collection' => $collection, 'viewer' => self::CHOSEN],
            );
        }

        $this->signIn($browser, self::CHOSEN);
        $this->assertNothing($browser, 'a chosen person');

        // --- The owner: on the page, and on the page only ---
        $this->signIn($browser, self::OWNER);

        foreach ([self::CUSTOM_URL, self::MAIN_URL] as $page) {
            self::assertStringContainsString(self::SECRET, $this->page($browser, $page), 'No canary: the owner does not see it.');
            self::assertStringNotContainsString(self::SECRET, CollectionListAnswers::everything($browser, $page, [self::IN_IT]), 'The data of the list holds it: ' . $page);
        }

        foreach (
            [
            '/en/collection/' . self::COLLECTION . '/print',
            '/en/puzzle-library/' . self::OWNER,
            '/en/unsolved-puzzles/' . self::OWNER,
            '/en/export-puzzler-data/' . self::OWNER . '/library/json',
            '/en/export-puzzler-data/' . self::OWNER . '/library/xml',
            '/en/export-puzzler-data/' . self::OWNER . '/library/csv',
            '/en/export-puzzler-data/' . self::OWNER . '/download/json',
            ] as $page
        ) {
            self::assertStringNotContainsString(self::SECRET, $this->page($browser, $page), $page);
        }

        $this->visibility('public');
        self::assertSame($before, $this->countsOf($browser), 'A number of the collection counts it.');

        foreach ([self::OWNER, self::STRANGER] as $viewer) {
            $this->authenticate($browser, $viewer);

            foreach (
                [
                '/api/v1/me/collections', '/api/v1/me/collections/' . self::COLLECTION . '/items', '/api/v1/me/collections/default/items', '/api/v1/me/library',
                '/api/v1/players/' . self::OWNER . '/collections', '/api/v1/players/' . self::OWNER . '/collections/' . self::COLLECTION . '/items',
                '/api/v1/players/' . self::OWNER . '/collections/default/items', '/api/v1/players/' . self::OWNER . '/library',
                ] as $address
            ) {
                if ($viewer !== self::OWNER && str_contains($address, '/me/collections/' . self::COLLECTION)) {
                    continue;
                }

                self::assertStringNotContainsString(self::SECRET, $this->page($browser, $address), $address . ' for ' . $viewer);
            }
        }
    }

    /**
     * The collection became a club's afterwards: its team looks after the list, the holder is one of them
     */
    public function testAClubsTeamSeesNothingOfItAndNeitherDoesItsHolderThere(): void
    {
        $browser = self::createClient();
        $this->visibility('public');
        $this->putSecrets();
        $this->signIn($browser, self::OWNER);
        self::assertStringContainsString(self::SECRET, $this->page($browser, self::CUSTOM_URL), 'No canary: the owner does not see it.');

        $this->database()->executeStatement(
            "UPDATE collection SET organization_id = :organization, type = 'owned' WHERE id = :id",
            ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => self::COLLECTION],
        );

        foreach ([self::OWNER, self::CHOSEN, self::STRANGER, null] as $viewer) {
            $this->signIn($browser, $viewer);
            self::assertStringNotContainsString(self::SECRET, $this->page($browser, self::CUSTOM_URL), $viewer ?? 'a guest');
        }
    }

    private function assertNothing(KernelBrowser $browser, string $who): void
    {
        foreach ([self::CUSTOM_URL, self::MAIN_URL] as $page) {
            $content = $this->page($browser, $page);
            self::assertStringContainsString('id="collection-count"', $content, "No canary: {$who} does not see the collection.");
            self::assertStringNotContainsString(self::SECRET, $content, "{$page} for {$who}");
            self::assertStringNotContainsString('collection-unlisted', $content, "{$page} for {$who}");
            self::assertStringNotContainsString(self::SECRET, CollectionListAnswers::everything($browser, $page, [self::IN_IT]), "The list of {$page} for {$who}");
        }

        foreach (['/en/puzzle-library/', '/en/player-profile/', '/en/player-statistics/'] as $page) {
            self::assertStringNotContainsString(self::SECRET, $this->page($browser, $page . self::OWNER), "{$page} for {$who}");
        }

        self::assertStringNotContainsString(self::SECRET, $this->page($browser, '/en/recent-activity'), "The activity for {$who}");
    }

    /**
     * What the pages say how many puzzles are in the two collections.
     *
     * @return list<string>
     */
    private function countsOf(KernelBrowser $browser): array
    {
        $this->signIn($browser, null);
        $counts = [];

        foreach ([self::CUSTOM_URL, self::MAIN_URL] as $page) {
            $counts[] = trim((new Crawler($this->page($browser, $page)))->filter('#collection-count')->text());
        }

        return $counts;
    }

    private function putSecrets(): void
    {
        foreach ([self::COLLECTION, null] as $collection) {
            $puzzleId = Uuid::uuid7();
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddUnlistedPuzzle(
                $puzzleId,
                self::OWNER,
                self::SECRET . ($collection === null ? ' Main' : ' Shelf'),
                500,
                place: new UnlistedCollectionPlace($collection, self::SECRET . ' comment'),
            ));

            // ... solved as well, with a time and without one
            foreach ([new UnlistedSolve(61, '2025-01-01', [self::SECRET . ' partner'], true, self::SECRET . ' solve'), new UnlistedSolve(null, '2025-01-02', comment: self::SECRET . ' relaxed')] as $solve) {
                self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddUnlistedSolve(Uuid::uuid7(), $puzzleId->toString(), self::OWNER, $solve));
            }
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function visibility(string $visibility): void
    {
        $this->database()->executeStatement('UPDATE player SET puzzle_collection_visibility = :visibility WHERE id = :id', ['visibility' => $visibility, 'id' => self::OWNER]);
        $this->database()->executeStatement('UPDATE collection SET visibility = :visibility WHERE id = :id', ['visibility' => $visibility, 'id' => self::COLLECTION]);
    }

    private function signIn(KernelBrowser $browser, null|string $playerId): void
    {
        $browser->setServerParameters([]);
        $browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }
    }

    private function page(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getInternalResponse()->getContent();
    }

    private function authenticate(KernelBrowser $browser, string $playerId): void
    {
        $browser->setServerParameters([]);
        $browser->restart();
        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken(
            $browser,
            OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
            $playerId,
            ['collections:read'],
        ));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
