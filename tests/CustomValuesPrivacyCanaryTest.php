<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\CustomFieldType;
use SpeedPuzzling\Web\Tests\SharedCollection\SharedCollectionSetup;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A pair's result is one row of two players, and each has their own private values on it
 * (docs/features/custom-fields.md "Private by construction"). The canary: A and B solved a puzzle together, A wrote
 * into A's own fields - and nothing B, another player or a guest can open carries A's values, the names of A's
 * fields or their ids. **Add every new surface that shows a result or a player here.**
 *
 * The same for the puzzles of a collection, whose page is often PUBLIC: what the owner wrote into their own fields on
 * them is on no page another player or a guest can open, in no API answer - and not on the collection's page for the
 * owner either. **Add every new surface that shows a collection, its puzzles or a list made from them here.**
 *
 * "My data" (docs/features/my-data.md) is the one page besides the forms and the exports that shows a player their own
 * values - an owner-only page with no player id in its address; the canary opens it as everybody else.
 */
final class CustomValuesPrivacyCanaryTest extends WebTestCase
{
    private const string A = PlayerFixture::PLAYER_REGULAR;
    private const string A_USER = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string B = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string C = PlayerFixture::PLAYER_WITH_STRIPE;

    // Words that appear nowhere else in the app
    private const string FIELD_NAME = 'Quokka ledger';
    private const string CHOICE_FIELD_NAME = 'Wombat mood';
    private const string TEXT_VALUE = 'axolotl-whispers-at-dawn';
    private const string CHOICE_VALUE = 'narwhal-grumpy';
    private const string TAG_VALUE = 'capybara-tag';

    // The owner of a PUBLIC collection (and of a public main collection), and what they wrote on its puzzles
    private const string COLLECTOR = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string SHELF_FIELD_NAME = 'Tapir shelf';
    private const string SHELF_VALUE = 'echidna-under-the-stairs';
    private const string ITEM_TAG_VALUE = 'kinkajou-tag';

    /**
     * @return iterable<string, array{null|string, list<string>}> who looks (null = a guest), and at which pages -
     *                                                             `{time}`, `{a}`, `{b}`, `{puzzle}` are filled in
     */
    public static function provideViewers(): iterable
    {
        $shared = [
            '/en/result/{time}',
            'frame:/en/result/{time}',
            '/en/puzzle/{puzzle}',
            '/en/player-profile/{a}',
            '/en/player-profile/{b}',
            '/en/player-results/{a}?category=duo',
            '/en/player-results/{b}?category=duo',
            '/en/player-result-rows/{a}?category=duo&offset=0',
            '/en/player-result-rows/{b}?category=duo&offset=0',
            '/en/recent-activity',
            // The statistics: "My fields" counts and filters for the signed-in owner only (own-field-filters.md)
            '/en/player-statistics/{a}',
            '/en/player-statistics/{b}',
            '/en/player-statistics/{a}?f[{field}]=none',
        ];

        yield 'the pair partner' => [self::B, [
            ...$shared,
            // Their own values form of the shared result, their edit form of it, their own pages
            '/en/custom-fields/result/{time}',
            'frame:/en/custom-fields/result/{time}',
            '/en/edit-time/{time}',
            'frame:/en/edit-time/{time}',
            '/en/time-added/{time}',
            '/en/custom-fields',
            '/en/puzzle-add',
            '/en/puzzle-add/{puzzle}',
            '/en/my-profile',
            // "My data": the shared result is a row of their table too - with their own fields, never A's
            '/en/my-data',
            '/en/my-data?tab=puzzles',
            // ... and its row sheet is theirs to open: their own inputs, never A's
            '/en/my-data/result/{time}',
            'frame:/en/my-data/result/{time}',
            '/en/export-puzzler-data/{b}/download/json',
            '/en/export-puzzler-data/{b}/download/csv',
            '/en/export-puzzler-data/{b}/download/xml',
        ]];
        yield 'another player' => [self::C, [...$shared, '/en/custom-fields', '/en/puzzle-add/{puzzle}', '/en/my-data', '/en/my-data?tab=puzzles', '/en/my-data?tab=wishlist']];
        yield 'a guest' => [null, $shared];
    }

