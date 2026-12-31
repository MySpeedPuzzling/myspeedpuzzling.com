<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\CollectionListAnswers;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * "In the collection of [organization] · Ask to borrow" on the wishlist (docs/features/collections/organization-collections.md
 * O29): only for the list's owner, only of organizations they follow, only of collections whose team switched it on and that
 * the owner may see. A visitor of a public wishlist learns nothing of it - it would tell whom the owner follows.
 */
final class OrganizationsOnWishlistTest extends WebTestCase
{
    use BorrowSeeding;

    private const array FRAME = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost'];
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LINE = '[data-testid="wishlist-organization"]';
    private const string ASK = '[data-testid="wishlist-organization-ask"]';

    private KernelBrowser $browser;
    private string $wisher;
    private string $lighthouse;
    private string $shelf;
    private string $page;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // Asking is free: the wisher has no membership
        $this->wisher = $this->seedPlayer('Jana', userId: 'test|wisher');
        $this->lighthouse = $this->seedPuzzle(1000, 'Lighthouse at Dusk', $this->seedManufacturer('Pebble Brand'));
        $this->seedWished($this->wisher, $this->lighthouse);
        $this->shelf = $this->seedOrganizationShelf(OrganizationFixture::ORGANIZATION_RIVERBEND, self::HOLDER, 'public', true);
        $this->seedOwned(self::HOLDER, $this->lighthouse, $this->shelf);
        $this->seedFollowed($this->wisher, OrganizationFixture::ORGANIZATION_RIVERBEND);
        $this->page = '/en/wish-list/' . $this->wisher;
    }

    public function testTheOwnerSeesWhoHasItAndAsksFromTheirWishlist(): void
    {
        // Pills are there from four puzzles on
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->seedWished($this->wisher, $this->seedPuzzle(1000, 'Nobody Has ' . $name));
        }

        TestingLogin::asPlayer($this->browser, $this->wisher);
        $crawler = $this->browser->request('GET', $this->page);
        self::assertResponseIsSuccessful();
        $card = $this->card($crawler);
        self::assertStringContainsString('In the collection of ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $card->filter(self::LINE)->text());
        self::assertCount(1, $card->filter(self::LINE . ' a'), 'The ask is the only link in the line');
        self::assertSame('1', $card->attr('data-organizations'));
        self::assertCount(1, $crawler->filter(self::LINE));
        self::assertSame('1', $crawler->filter('.filter-bar > [data-filter-pill="organizations"] .filter-pill-n')->first()->text());

        $ask = (string) $card->filter(self::ASK)->attr('href');
        $window = $this->browser->request('GET', $ask, server: self::FRAME);
        self::assertStringContainsString('Lighthouse at Dusk', $window->text());
        $this->browser->submit($window->filter('form')->form());
        self::assertResponseRedirects($this->page);
        self::assertSame($this->shelf, $this->database()->fetchOne('SELECT item.collection_id FROM borrow_request_item item JOIN borrow_request request ON request.id = item.request_id WHERE request.asker_id = :wisher', ['wisher' => $this->wisher]));

        $card = $this->card($this->browser->request('GET', $this->page));
        self::assertStringContainsString('Asked ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME . ' · waiting', $card->text());
        self::assertCount(0, $card->filter(self::LINE), 'Where the ask stands is all there is to say');
    }

    public function testWhatIsNotNamed(): void
    {
        $this->sign();
        self::assertCount(1, $this->lines(), 'No line - no canary.');
        $shelf = ['id' => $this->shelf];
        $riverbend = ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND];

        foreach (
            [
            'the switch is off' => ['collection', ['shown_to_followers' => 'false'], ['shown_to_followers' => 'true'], $shelf],
            'only the team sees the collection' => ['collection', ['visibility' => 'private'], ['visibility' => 'public'], $shelf],
            'shared with others' => ['collection', ['visibility' => 'shared'], ['visibility' => 'public'], $shelf],
            'a draft organization' => ['organization', ['is_draft' => 'true'], ['is_draft' => 'false'], $riverbend],
            'a secret puzzle' => ['puzzle', ['hide_until' => '2099-01-01 00:00:00'], ['hide_until' => null], ['id' => $this->lighthouse]],
            ] as $why => [$table, $change, $back, $row]
        ) {
            $this->database()->update($table, $change, $row);
            self::assertCount(0, $this->lines(), $why);
            $this->database()->update($table, $back, $row);
        }

        foreach (
            [
            'on the team' => ['organization_maintainer', ['organization_id' => $riverbend['id'], 'player_id' => $this->wisher]],
            'its librarian' => ['collection_librarian', ['id' => Uuid::uuid7()->toString(), 'collection_id' => $this->shelf, 'player_id' => $this->wisher, 'added_at' => TestClock::sqlParameter()]],
            'it is mine' => ['collection_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => $this->wisher, 'puzzle_id' => $this->lighthouse, 'added_at' => TestClock::sqlParameter()]],
            ] as $why => [$table, $row]
        ) {
            $this->database()->insert($table, $row);
            self::assertCount(0, $this->lines(), $why);
            $this->database()->delete($table, array_diff_key($row, ['added_at' => 1]));
        }

        self::assertCount(1, $this->lines(), 'Everything is back as it was.');
        $this->database()->delete('followed_competition', ['player_id' => $this->wisher]);
        self::assertCount(0, $this->lines(), 'not followed');
    }

    public function testACollectionSharedWithMe(): void
    {
        $this->database()->update('collection', ['visibility' => 'shared'], ['id' => $this->shelf]);
        $this->database()->insert('collection_viewer', ['id' => Uuid::uuid7()->toString(), 'owner_id' => self::HOLDER, 'collection_id' => $this->shelf, 'viewer_id' => $this->wisher, 'added_at' => TestClock::sqlParameter()]);
        $this->sign();

        self::assertCount(1, $this->lines());
    }

    public function testLentOutIsSaidButNotToWhom(): void
    {
        $this->lendOut($this->shelf, OrganizationFixture::ORGANIZATION_RIVERBEND);
        $this->sign();
        $crawler = $this->browser->request('GET', $this->page);

        self::assertStringContainsString('Lent out right now', $crawler->filter(self::LINE)->text());
        self::assertCount(0, $crawler->filter(self::ASK));
        self::assertSame('0', $this->card($crawler)->attr('data-organizations'), 'The filter is for what can be borrowed now');
        self::assertStringNotContainsString('Numbat Borrower', (string) $this->browser->getResponse()->getContent());
    }

    public function testTwoOrganizationsSayTheirNameEachAndMoreWaitBehindTheFirst(): void
    {
        $second = $this->anotherOrganization('Aspen Puzzle Club');
        $this->sign();
        $this->lendOut($second, null);
        $names = static fn (Crawler $lines): array => $lines->each(static fn (Crawler $line): string => str_replace('In the collection of ', '', $line->filter('span')->first()->text()));

        // At home before lent out
        $crawler = $this->browser->request('GET', $this->page);
        self::assertSame([OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, 'Aspen Puzzle Club'], $names($crawler->filter(self::LINE)));
        self::assertCount(0, $crawler->filter('[data-testid="wishlist-organizations-more"]'));

        $this->anotherOrganization('Birch Puzzle Club');
        $crawler = $this->browser->request('GET', $this->page);
        $more = $crawler->filter('[data-testid="wishlist-organizations-more"]');
        self::assertSame('and 2 more', $more->filter('summary')->text());
        self::assertSame([OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, 'Aspen Puzzle Club'], $names($more->filter(self::LINE)));
        self::assertSame('Birch Puzzle Club', $names($crawler->filter(self::LINE))[0]);
        self::assertSame('2', $this->card($crawler)->attr('data-organizations'));
    }

    /**
     * The wishlist has been open for a while. One answer for whatever is no longer possible, a made-up id among them, so it
     * tells nobody which it was
     */
    public function testATapOnWhatIsNoLongerPossibleSaysSo(): void
    {
        $this->sign();
        $ask = (string) $this->browser->request('GET', $this->page)->filter(self::ASK)->attr('href');
        $database = $this->database();
        $shelf = ['id' => $this->shelf];
        $answers = [];

        foreach (
            [
            'private now' => [
                static fn (): int|string => $database->update('collection', ['visibility' => 'private'], $shelf),
                static fn (): int|string => $database->update('collection', ['visibility' => 'public'], $shelf),
            ],
            'detached' => [
                static fn (): int|string => $database->update('collection', ['organization_id' => null], $shelf),
                static fn (): int|string => $database->update('collection', ['organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND], $shelf),
            ],
            'a draft again' => [
                static fn (): int|string => $database->update('organization', ['is_draft' => 'true'], ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]),
                static fn (): int|string => $database->update('organization', ['is_draft' => 'false'], ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]),
            ],
            'secret meanwhile' => [
                fn (): int|string => $database->update('puzzle', ['hide_until' => '2099-01-01 00:00:00'], ['id' => $this->lighthouse]),
                fn (): int|string => $database->update('puzzle', ['hide_until' => null], ['id' => $this->lighthouse]),
            ],
            'taken out of it' => [
                static fn (): int|string => $database->delete('collection_item', ['collection_id' => $shelf['id']]),
                static fn (): int => 0,
            ],
            'deleted' => [
                static fn (): int|string => $database->delete('collection', $shelf),
                static fn (): int => 0,
            ],
            ] as $why => [$change, $back]
        ) {
            $change();
            $answers[$why] = $this->tap($ask);
            $back();
        }

        $answers['never there'] = $this->tap(str_replace($this->shelf, Uuid::uuid7()->toString(), $ask));
        self::assertCount(1, array_unique($answers), 'The answers differ: ' . implode(', ', array_keys($answers)));
        $answer = reset($answers);
        self::assertStringContainsString('This puzzle can not be asked for right now.', $answer);
        self::assertStringNotContainsString('Lighthouse', $answer);
        self::assertStringNotContainsString('Riverbend', $answer);
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM borrow_request WHERE asker_id = :wisher', ['wisher' => $this->wisher]));

        // Without the way back to a wishlist it stays what it was
        $this->browser->request('GET', (string) strtok($ask, '?'), server: self::FRAME);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * From the window: the page under it stays at the row (stay_in_place.js). What was not asked for is said in the window
     */
    public function testSentFromTheWindowThePageStaysAtTheRow(): void
    {
        $this->sign();
        $ask = (string) $this->browser->request('GET', $this->page)->filter(self::ASK)->attr('href');
        $form = $this->browser->request('GET', $ask, server: self::FRAME)->filter('form')->form();
        self::assertNull($form->getFormNode()->attributes->getNamedItem('data-turbo-frame'), 'It is sent in its window');
        $turbo = self::FRAME + ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];

        $this->browser->submit($form, serverParameters: $turbo);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', (string) $this->browser->getResponse()->getContent());
        self::assertStringContainsString('Asked', $this->browser->request('GET', $this->page)->filter('[data-flash="success"]')->text());

        $form['sendId'] = Uuid::uuid7()->toString();
        $this->browser->submit($form, serverParameters: $turbo);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('<turbo-stream', (string) $this->browser->getResponse()->getContent());
        self::assertCount(1, $this->browser->getCrawler()->filter('turbo-frame#modal-frame [data-testid="organization-collection-ask-unavailable"]'));
        self::assertCount(0, $this->browser->request('GET', $this->page)->filter('[data-flash="warning"]'));
    }

    public function testWhatWasTypedStaysWhenTooManyRequestsWereSent(): void
    {
        $this->sign();
        $ask = (string) $this->browser->request('GET', $this->page)->filter(self::ASK)->attr('href');
        $form = $this->browser->request('GET', $ask, server: self::FRAME)->filter('form')->form();
        $form['note'] = 'For the holidays <3';
        /** @var RateLimiterFactoryInterface $limiter */
        $limiter = self::getContainer()->get('limiter.borrow_request');
        $limiter->create($this->wisher)->consume($limiter->create($this->wisher)->consume(0)->getRemainingTokens());

        $window = $this->browser->submit($form, serverParameters: self::FRAME);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('a lot of borrow requests', $window->filter('turbo-frame#modal-frame [role=alert]')->text());
        self::assertSame('For the holidays <3', $window->filter('#ask-note')->text());
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM borrow_request WHERE asker_id = :wisher', ['wisher' => $this->wisher]));
    }

    /**
     * Following and the switch decide what the wishlist names, not who may ask: the collection's own page offers the same
     */
    public function testAFollowTakenBackOrTheSwitchTurnedOffStillLetsTheRequestGo(): void
    {
        $this->sign();
        $ask = (string) $this->browser->request('GET', $this->page)->filter(self::ASK)->attr('href');

        foreach (
            [
            'follow taken back' => fn (): int|string => $this->database()->delete('followed_competition', ['player_id' => $this->wisher]),
            'switched off' => fn (): int|string => $this->database()->update('collection', ['shown_to_followers' => 'false'], ['id' => $this->shelf]),
            ] as $why => $change
        ) {
            $change();
            $window = $this->browser->request('GET', $ask, server: self::FRAME);
            self::assertResponseIsSuccessful($why);
            $this->browser->submit($window->filter('form')->form());
            self::assertResponseRedirects($this->page, message: $why);
            self::assertSame(1, $this->database()->delete('borrow_request', ['asker_id' => $this->wisher]), $why);
        }
    }

    public function testAVisitorIsToldNothing(): void
    {
        $visitor = $this->seedPlayer('Petra', userId: 'test|visitor');
        // The visitor follows it as well: it is about whose list it is
        $this->seedFollowed($visitor, OrganizationFixture::ORGANIZATION_RIVERBEND);
        $this->database()->update('player', ['wish_list_visibility' => 'public'], ['id' => $this->wisher]);
        $wishes = '/en/collection/' . $this->wishlistCollection('public');

        foreach (['a guest' => null, 'another player' => $visitor] as $who => $viewer) {
            if ($viewer !== null) {
                TestingLogin::asPlayer($this->browser, $viewer);
            }

            $seen = [];

            foreach (['true', 'false'] as $switch) {
                $this->database()->update('collection', ['shown_to_followers' => $switch], ['id' => $this->shelf]);
                $contents = '';

                foreach ([$this->page, $wishes] as $page) {
                    $this->browser->request('GET', $page);
                    self::assertResponseIsSuccessful();
                    $contents .= $this->browser->getResponse()->getContent();
                    $contents .= CollectionListAnswers::everything($this->browser, $page, [$this->lighthouse]);
                }

                self::assertStringContainsString('Lighthouse at Dusk', $contents, "No canary: {$who} does not see the wish.");

                foreach (['data-organizations', 'wishlist-organization', 'Riverbend', $this->shelf, '"organizations"'] as $ownersOnly) {
                    self::assertStringNotContainsString($ownersOnly, $contents, $who);
                }

                // A form's token is another one every time, and the page says the second it was made
                $seen[$switch] = preg_replace(['~name="_token" value="[^"]*"~', '~name="msp-rendered-at" content="\d+"~'], '', $contents);
            }

            self::assertSame($seen['true'], $seen['false'], "The page tells {$who} about the switch.");
        }
    }

    public function testAWishlistCollectionSaysTheSameInThePageAndInWhatItFetches(): void
    {
        $id = $this->wishlistCollection('private');
        $page = '/en/collection/' . $id;
        $this->sign();
        $card = $this->card($this->browser->request('GET', $page), 'library-collection-');
        self::assertCount(1, $card->filter(self::LINE));
        self::assertSame('1', $card->attr('data-organizations'));

        // The window leads back here
        $this->browser->submit($this->browser->request('GET', (string) $card->filter(self::ASK)->attr('href'), server: self::FRAME)->filter('form')->form());
        self::assertResponseRedirects($page);
        $this->database()->delete('borrow_request', ['asker_id' => $this->wisher]);

        $this->browser->request('GET', '/en/collection-list/' . $id . '/data.json');
        /** @var array{wishes: list<list<int>>} $data */
        $data = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([[0, 0, 0, 1]], $data['wishes']);

        $this->browser->request('GET', '/en/collection-list/' . $id . '/rows?ids=' . $this->lighthouse);
        $rows = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('data-organizations="1"', $rows);
        self::assertStringContainsString('In the collection of', $rows);
    }

    public function testTheTeamSwitchesIt(): void
    {
        $manage = '/en/collection/' . $this->shelf . '/organization';
        $isOn = fn (): mixed => $this->database()->fetchOne('SELECT shown_to_followers FROM collection WHERE id = :id', ['id' => $this->shelf]);
        TestingLogin::asPlayer($this->browser, self::HOLDER);
        $crawler = $this->browser->request('GET', $manage);
        $form = $crawler->filter('[data-testid="organization-collection-followers"] form');
        self::assertCount(1, $form->filter('input[name="shownToFollowers"][checked]'));
        self::assertCount(0, $crawler->filter('[data-testid="organization-collection-followers-private"]'));
        $token = (string) $form->filter('input[name="_token"]')->attr('value');
        $autosave = ['HTTP_' . strtoupper(str_replace('-', '_', SettingsAutosave::HEADER)) => '1'];

        // A switch that is off is not sent
        $this->browser->request('POST', $manage, ['_token' => $token, 'action' => 'followers'], server: $autosave);
        self::assertSame('{"saved":true}', $this->browser->getResponse()->getContent());
        self::assertFalse($isOn());

        // Without the script
        $this->browser->request('POST', $manage, ['_token' => $token, 'action' => 'followers', 'shownToFollowers' => '1']);
        self::assertResponseRedirects($manage);
        self::assertTrue($isOn());

        $this->database()->update('collection', ['visibility' => 'private'], ['id' => $this->shelf]);
        self::assertCount(1, $this->browser->request('GET', $manage)->filter('[data-testid="organization-collection-followers-private"]'));

        // The keeper's own again: given to an organization once more it starts switched off
        $this->browser->request('POST', $manage, ['_token' => $token, 'action' => 'detach']);
        self::assertFalse($isOn());
        $this->browser->request('POST', $manage, ['_token' => $token, 'action' => 'followers', 'shownToFollowers' => '1'], server: $autosave);
        self::assertSame('{"saved":false}', $this->browser->getResponse()->getContent());
        self::assertFalse($isOn());
    }

    /**
     * Asked in the window and once more by a form opened before
     */
    private function tap(string $ask): string
    {
        $this->browser->request('POST', $ask, ['_token' => 'csrf-token', 'sendId' => Uuid::uuid7()->toString()], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects($this->page);
        self::assertStringContainsString('This puzzle can not be asked for right now.', $this->browser->followRedirect()->text());

        $this->browser->request('GET', $ask, server: self::FRAME);
        self::assertResponseIsSuccessful();

        return (string) $this->browser->getResponse()->getContent();
    }

    private function sign(): void
    {
        TestingLogin::asPlayer($this->browser, $this->wisher);
    }

    private function lines(): Crawler
    {
        $crawler = $this->browser->request('GET', $this->page);
        self::assertResponseIsSuccessful();

        return $crawler->filter(self::LINE);
    }

    private function card(Crawler $page, string $prefix = 'library-wishlist-'): Crawler
    {
        $card = $page->filter('#' . $prefix . $this->lighthouse);
        self::assertCount(1, $card);

        return $card;
    }

    private function wishlistCollection(string $visibility): string
    {
        $id = $this->seedCustomCollection($this->wisher, false);
        $this->database()->update('collection', ['type' => 'wishlist', 'visibility' => $visibility, 'name' => 'For my birthday'], ['id' => $id]);
        $this->seedOwned($this->wisher, $this->lighthouse, $id);

        return $id;
    }

    /**
     * @return string its collection, which has the puzzle
     */
    private function anotherOrganization(string $name): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database()->insert('organization', ['id' => $id, 'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)), 'created_at' => TestClock::sqlParameter(), 'approved_at' => TestClock::sqlParameter()]);
        $shelf = $this->seedOrganizationShelf($id, self::HOLDER, 'public', true);
        $this->seedOwned(self::HOLDER, $this->lighthouse, $shelf);
        $this->seedFollowed($this->wisher, $id);

        return $shelf;
    }

    private function lendOut(string $shelf, null|string $organizationId): void
    {
        $organizationId ??= $this->database()->fetchOne('SELECT organization_id FROM collection WHERE id = :id', ['id' => $shelf]);
        $this->seedLentOut(self::HOLDER, $this->lighthouse, 'Numbat Borrower');
        $this->database()->update('lent_puzzle', ['owner_player_id' => null, 'organization_id' => $organizationId, 'collection_id' => $shelf], ['puzzle_id' => $this->lighthouse]);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
