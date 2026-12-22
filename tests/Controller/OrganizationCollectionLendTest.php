<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Lending from an organization's collection (docs/features/collections/organization-collections.md O7, O20): the picker
 * offers favourites and the player search, a typed #code and a plain name still work, and the team member may borrow the
 * club's puzzle themselves - while a player's own lend to themselves stays refused.
 */
final class OrganizationCollectionLendTest extends WebTestCase
{
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;
    private const string LEND_URL = '/en/collection/' . self::COLLECTION . '/lend/' . self::PUZZLE;

    public function testTheTeamPicksAPersonTypesOneOrBorrowsItThemselves(): void
    {
        $browser = self::createClient();
        $this->database()->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => self::COLLECTION]);

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::LEND_URL);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="organization-collection-out"]'));
        $picker = $crawler->filter('select[name="lend_puzzle_form[borrowerCode]"]');
        self::assertCount(1, $picker);
        // The team member's favourites at once, everybody else while typing
        self::assertCount(1, $picker->filter('option[value="#PLAYER1"]'));
        self::assertStringContainsString('/player-search-autocomplete/?format=co-puzzler', (string) $picker->attr('data-multiscan-picker-search-url-value'));

        // "Borrow it myself": needs nobody picked
        $browser->submit($crawler->filter('[data-testid="organization-collection-borrow-myself"]')->form());
        self::assertResponseRedirects('/en/collection/' . self::COLLECTION);
        self::assertSame(['player' => self::TEAM, 'name' => null], $this->holder());
        $browser->followRedirect();
        self::assertStringContainsString('borrowed from ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, (string) $browser->getResponse()->getContent());

        // Handed on to a typed #code (any case), then to somebody without an account
        $this->lendTo($browser, '#player1');
        self::assertSame(['player' => PlayerFixture::PLAYER_REGULAR, 'name' => null], $this->holder());
        $this->lendTo($browser, 'Wanda Withoutaccount');
        self::assertSame(['player' => null, 'name' => 'Wanda Withoutaccount'], $this->holder());
    }

    public function testBorrowingItMyselfNeverTakesThePuzzleFromWhoeverHasIt(): void
    {
        $browser = self::createClient();
        $this->database()->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => self::COLLECTION]);

        // The holder of the collection is one of the team: they borrow from the club like anybody of it. Their window was
        // open while a teammate lent the puzzle out
        TestingLogin::asPlayer($browser, self::HOLDER);
        $openWindow = $browser->request('GET', self::LEND_URL)->filter('[data-testid="organization-collection-borrow-myself"]')->form();
        TestingLogin::asPlayer($browser, self::TEAM);
        $this->lendTo($browser, '#player1');

        TestingLogin::asPlayer($browser, self::HOLDER);
        $browser->submit($openWindow);
        self::assertSame(['player' => PlayerFixture::PLAYER_REGULAR, 'name' => null], $this->holder());
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME . ' has this puzzle right now. Record its return first', $browser->followRedirect()->text());

        // The own #code typed into the picker is the same thing
        $this->lendTo($browser, '#player4');
        self::assertSame(['player' => PlayerFixture::PLAYER_REGULAR, 'name' => null], $this->holder());

        // The window says it is out: lending hands it on, borrowing is not offered
        $window = $browser->request('GET', self::LEND_URL);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME . ' has it right now', $window->filter('[data-testid="organization-collection-out"]')->text());
        self::assertCount(0, $window->filter('[data-testid="organization-collection-borrow-myself"]'));

        // At home again: theirs
        $this->database()->executeStatement('DELETE FROM lent_puzzle WHERE organization_id = :org', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        $browser->submit($openWindow);
        self::assertSame(['player' => self::HOLDER, 'name' => null], $this->holder());
        self::assertStringContainsString('You have it right now', $browser->request('GET', self::LEND_URL)->filter('[data-testid="organization-collection-out"]')->text());
    }

    public function testAPlayersOwnLendToThemselvesStaysRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::HOLDER);
        $before = $this->database()->fetchOne('SELECT COUNT(*) FROM lent_puzzle');

        $form = $browser->request('GET', '/en/lend/' . self::PUZZLE)->filter('form[name="lend_puzzle_form"]')->form();
        $browser->submit($form, ['lend_puzzle_form[borrowerCode]' => '#player4']);

        self::assertSame($before, $this->database()->fetchOne('SELECT COUNT(*) FROM lent_puzzle'));
        self::assertFalse($this->database()->fetchOne(
            'SELECT 1 FROM lent_puzzle WHERE owner_player_id = :player AND current_holder_player_id = :player',
            ['player' => self::HOLDER],
        ));
    }

    private function lendTo(KernelBrowser $browser, string $borrower): void
    {
        // What is typed becomes an option in the browser only
        $form = $browser->request('GET', self::LEND_URL)->filter('[data-testid="organization-collection-lend-submit"]')->form();
        $form->disableValidation();
        $browser->submit($form, ['lend_puzzle_form[borrowerCode]' => $borrower]);
        self::assertResponseRedirects('/en/collection/' . self::COLLECTION);
    }

    /**
     * @return array{player: null|string, name: null|string}
     */
    private function holder(): array
    {
        $row = $this->database()->fetchAssociative(
            'SELECT current_holder_player_id AS player, current_holder_name AS name FROM lent_puzzle WHERE organization_id = :org AND puzzle_id = :puzzle',
            ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'puzzle' => self::PUZZLE],
        );
        self::assertIsArray($row);
        /** @var array{player: null|string, name: null|string} $row */

        return $row;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