    /**
     * @param list<string> $pages
     */
    #[DataProvider('provideViewers')]
    public function testNothingAnybodyElseOpensCarriesThePlayersOwnValues(null|string $viewer, array $pages): void
    {
        $browser = self::createClient();
        [$timeId, $secrets] = $this->pairResultWithValuesOfA();

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }

        foreach ($pages as $page) {
            $inFrame = str_starts_with($page, 'frame:');
            $url = strtr($inFrame ? substr($page, 6) : $page, ['{time}' => $timeId, '{a}' => self::A, '{b}' => self::B, '{puzzle}' => CustomFieldsScenario::PUZZLE, '{field}' => $secrets[8]]);

            $browser->followRedirects();
            $browser->request('GET', $url, server: $inFrame ? ['HTTP_TURBO_FRAME' => 'modal-frame'] : []);
            $browser->followRedirects(false);

            self::assertResponseIsSuccessful($page);
            $content = (string) $browser->getInternalResponse()->getContent();

            if (str_contains($page, '{field}')) {
                // The address names A's field itself (a page may echo its address): no name, value, option or effect
                $this->assertCarriesNothingOfA($content, array_slice($secrets, 0, 7), $page);
                self::assertStringNotContainsString('statistics-own-fields', $content, $page);
                self::assertStringNotContainsString('statistics-own-filter', $content, $page);
                self::assertStringNotContainsString('id="filter-own', $content, $page);

                continue;
            }

            $this->assertCarriesNothingOfA($content, $secrets, $page);

            if (str_contains($page, '/player-profile/') || str_contains($page, '/player-results/') || str_contains($page, '/player-result-rows/')) {
                self::assertStringContainsString($timeId, $content, "No canary: {$page} does not show the result.");
            }
        }

