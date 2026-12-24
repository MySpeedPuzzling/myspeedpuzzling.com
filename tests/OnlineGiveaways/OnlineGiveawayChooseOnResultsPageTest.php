<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineGiveaways;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Choosing a giveaway prize on the round's results page (docs/features/online-competitions/venue-parts.md §6 "As built:
 * choosing on the results page"): the signed-in winner - their row proven to be theirs - gets one coral button per
 * prize left, the POST answers 303 back to the page (never 200 - Turbo Drive) and goes through ChooseGiveawayPrize, so
 * a second choice changes nothing. Nobody else gets a form or can choose: not a visitor, not a player whose link to the
 * row is only a picked name, not another winner sending somebody else's win with their own valid form. Anonymous
 * visitors get the page as before, without a session cookie.
 */
final class OnlineGiveawayChooseOnResultsPageTest extends WebTestCase
{
    private const string FORM = 'form[data-online-giveaway-choose]';

    public function testTheWinnerChoosesOnTheResultsPageOnce(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $winnerId = OnlineGiveawaysScene::seed($database, prize: null);
        $this->addPrize($database, $winnerId, 'Puzzle mat');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', OnlineGiveawaysScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'), 'Never a shared cache');
        self::assertSelectorTextContains('[data-online-giveaway-own]', 'You won! Choose your prize');
        self::assertCount(2, $crawler->filter(self::FORM . ' button.btn-primary[data-online-giveaway-prize]'));
        self::assertSelectorNotExists('[data-online-giveaways-hint]', 'The winner choosing here needs no pointer to the personal link');

        $form = $crawler->filter(self::FORM)->selectButton('Puzzle mat')->form();
        $browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(OnlineGiveawaysScene::RESULTS_PAGE);
        self::assertSame(['label' => 'Puzzle mat', 'choice' => 'winner'], $this->chosen($database, $winnerId));

        $browser->followRedirect();
        self::assertSelectorTextContains('[data-flash="success"]', 'Your prize: Puzzle mat');
        self::assertSelectorNotExists(self::FORM);
        self::assertSelectorTextContains('[data-online-giveaways]', 'Puzzle mat');

        // The same form again (a double tap, a page restored from history): the handler refuses, nothing changes
        $browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(['label' => 'Puzzle mat', 'choice' => 'winner'], $this->chosen($database, $winnerId));
        $browser->followRedirect();
        self::assertSelectorExists('[data-flash="warning"]');
    }

    public function testNobodyElseChoosesForTheWinner(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $winnerId = OnlineGiveawaysScene::seed($database, prize: null);
        $prizeId = $database->fetchOne('SELECT prize.id FROM online_giveaway_prize prize INNER JOIN online_giveaway_winner w ON w.giveaway_id = prize.giveaway_id WHERE w.id = :id', ['id' => $winnerId]);
        self::assertIsString($prizeId);

        // A visitor: the list as before, the pointer to the personal link, no form, no session cookie
        $browser->request('GET', OnlineGiveawaysScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-online-giveaways]', 'choosing a prize');
        self::assertSelectorExists('[data-online-giveaways-hint]');
        self::assertSelectorNotExists(self::FORM);
        self::assertSame([], $browser->getResponse()->headers->getCookies(), 'An anonymous results page starts no session');
        $this->post($browser, $winnerId, $prizeId, 'nope');
        self::assertNull($this->chosen($database, $winnerId));

        // A player whose link to the winning row is only a name picked from the list: no proof, no form
        $picked = OnlineGiveawaysScene::person($database, 'Paula Picked', PlayerFixture::PLAYER_PRIVATE);
        $pickedWinnerId = OnlineGiveawaysScene::seed($database, participantId: $picked, title: 'Picked Giveaway', prize: null);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', OnlineGiveawaysScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::FORM);
        self::assertSelectorExists('[data-online-giveaways-hint]');
        $this->post($browser, $pickedWinnerId, $prizeId, 'nope');
        self::assertNull($this->chosen($database, $pickedWinnerId));

        // Another winner with a proven row and a valid form of their own sends Olivia's win instead: refused like an unknown one
        $other = OnlineGiveawaysScene::person($database, 'Felix Favourite', PlayerFixture::PLAYER_WITH_FAVORITES);
        $database->executeStatement("UPDATE competition_participant SET connected_via = 'organiser', connected_at = " . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $other]);
        $otherWinnerId = OnlineGiveawaysScene::seed($database, participantId: $other, title: 'Other Giveaway', prize: null);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', OnlineGiveawaysScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        $forms = $crawler->filter(self::FORM);
        self::assertCount(1, $forms, 'Only the own win has a form');
        self::assertSame($otherWinnerId, $forms->filter('input[name="winner"]')->attr('value'));
        $token = $forms->filter('input[name="_token"]')->attr('value');
        self::assertIsString($token);

        $this->post($browser, $winnerId, $prizeId, $token);
        self::assertResponseRedirects(OnlineGiveawaysScene::RESULTS_PAGE, 303);
        self::assertNull($this->chosen($database, $winnerId), "Somebody else's win stays unchosen");
        $browser->followRedirect();
        self::assertSelectorTextContains('[data-flash="warning"]', 'That did not work');

        // A return address of another site is never followed
        $browser->request('POST', '/en/online-competitions/' . OnlineGiveawaysScene::COMPETITION . '/giveaways/my-prize', ['_token' => $token, 'winner' => $winnerId, 'prize' => $prizeId, 'return' => 'https://example.com/']);
        self::assertResponseRedirects('/en/events', 303);
        self::assertNull($this->chosen($database, $winnerId));
    }

    private function post(KernelBrowser $browser, string $winnerId, string $prizeId, string $token): void
    {
        $browser->request('POST', '/en/online-competitions/' . OnlineGiveawaysScene::COMPETITION . '/giveaways/my-prize', [
            '_token' => $token,
            'winner' => $winnerId,
            'prize' => $prizeId,
            'return' => OnlineGiveawaysScene::RESULTS_PAGE,
        ]);
        self::assertResponseRedirects(OnlineGiveawaysScene::RESULTS_PAGE, 303);
    }

    private function addPrize(Connection $database, string $winnerId, string $label): void
    {
        $database->executeStatement(
            'INSERT INTO online_giveaway_prize (id, giveaway_id, label, pieces, position) SELECT :id, giveaway_id, :label, 1, 1 FROM online_giveaway_winner WHERE id = :winner',
            ['id' => Uuid::uuid7()->toString(), 'label' => $label, 'winner' => $winnerId],
        );
    }

    /**
     * @return null|array{label: string, choice: string}
     */
    private function chosen(Connection $database, string $winnerId): null|array
    {
        /** @var false|array{label: string, choice: string} $row */
        $row = $database->fetchAssociative(
            'SELECT prize.label, w.choice FROM online_giveaway_winner w INNER JOIN online_giveaway_prize prize ON prize.id = w.prize_id WHERE w.id = :id',
            ['id' => $winnerId],
        );

        return $row === false ? null : $row;
    }
}
