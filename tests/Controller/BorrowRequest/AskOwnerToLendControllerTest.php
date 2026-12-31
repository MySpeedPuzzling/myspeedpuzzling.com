<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\BorrowRequest;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UsedUpLimits;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * "Ask to borrow" on a favorite's collection page (docs/features/wishlist-availability.md "From a favorite's
 * collection"): one puzzle, no wish needed, and the owner sees who waits for it before selling it.
 */
final class AskOwnerToLendControllerTest extends WebTestCase
{
    use BorrowSeeding;
    use UsedUpLimits;

    private const array MODAL = ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'];

    private KernelBrowser $browser;
    private string $asker;
    private string $owner;
    private string $puzzle;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->asker = $this->seedPlayer('Jana <b>', userId: 'test|asks-owner');
        // A member with a public collection: they can sell
        $this->owner = PlayerFixture::PLAYER_WITH_STRIPE;
        $this->puzzle = $this->seedPuzzleOfABrand('Lighthouse at Dusk');
        $this->seedCollectionVisibility($this->owner, true);
        $this->seedOwned($this->owner, $this->puzzle);
        $this->seedFavorite($this->asker, $this->owner);
        $this->borrowDatabase()->executeStatement("UPDATE player SET name = 'Anna <b>' WHERE id = :id", ['id' => $this->owner]);
        TestingLogin::asPlayer($this->browser, $this->asker);
    }

    public function testAskFromTheCardAndTheOwnerSeesItBeforeSelling(): void
    {
        $lent = $this->seedPuzzleOfABrand('Lent already');
        $this->seedOwned($this->owner, $lent);
        $this->seedLentOut($this->owner, $lent);
        $mineToo = $this->seedPuzzleOfABrand('I have it too');
        $this->seedOwned($this->owner, $mineToo);
        $this->seedOwned($this->asker, $mineToo);

        $crawler = $this->browser->request('GET', $this->page());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter("#ask-owner-{$this->puzzle} a[href='{$this->url()}'][data-turbo-frame=modal-frame]"));
        self::assertCount(0, $crawler->filter("#ask-owner-{$lent} a"), 'Lent out: nothing to ask for');
        self::assertCount(0, $crawler->filter("#ask-owner-{$mineToo}"), 'The viewer has it already');
        self::assertCount($crawler->filter('.ask-owner > a')->count(), $crawler->filter('.puzzle-row-side-asks'), 'On a narrow phone only a row with the button gives it a line of its own');
        self::assertCount(0, $crawler->filter(".puzzle-row-side-asks > #ask-owner-{$lent}"));
        self::assertCount(1, $crawler->filter(".puzzle-row-side-asks > #ask-owner-{$this->puzzle}:not(.ask-owner-asked)"));

        $crawler = $this->browser->request('GET', $this->url(), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter("turbo-frame#modal-frame form[action='{$this->url()}'] textarea[name=note]"));

        self::assertStringNotContainsString('Anna <b>', (string) $this->browser->getResponse()->getContent());

        $sendId = Uuid::uuid7()->toString();

        // Sent twice (a double tap): one request
        for ($tap = 0; $tap < 2; $tap++) {
            $this->browser->request('POST', $this->url(), ['_token' => 'csrf-token', 'sendId' => $sendId, 'note' => 'Someday?'], server: self::MODAL);
            self::assertResponseIsSuccessful();
            $stream = (string) $this->browser->getResponse()->getContent();
            self::assertStringContainsString('target="ask-owner-' . $this->puzzle . '"', $stream);
            self::assertStringContainsString('Asked · waiting', $stream);
            self::assertStringContainsString('ask-owner-asked"', $stream, 'The longer words take the line sooner');
            self::assertStringContainsString('floating-message is-done', $stream);
            self::assertStringContainsString('Anna &lt;b&gt;', $stream);
            self::assertStringNotContainsString('Anna <b>', $stream);
        }

        self::assertSame(1, $this->requests());
        self::assertSame('Someday?', $this->borrowDatabase()->fetchOne('SELECT note FROM borrow_request WHERE asker_id = :id', ['id' => $this->asker]));

        $crawler = $this->browser->request('GET', $this->page());
        self::assertCount(1, $crawler->filter(".puzzle-row-side-asks > #ask-owner-{$this->puzzle}.ask-owner-asked [data-testid=ask-owner-asked]"));

        // The owner goes to sell it - in the modal and on the page
        TestingLogin::asPlayer($this->browser, $this->owner);

        $this->assertTheOwnerIsTold('/en/sell-swap/' . $this->puzzle . '/add');

        $this->seedBlock($this->owner, $this->asker);
        $crawler = $this->browser->request('GET', '/en/sell-swap/' . $this->puzzle . '/add');
        self::assertCount(0, $crawler->filter('[data-testid=sell-borrow-ask]'), 'A blocked player is named to nobody who blocked them');
        $this->borrowDatabase()->executeStatement('DELETE FROM user_block WHERE blocked_id = :id', ['id' => $this->asker]);

        // Listed before anybody asked: told when it is marked as sold
        $this->seedListing($this->owner, $this->puzzle);
        $listing = $this->borrowDatabase()->fetchOne('SELECT id FROM sell_swap_list_item WHERE player_id = :owner AND puzzle_id = :puzzle', ['owner' => $this->owner, 'puzzle' => $this->puzzle]);
        self::assertIsString($listing);
        $this->assertTheOwnerIsTold($this->path('sellswap_mark_sold', ['itemId' => $listing]));
    }

    /**
     * Not a favorite, a block either way, a collection that turned private, a puzzle that is not in it: one answer, and
     * nothing is sent.
     */
    public function testWhoMayNotAskGetsOneAndTheSameAnswer(): void
    {
        $notThere = $this->seedPuzzleOfABrand('Not in the collection');
        $answers = [$this->answers($notThere)];

        $this->seedBlock($this->owner, $this->asker);
        $answers[] = $this->answers($this->puzzle);
        $this->borrowDatabase()->executeStatement('DELETE FROM user_block WHERE blocked_id = :id', ['id' => $this->asker]);

        $this->seedCollectionVisibility($this->owner, false);
        $answers[] = $this->answers($this->puzzle);
        $this->seedCollectionVisibility($this->owner, true);

        $this->borrowDatabase()->executeStatement("UPDATE player SET favorite_players = '[]' WHERE id = :id", ['id' => $this->asker]);
        $answers[] = $this->answers($this->puzzle);
        self::assertCount(0, $this->browser->request('GET', $this->page())->filter('[data-testid=ask-owner]'));

        self::assertCount(1, array_unique($answers));
        self::assertStringContainsString("can't be asked for", html_entity_decode($answers[0], ENT_QUOTES));
        self::assertSame(0, $this->requests());
    }

    public function testOverTheHourlyLimitTheWindowStaysWithWhatWasTyped(): void
    {
        $this->useUp('limiter.borrow_request', $this->asker);
        $sendId = Uuid::uuid7()->toString();

        foreach ([self::MODAL, ['HTTP_ORIGIN' => 'http://localhost']] as $server) {
            $crawler = $this->browser->request('POST', $this->url(), ['_token' => 'csrf-token', 'sendId' => $sendId, 'note' => 'Someday <b>?'], server: $server);

            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('a lot of borrow requests in the last hour', $crawler->filter('[role=alert]')->text());
            self::assertSame('Someday <b>?', $crawler->filter('textarea[name=note]')->text());
            self::assertSame($sendId, $crawler->filter('input[name=sendId]')->attr('value'));
        }

        self::assertSame(0, $this->requests());
    }

    public function testOnlyFromOurOwnPages(): void
    {
        $this->browser->request('POST', $this->url(), ['_token' => 'csrf-token', 'sendId' => Uuid::uuid7()->toString()], server: ['HTTP_ORIGIN' => 'https://evil.example']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->requests());
    }

    public function testAGuestAndTheOwnerSeeNoButton(): void
    {
        TestingLogin::asPlayer($this->browser, $this->owner);
        self::assertCount(0, $this->browser->request('GET', $this->page())->filter('[id^=ask-owner-]'));

        $this->browser->getCookieJar()->clear();
        self::assertCount(0, $this->browser->request('GET', $this->page())->filter('[id^=ask-owner-]'));
    }

    /**
     * What the modal and the send say, without the puzzle's own name and ids.
     */
    private function answers(string $puzzleId): string
    {
        $crawler = $this->browser->request('GET', $this->url($puzzleId), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form'));
        $modal = $crawler->filter('.modal-body p')->last()->text();

        $this->browser->request('POST', $this->url($puzzleId), ['_token' => 'csrf-token', 'sendId' => Uuid::uuid7()->toString()], server: self::MODAL);
        self::assertResponseIsSuccessful();
        preg_match('/<turbo-stream action="append" target="toast-container">.*?<\/turbo-stream>/s', (string) $this->browser->getResponse()->getContent(), $toast);
        self::assertNotEmpty($toast);

        return $modal . '|' . trim((string) preg_replace('/\s+/', ' ', strip_tags($toast[0])));
    }

    private function assertTheOwnerIsTold(string $url): void
    {
        foreach (['modal-frame', ''] as $frame) {
            $crawler = $this->browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => $frame]);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('Jana <b> would like to borrow this puzzle.', $crawler->filter('[data-testid=sell-borrow-ask]')->text());
        }
    }

    /**
     * @param array<string, string> $parameters
     */
    private function path(string $route, array $parameters): string
    {
        return self::getContainer()->get(RouterInterface::class)->generate($route, [...$parameters, '_locale' => 'en']);
    }

    private function seedPuzzleOfABrand(string $name): string
    {
        $puzzleId = $this->seedPuzzle(500, $name);
        $this->borrowDatabase()->executeStatement('UPDATE puzzle SET manufacturer_id = (SELECT id FROM manufacturer ORDER BY id LIMIT 1) WHERE id = :id', ['id' => $puzzleId]);

        return $puzzleId;
    }

    private function page(): string
    {
        return '/en/puzzle-collection/' . $this->owner;
    }

    private function url(null|string $puzzleId = null): string
    {
        return '/en/borrow-from/' . $this->owner . '/' . ($puzzleId ?? $this->puzzle);
    }

    private function requests(): int
    {
        $count = $this->borrowDatabase()->fetchOne('SELECT COUNT(*) FROM borrow_request WHERE asker_id = :id', ['id' => $this->asker]);
        self::assertIsInt($count);

        return $count;
    }
}