        // The row sheet of "My data" is there for who is on the result only
        if ($viewer !== self::B) {
            $browser->request('GET', '/en/my-data/result/' . $timeId);
            self::assertContains($browser->getResponse()->getStatusCode(), $viewer === null ? [302] : [404]);
        }
    }

    public function testTheApiCarriesNothingOfIt(): void
    {
        $browser = self::createClient();
        [$timeId, $secrets] = $this->pairResultWithValuesOfA();

        // The partner's token and the owner's own token alike: the API does not know custom fields at all
        foreach ([self::B, self::A] as $playerId) {
            PatTestHelper::addBearerToken($browser, PatTestHelper::createToken($browser, $playerId));

            foreach (['/api/v1/me', '/api/v1/me/results', '/api/v1/me/results?type=duo', '/api/v1/me/statistics', '/api/v1/me/library', '/api/v1/puzzles/' . CustomFieldsScenario::PUZZLE] as $url) {
                $browser->request('GET', $url);

                self::assertResponseIsSuccessful($url);
                $content = (string) $browser->getResponse()->getContent();
                $this->assertCarriesNothingOfA($content, $secrets, $url);
                self::assertStringNotContainsStringIgnoringCase('custom', $content, $url);
            }

            $browser->request('GET', '/api/v1/me/results?type=duo');
            self::assertStringContainsString($timeId, (string) $browser->getResponse()->getContent(), 'The shared result itself is in both players\' results');
        }
    }

    public function testTheOwnerDoesSeeThem(): void
    {
        // What the canary looks for is really on the owner's page - otherwise it would prove nothing
        $browser = self::createClient();
        [$timeId] = $this->pairResultWithValuesOfA();
        TestingLogin::asPlayer($browser, self::A);

        $browser->request('GET', '/en/result/' . $timeId);

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        foreach ([self::FIELD_NAME, self::CHOICE_FIELD_NAME, self::TEXT_VALUE, self::CHOICE_VALUE, self::TAG_VALUE] as $own) {
            self::assertStringContainsString($own, $content);
        }

        // And in their own table of "My data", as columns
        $browser->request('GET', '/en/my-data');

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString($timeId, $content);

        foreach ([self::FIELD_NAME, self::CHOICE_FIELD_NAME, self::TEXT_VALUE, self::CHOICE_VALUE, self::TAG_VALUE] as $own) {
            self::assertStringContainsString($own, $content);
        }

        // ... and in the row sheet of the result there
        $browser->request('GET', '/en/my-data/result/' . $timeId);

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();

        foreach ([self::FIELD_NAME, self::CHOICE_FIELD_NAME, self::TEXT_VALUE, self::CHOICE_VALUE, self::TAG_VALUE] as $own) {
            self::assertStringContainsString($own, $content);
        }
    }

    /**
     * Collection pages are often PUBLIC (docs/features/custom-fields.md "Collection items"). The owner of a public
     * collection wrote into their own fields on its puzzles - and nothing another player or a guest can open carries
     * a value, a field name or a field id: not the collection's page, the main collection, the library, the puzzle,
     * the profile, the lists around it.
     *
     * @return iterable<string, array{null|string, list<string>}>
     */
    public static function provideCollectionViewers(): iterable
    {
        $public = [
            '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC,
            '/en/puzzle-collection/' . self::COLLECTOR,
            '/en/puzzle-library/' . self::COLLECTOR,
            '/en/sell-swap-list/' . self::COLLECTOR,
            '/en/player-profile/' . self::COLLECTOR,
            '/en/player-results/' . self::COLLECTOR,
            '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01,
            '/en/puzzle/' . PuzzleFixture::PUZZLE_500_02,
            '/en/marketplace',
        ];

        yield 'another player' => [self::A, [
            ...$public,
            // Their own pages: their own fields, their own items, their own export
            '/en/custom-fields',
            '/en/my-data/puzzle/' . CollectionItemFixture::ITEM_04 . '?context=collection',
            '/en/collection/' . CollectionFixture::COLLECTION_PRIVATE,
            // Shelf labels of their own collection (Owner tools)
            '/en/collection/' . CollectionFixture::COLLECTION_PRIVATE . '/labels',
            '/en/puzzle-collection/' . self::A,
            '/en/puzzle-library/' . self::A,
            '/en/my-data?tab=puzzles',
            '/en/my-data?tab=puzzles&collection=' . CollectionFixture::COLLECTION_PUBLIC,
            '/en/my-data?tab=wishlist',
            '/en/my-data',
            '/en/export-puzzler-data/' . self::A . '/library/json',
            '/en/export-puzzler-data/' . self::A . '/library/xml',
            '/en/export-puzzler-data/' . self::A . '/download/json',
        ]];
        yield 'a guest' => [null, $public];
    }

    /**
     * @param list<string> $pages
     */
    #[DataProvider('provideCollectionViewers')]
    public function testNothingAnybodyElseOpensCarriesTheOwnersValuesOnCollectionPuzzles(null|string $viewer, array $pages): void
    {
        $browser = self::createClient();
        $secrets = $this->publicCollectionWithValuesOfItsOwner();

        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }

        foreach ($pages as $page) {
            $browser->followRedirects();
            $browser->request('GET', $page);
            $browser->followRedirects(false);

            self::assertResponseIsSuccessful($page);
            $this->assertCarriesNothingOfA((string) $browser->getInternalResponse()->getContent(), $secrets, $page);

            if (CollectionListAnswers::areFetchedBy($page)) {
                $this->assertCarriesNothingOfA(CollectionListAnswers::everything($browser, $page, [PuzzleFixture::PUZZLE_500_01]), $secrets, 'what it fetches: ' . $page);
            }
        }

        // "Your copy" of the owner's item is not there for anybody else - opened from a collection page or from My data
        foreach (['/en/my-data/puzzle/' . CollectionItemFixture::ITEM_01 . '?context=collection', '/en/my-data/puzzle/' . CollectionItemFixture::ITEM_01] as $sheet) {
            $browser->request('GET', $sheet);
            self::assertContains($browser->getResponse()->getStatusCode(), $viewer === null ? [302] : [404], $sheet);
        }

        // ... nor the shelf labels of the owner's collection
        $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC . '/labels');
        self::assertContains($browser->getResponse()->getStatusCode(), $viewer === null ? [302] : [404]);

        // ... and the old address of its edit form only sends there (a guest to sign in)
        $browser->request('GET', '/en/edit-collection-item-comment/' . CollectionItemFixture::ITEM_01);
        self::assertContains($browser->getResponse()->getStatusCode(), $viewer === null ? [302] : [301]);
    }

    /**
     * "Adding together": a person who may remove any puzzle of the list still learns nothing of the owner's fields
     */
    public function testAPersonWhoManagesTheListGetsNothingOfTheValues(): void
    {
        $browser = self::createClient();
        $secrets = $this->publicCollectionWithValuesOfItsOwner();

        foreach (SharedCollectionSetup::whatAManagerGets($browser, self::A, CollectionFixture::COLLECTION_PUBLIC, PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_04) as $where => $content) {
            $this->assertCarriesNothingOfA($content, $secrets, $where);
        }
    }

    /**
     * An organization's collection (docs/features/collections/organization-collections.md O3): the team manages it, the
     * holder's own fields stay the holder's
     */
    public function testTheTeamOfAnOrganizationsCollectionGetsNothingOfTheValues(): void
    {
        $browser = self::createClient();
        $secrets = $this->publicCollectionWithValuesOfItsOwner();

        foreach (SharedCollectionSetup::whatTheTeamGets($browser, self::B, CollectionFixture::COLLECTION_PUBLIC, OrganizationFixture::ORGANIZATION_RIVERBEND, PuzzleFixture::PUZZLE_500_01) as $where => $content) {
            $this->assertCarriesNothingOfA($content, $secrets, $where);
        }
    }

    /**
     * Not even the owner gets them on a collection page: the lists are shared between viewers. The owner's values are
     * in the item's "Your copy" sheet (opened from the collection page or from My data), in their own export and in
     * their own table of "My data" (owner-only pages without a player id in their address) - nowhere else.
     */
    public function testTheCollectorSeesThemInTheItemsEditFormTheExportAndMyDataOnly(): void
    {
        $browser = self::createClient();
        $secrets = $this->publicCollectionWithValuesOfItsOwner();
        TestingLogin::asPlayer($browser, self::COLLECTOR);

        foreach (
            [
                '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC,
                '/en/collection/' . CollectionFixture::COLLECTION_STRIPE_TREFL,
                '/en/puzzle-collection/' . self::COLLECTOR,
                '/en/puzzle-library/' . self::COLLECTOR,
                '/en/player-profile/' . self::COLLECTOR,
                '/en/player-results/' . self::COLLECTOR,
                '/en/my-profile',
                '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01,
                '/en/export-puzzler-data/' . self::COLLECTOR . '/download/json',
                // The shelf labels print the ready-made "Where it is" only - none of the owner's own fields
                '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC . '/labels',
                // The other tabs of "My data" have nothing of the items' values
                '/en/my-data',
                '/en/my-data?tab=wishlist',
            ] as $page
        ) {
            $browser->followRedirects();
            $browser->request('GET', $page);
            $browser->followRedirects(false);

            self::assertResponseIsSuccessful($page);
            $this->assertCarriesNothingOfA((string) $browser->getInternalResponse()->getContent(), $secrets, $page);

            if (CollectionListAnswers::areFetchedBy($page)) {
                $this->assertCarriesNothingOfA(CollectionListAnswers::everything($browser, $page, [PuzzleFixture::PUZZLE_500_01]), $secrets, 'what it fetches: ' . $page);
            }
        }

        // What the canary looks for is really there where the owner may see it - otherwise it would prove nothing
        foreach (['/en/my-data/puzzle/' . CollectionItemFixture::ITEM_01 . '?context=collection', '/en/export-puzzler-data/' . self::COLLECTOR . '/library/json', '/en/my-data?tab=puzzles', '/en/my-data/puzzle/' . CollectionItemFixture::ITEM_01] as $own) {
            $browser->request('GET', $own);
            self::assertResponseIsSuccessful($own);
            $content = (string) $browser->getResponse()->getContent();

            foreach ([self::SHELF_VALUE, self::ITEM_TAG_VALUE] as $value) {
                self::assertStringContainsString($value, $content, $own);
            }
        }

        $browser->request('GET', '/en/my-data/puzzle/' . CollectionItemFixture::ITEM_01 . '?context=collection');
        self::assertStringContainsString(self::SHELF_FIELD_NAME, (string) $browser->getResponse()->getContent());
    }

    public function testTheApiCarriesNothingOfTheValuesOnCollectionPuzzles(): void
    {
        $browser = self::createClient();
        $secrets = $this->publicCollectionWithValuesOfItsOwner();

        // Another player's app reading the public collection, and the owner's own app alike
        foreach ([self::A, self::COLLECTOR] as $playerId) {
            OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken(
                $browser,
                OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
                $playerId,
                ['profile:read', 'collections:read', 'results:read', 'statistics:read'],
            ));

            foreach (
                [
                    '/api/v1/players/' . self::COLLECTOR . '/collections',
                    '/api/v1/players/' . self::COLLECTOR . '/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/items',
                    '/api/v1/players/' . self::COLLECTOR . '/collections/default/items',
                    '/api/v1/me/collections',
                    '/api/v1/me/collections/default/items',
                    '/api/v1/me/library',
                ] as $url
            ) {
                $browser->request('GET', $url);

                self::assertResponseIsSuccessful($url);
                $content = (string) $browser->getResponse()->getContent();
                $this->assertCarriesNothingOfA($content, $secrets, $url);
                self::assertStringNotContainsStringIgnoringCase('custom_values', $content, $url);
                self::assertStringNotContainsStringIgnoringCase('customValues', $content, $url);
                self::assertStringNotContainsStringIgnoringCase('my_fields', $content, $url);
            }
        }

        // The owner's own token on their own collection: the items are there, their own fields are not
        $browser->request('GET', '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/items');
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString(CollectionItemFixture::ITEM_01, $content);
        $this->assertCarriesNothingOfA($content, $secrets, 'the owner\'s own items');
    }

    /**
     * @return list<string> everything of the collector's that must stay the collector's
     */
    private function publicCollectionWithValuesOfItsOwner(): array
    {
        $scenario = new CustomFieldsScenario(self::getContainer());
        $shelf = $scenario->field(self::COLLECTOR, self::SHELF_FIELD_NAME, forResults: false, forCollectionItems: true);
        $mood = $scenario->field(self::COLLECTOR, self::CHOICE_FIELD_NAME, CustomFieldType::Choice, [self::CHOICE_VALUE, 'narwhal-cheerful'], forResults: false, forCollectionItems: true);
        $tags = $scenario->field(self::COLLECTOR, 'Pangolin labels', CustomFieldType::Tags, forResults: false, forCollectionItems: true);
        $stars = $scenario->field(self::COLLECTOR, 'Ocelot stars', CustomFieldType::Rating, forResults: false, forCollectionItems: true);
        // The viewer has a field of their own, with nothing in it
        $scenario->field(self::A, 'Plain notes', forResults: false, forCollectionItems: true);

        // ITEM_01 and ITEM_02 in the public collection, ITEM_12 in the (public) main collection, ITEM_18 in the other
        // public collection
        foreach ([CollectionItemFixture::ITEM_01, CollectionItemFixture::ITEM_02, CollectionItemFixture::ITEM_12, CollectionItemFixture::ITEM_18] as $itemId) {
            $scenario->setItemValues($itemId, self::COLLECTOR, [$shelf => self::SHELF_VALUE, $mood => self::CHOICE_VALUE, $tags => self::ITEM_TAG_VALUE, $stars => '4']);
        }

        return [
            self::SHELF_FIELD_NAME, self::CHOICE_FIELD_NAME, 'Pangolin labels', 'Ocelot stars',
            self::SHELF_VALUE, self::CHOICE_VALUE, 'narwhal-cheerful', self::ITEM_TAG_VALUE,
            $shelf, $mood, $tags, $stars,
        ];
    }

    /**
     * @return array{string, list<string>} the shared result, and everything of A's that must stay A's
     */
    private function pairResultWithValuesOfA(): array
    {
        $scenario = new CustomFieldsScenario(self::getContainer());
        $notes = $scenario->field(self::A, self::FIELD_NAME);
        $mood = $scenario->field(self::A, self::CHOICE_FIELD_NAME, CustomFieldType::Choice, [self::CHOICE_VALUE, 'narwhal-cheerful']);
        $tags = $scenario->field(self::A, 'Pangolin labels', CustomFieldType::Tags);
        // B has a field of their own, with nothing in it
        $scenario->field(self::B, 'Plain notes');

        $timeId = $scenario->result(self::A_USER, ['#player3']);
        $scenario->setValues($timeId, self::A, [$notes => self::TEXT_VALUE, $mood => self::CHOICE_VALUE, $tags => self::TAG_VALUE]);

        return [$timeId, [
            self::FIELD_NAME, self::CHOICE_FIELD_NAME, 'Pangolin labels',
            self::TEXT_VALUE, self::CHOICE_VALUE, 'narwhal-cheerful', self::TAG_VALUE,
            $notes, $mood, $tags,
        ]];
    }

    /**
     * @param list<string> $secrets
     */
    private function assertCarriesNothingOfA(string $content, array $secrets, string $where): void
    {
        self::assertNotSame('', $content, $where);

        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $content, $where . ' carries "' . $secret . '"');
        }
    }

    /**
     * Puzzled 2026, the story page (docs/features/puzzled-2026.md): the pair partner's story tells the shared result
     * (A is in "Better together") but never A's own values - in B's own story, an admin's preview of it, nor B's opt-in
     * public page (to another player and to a guest)
     */
    public function testThePuzzledStoryCarriesNothingOfThem(): void
    {
        $browser = self::createClient();
        [, $secrets] = $this->pairResultWithValuesOfA();

        foreach ([self::B => '/en/puzzled/2026', PlayerFixture::PLAYER_ADMIN => '/en/puzzled/2026?as=player3', self::C => '/en/puzzled/2026'] as $viewer => $url) {
            TestingLogin::asPlayer($browser, $viewer);
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $content = (string) $browser->getResponse()->getContent();

            if ($viewer !== self::C) {
                self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'The story does not tell the shared result - it is no canary.');
            }

            $this->assertCarriesNothingOfA($content, $secrets, $url);
        }

        // B's opt-in public page (docs/features/puzzled-2026.md "The public page"): to C and to a guest
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player_year_recap SET public_page_enabled = true WHERE player_id = :id', ['id' => self::B]);

        foreach ([self::C, null] as $viewer) {
            $browser->getCookieJar()->clear();

            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            $browser->request('GET', '/en/puzzled/2026/player3');
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $content, 'The public page does not tell the shared result - it is no canary.');
            $this->assertCarriesNothingOfA($content, $secrets, 'the public page');
        }
    }
}
