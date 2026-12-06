<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Services\ShelfLabelQrCode;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StandardCustomField;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Shelf labels (docs/features/collections/home-collection/README.md "Owner tools"). COLLECTION_PUBLIC is
 * PLAYER_WITH_STRIPE's (a member's) with 8 puzzles; COLLECTION_PRIVATE is PLAYER_REGULAR's (no membership).
 */
final class CollectionLabelsTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LABELS = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC . '/labels';
    private const array NATIVE_USER_AGENTS = [
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS; Hotwire Native iOS; Turbo Native iOS; bridge-components: []',
        'MySpeedPuzzling Android; Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36',
    ];

    public function testTheOwnerPrintsTheWholeCollection(): void
    {
        $browser = $this->signedIn(self::OWNER);
        $crawler = $browser->request('GET', self::LABELS);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame('noindex, nofollow', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertCount(1, $crawler->filter('meta[name="robots"][content="noindex, nofollow"]'));

        self::assertCount(8, $crawler->filter('[data-testid="label"]'));
        self::assertCount(8, $crawler->filter('[data-testid="label-qr"] svg path'));
        self::assertSame('8 labels', trim($crawler->filter('[data-testid="labels-count"]')->text()));
        self::assertCount(1, $crawler->filter('#label-size-small[checked]'));
        self::assertCount(1, $crawler->filter('[data-testid="labels-print"]'));
        // No site chrome
        self::assertCount(0, $crawler->filter('nav.navbar, footer'));

        $label = $crawler->filter('[data-testid="label"][data-puzzle-id="' . PuzzleFixture::PUZZLE_1000_05 . '"]');
        self::assertSame('Puzzle 10', $label->filter('.label-name')->text());
        self::assertStringContainsString('1000 pieces', $label->filter('.label-meta')->text());
        self::assertSame('4005556174812', $label->filter('[data-testid="label-ean"]')->text());
        self::assertSame('eager', $label->filter('img')->attr('loading') ?? 'eager');
    }

    public function testTheQrLeadsToYourCopyOfThatItem(): void
    {
        $browser = $this->signedIn(self::OWNER);
        $crawler = $browser->request('GET', self::LABELS);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $itemId = $scenario->itemId(self::OWNER, PuzzleFixture::PUZZLE_500_01, CollectionFixture::COLLECTION_PUBLIC);
        self::assertIsString($itemId);

        $qr = self::getContainer()->get(ShelfLabelQrCode::class);
        $url = $qr->url($itemId, 'en');
        self::assertSame('http://localhost/en/my-data/puzzle/' . $itemId, $url);

        self::assertCount(1, $crawler->filter('[data-puzzle-id="' . PuzzleFixture::PUZZLE_500_01 . '"] [data-testid="label-qr"] svg'));
        self::assertStringContainsString(ShelfLabelQrCode::draw($url), (string) $browser->getResponse()->getContent());
    }

    public function testWhereItIsIsPrintedWhenTheOwnerHasIt(): void
    {
        $browser = $this->signedIn(self::OWNER);
        $scenario = new CustomFieldsScenario(self::getContainer());
        $where = $scenario->readyMade(self::OWNER, StandardCustomField::WhereItIs);
        $itemId = $scenario->itemId(self::OWNER, PuzzleFixture::PUZZLE_300, CollectionFixture::COLLECTION_PUBLIC);
        self::assertIsString($itemId);
        $scenario->setItemValues($itemId, self::OWNER, [$where => 'Shelf B, top']);

        $browser->request('GET', self::LABELS);
        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', self::LABELS);

        self::assertSame(['Shelf B, top'], $crawler->filter('[data-testid="label-where"]')->each(static fn (Crawler $where): string => $where->text()));
        self::assertSame('Shelf B, top', $crawler->filter('[data-puzzle-id="' . PuzzleFixture::PUZZLE_300 . '"] [data-testid="label-where"]')->text());
        // The signed-in page's own (4), the player's collections, the items, the "Where it is" values
        $this->assertQueryCountAtMost($browser, 7, 'Shelf labels');
    }

    public function testAMemberPrintsTheTickedPuzzles(): void
    {
        $browser = $this->signedIn(self::OWNER);
        $crawler = $browser->request('POST', self::LABELS, [
            '_token' => 'csrf-token',
            'puzzleIds' => [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_1000_05, PuzzleFixture::PUZZLE_3000],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(
            $this->sorted([PuzzleFixture::PUZZLE_1000_05, PuzzleFixture::PUZZLE_500_01]),
            $this->sorted($crawler->filter('[data-testid="label"]')->each(static fn (Crawler $label): string => (string) $label->attr('data-puzzle-id'))),
        );
        self::assertSame('2 labels', trim($crawler->filter('[data-testid="labels-count"]')->text()));
    }

    public function testTheBarPrintsIntoANewTabWithoutTurbo(): void
    {
        $crawler = $this->signedIn(self::OWNER)->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);

        $button = $crawler->filter('form.collection-selection-bar .dropdown-menu button[formaction="' . self::LABELS . '"]');
        self::assertCount(1, $button);
        self::assertSame('_blank', $button->attr('formtarget'));
        self::assertSame('false', $button->attr('data-turbo'));
        self::assertSame(self::LABELS, $crawler->filter('[data-testid="collection-labels-link"]')->attr('href'));
    }

    public function testTheNativeAppsOfferNoLabelsPrintingThere(): void
    {
        foreach (self::NATIVE_USER_AGENTS as $userAgent) {
            $crawler = $this->signedIn(self::OWNER)->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC, server: ['HTTP_USER_AGENT' => $userAgent]);

            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('[data-testid="collection-labels-link"]'), $userAgent);
            self::assertCount(0, $crawler->filter('form.collection-selection-bar button[formaction="' . self::LABELS . '"]'), $userAgent);
            // The rest of the bar stays, Set a field included
            self::assertCount(1, $crawler->filter('form.collection-selection-bar button[formaction="/en/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/selected/set-field"]'), $userAgent);
        }
    }

    public function testEveryOwnerPrintsTheWholeCollectionOnlyMembersTheTickedOnes(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $own = '/en/collection/' . CollectionFixture::COLLECTION_PRIVATE . '/labels';

        $crawler = $browser->request('GET', $own);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('[data-testid="label"]')->count());

        $crawler = $browser->request('GET', '/en/collection/' . Collection::SYSTEM_ID . '/labels');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/en/puzzle-collection/' . PlayerFixture::PLAYER_REGULAR, (string) $crawler->filter('.controls a')->first()->attr('href'));

        $browser->request('POST', $own, ['puzzleIds' => [PuzzleFixture::PUZZLE_1500_01]]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnotherPlayersCollectionIsNotThereAndAGuestSignsIn(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::LABELS);
        self::assertResponseStatusCodeSame(404);

        $browser = $this->signedIn(self::OWNER);
        $browser->request('POST', '/en/collection/' . CollectionFixture::COLLECTION_PRIVATE . '/labels', ['puzzleIds' => [PuzzleFixture::PUZZLE_1500_01]]);
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $guest = self::createClient();
        $guest->request('GET', self::LABELS);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $guest->getResponse()->headers->get('Location'));
    }

    public function testTheDrawnCodeIsOnePathOfRuns(): void
    {
        $svg = ShelfLabelQrCode::draw('https://myspeedpuzzling.com/en/my-data/puzzle/019a1b2c-3d4e-7f00-8000-0123456789ab' . 'x');

        // A version 6 code (41 modules) and its quiet zone
        self::assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 45 45"', $svg);
        self::assertSame(1, substr_count($svg, '<path'));
        // A third of what bacon's own SVG renderer makes of it
        self::assertLessThan(7000, strlen($svg));
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
