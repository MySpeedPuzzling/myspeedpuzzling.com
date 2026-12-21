<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineGiveaways;

use Doctrine\DBAL\Connection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The pages of giveaways (docs/features/online-competitions/venue-parts.md §6): the hosts' page only for the event's
 * organisers, its forms answer 303 (never 200 - Turbo Drive), a new giveaway with its prizes, a draw; the winner's
 * card over the personal link (own wins only, a choice, a refusal answered 200); everybody's "Giveaways" on the event
 * page and the round's results page (the prize and the winner's name, no e-mail); (the event without giveaways runs no statement for them: DetailPagesQueryBudgetTest); the hosts' \"Giveaways\" sheet in the results spreadsheet.
 */
final class OnlineGiveawayPagesTest extends WebTestCase
{
    use CompeteApiRequests;

    public function testOnlyTheEventsHostsOpenTheGiveawaysAndTheirFormsAnswer303(): void
    {
        $browser = self::createClient();
        $browser->request('GET', OnlineGiveawaysScene::HOSTS_PAGE);
        self::assertResponseRedirects();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', OnlineGiveawaysScene::HOSTS_PAGE);
        self::assertResponseStatusCodeSame(403, 'A puzzler of the event is no host');
        $browser->request('POST', OnlineGiveawaysScene::HOSTS_PAGE . '/save', ['giveaway_title' => 'Mine', 'prize_label' => ['Mug'], 'prize_pieces' => ['1']]);
        self::assertResponseStatusCodeSame(403, 'Nor may they save one');
        $winnerId = OnlineGiveawaysScene::seed(self::getContainer()->get(Connection::class));
        foreach (['replace', 'choose'] as $action) {
            $browser->request('POST', OnlineGiveawaysScene::HOSTS_PAGE . '/winners/' . $winnerId . '/' . $action);
            self::assertResponseStatusCodeSame(403, $action);
        }
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM online_giveaway');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        // Where hosts find it: the event's More tab, the lounge's moderation page and the round's control room
        $browser->request('GET', '/en/online-competitions/' . OnlineGiveawaysScene::COMPETITION . '/moderation');
        self::assertSelectorExists('a[data-online-giveaways-moderation-link][href="' . OnlineGiveawaysScene::HOSTS_PAGE . '"]');
        $more = $browser->request('GET', '/en/manage-event/' . OnlineGiveawaysScene::COMPETITION . '/more');
        self::assertSelectorExists('a[data-online-giveaways-link][href="' . OnlineGiveawaysScene::HOSTS_PAGE . '"]');
        // An online event: the day's tools first, no Referees row while it has none
        self::assertSame('On the day', $more->filter('.mng-section-title')->first()->text());
        self::assertCount(0, $more->filter('a[data-referees-link]'));
        // The stage stands beside the lounge's moderation there, under the same conditions
        self::assertSelectorExists('a[data-online-moderation-link]');
        self::assertSelectorExists('a[data-online-stage-link][href="/en/online-competitions/' . OnlineGiveawaysScene::COMPETITION . '/stage"]');
        // No Referees row on its Overview's "How it is set up" either (demo rehearsal: "Referees: Nobody yet")
        $overview = $browser->request('GET', '/en/manage-event/' . OnlineGiveawaysScene::COMPETITION);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $overview->filter('a[data-referees-link]'));
        $setUp = $overview->filter('.mng-row--tool .mng-row-link')->each(static fn (Crawler $link): string => trim($link->text()));
        self::assertContains('Rounds', $setUp);
        self::assertNotContains('Referees', $setUp);
        $browser->request('GET', '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/control');
        self::assertSelectorExists('a[data-online-tool="giveaways"][href="' . OnlineGiveawaysScene::HOSTS_PAGE . '"]');

        $crawler = $browser->request('GET', OnlineGiveawaysScene::HOSTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorExists('meta[name="robots"][content*="noindex"]');
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('We never ask winners for a postal address', $content);

        // No form field named like a form property (a field "action" shadows form.action)
        foreach (['action', 'method', 'submit', 'name', 'id', 'title', 'target'] as $property) {
            self::assertCount(0, $crawler->filter("form [name=\"{$property}\"]"), $property);
        }

        $form = $crawler->filter('[data-online-giveaway-new] form')->form([
            'giveaway_title' => 'Spring <script>alert(1)</script>',
            'pool_rule' => 'listed',
        ]);
        $values = $form->getPhpValues();
        $values['prize_label'] = ['Ravensburger 1000', 'Mug', ''];
        $values['prize_pieces'] = ['1', '2', '1'];
        $browser->request('POST', $form->getUri(), $values);
        self::assertResponseStatusCodeSame(303);

        $database = self::getContainer()->get(Connection::class);
        $giveawayId = $database->fetchOne('SELECT id FROM online_giveaway WHERE competition_id = :id', ['id' => OnlineGiveawaysScene::COMPETITION]);
        self::assertIsString($giveawayId);
        self::assertSame(['Ravensburger 1000', 'Mug'], $database->fetchFirstColumn('SELECT label FROM online_giveaway_prize WHERE giveaway_id = :id ORDER BY position', ['id' => $giveawayId]));
        self::assertStringEndsWith('#giveaway-' . $giveawayId, (string) $browser->getResponse()->headers->get('Location'));

        $crawler = $browser->followRedirect();
        self::assertStringNotContainsString('<script>alert(1)</script>', (string) $browser->getResponse()->getContent(), 'A title is text');
        $drawForm = $crawler->filter('[data-online-giveaway-draw]')->form(['winners_count' => '2']);
        $browser->submit($drawForm);
        self::assertResponseStatusCodeSame(303);
        self::assertEquals(2, $database->fetchOne('SELECT COUNT(*) FROM online_giveaway_winner WHERE giveaway_id = :id', ['id' => $giveawayId]));

        $browser->followRedirect();
        self::assertSelectorCount(2, '[data-online-giveaway-winner]');

        // A stale form (wrong token) changes nothing and still answers 303
        $browser->request('POST', '/en/online-competitions/' . OnlineGiveawaysScene::COMPETITION . '/giveaways/' . $giveawayId . '/draw', ['_token' => 'nope', 'winners_count' => '1']);
        self::assertResponseStatusCodeSame(303);
        self::assertEquals(2, $database->fetchOne('SELECT COUNT(*) FROM online_giveaway_winner WHERE giveaway_id = :id', ['id' => $giveawayId]));
    }

    public function testTheWinnerChoosesOnTheirPersonalLinkAndEverybodySeesTheWinner(): void
    {
        $browser = self::createClient();
        self::forgetCachedAccess($browser);
        $database = self::getContainer()->get(Connection::class);
        $winnerId = OnlineGiveawaysScene::seed($database, prize: null);
        $prizeId = $database->fetchOne('SELECT prize.id FROM online_giveaway_prize prize INNER JOIN online_giveaway_winner w ON w.giveaway_id = prize.giveaway_id WHERE w.id = :id', ['id' => $winnerId]);
        self::assertIsString($prizeId);
        $database->executeStatement('UPDATE competition_participant SET email = :email WHERE id = :id', ['email' => 'olivia@example.com', 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);

        // Somebody else's link has no win and cannot choose hers
        $browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'giveaways'));
        self::assertResponseIsSuccessful();
        self::assertSame([], self::json($browser)['wins'] ?? null);
        self::postJson($browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'giveaways'), ['winnerId' => $winnerId, 'prizeId' => $prizeId]);
        self::assertResponseIsSuccessful();
        self::assertSame(['chosen' => false, 'refused' => 'not_yours'], array_intersect_key(self::json($browser), ['chosen' => 1, 'refused' => 1]));

        $browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'giveaways'));
        self::assertPrivateNoStore($browser);
        $wins = self::json($browser)['wins'] ?? null;
        self::assertIsArray($wins);
        self::assertCount(1, $wins);
        self::assertIsArray($wins[0]);
        self::assertSame(['winnerId' => $winnerId, 'title' => 'Spring Giveaway', 'chosen' => null, 'mayChoose' => true, 'waitingFor' => 0], array_intersect_key($wins[0], ['winnerId' => 1, 'title' => 1, 'chosen' => 1, 'mayChoose' => 1, 'waitingFor' => 1]));

        // While she has not chosen: the public list says so, and her venue page would lead her to choose
        $browser->request('GET', OnlineGiveawaysScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-online-giveaways]', 'Olivia Online');
        self::assertSelectorTextContains('[data-online-giveaways]', 'choosing a prize');

        self::postJson($browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'giveaways'), ['winnerId' => $winnerId, 'prizeId' => $prizeId]);
        self::assertResponseIsSuccessful();
        self::assertTrue(self::json($browser)['chosen'] ?? null);
        self::postJson($browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'giveaways'), ['winnerId' => $winnerId, 'prizeId' => $prizeId]);
        self::assertSame('already_chosen', self::json($browser)['refused'] ?? null, 'A refusal is an answer, not a failure');

        foreach ([OnlineGiveawaysScene::RESULTS_PAGE, OnlineGiveawaysScene::EVENT_PAGE] as $page) {
            $browser->request('GET', $page);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('[data-online-giveaways]', 'Spring Giveaway');
            self::assertSelectorTextContains('[data-online-giveaways]', 'Olivia Online');
            self::assertSelectorTextContains('[data-online-giveaways]', 'Unchosen prize');
            self::assertStringNotContainsString('olivia@example.com', (string) $browser->getResponse()->getContent(), "{$page}: never an address");
        }
    }

    public function testAReplacedOrRemovedWinIsNowhere(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        OnlineGiveawaysScene::seed($database, title: 'Removed Giveaway', removed: true);
        OnlineGiveawaysScene::seed($database, title: 'Replaced Giveaway', replaced: true);

        $browser->request('GET', OnlineGiveawaysScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-online-giveaways]');

        self::forgetCachedAccess($browser);
        $browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'giveaways'));
        self::assertSame([], self::json($browser)['wins'] ?? null);
    }

    public function testTheResultsSpreadsheetHasAGiveawaysSheetForTheHosts(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        OnlineGiveawaysScene::seed($database);
        $database->executeStatement('UPDATE competition_participant SET email = :email WHERE id = :id', ['email' => 'olivia@example.com', 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/manage-round-results/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/export/xlsx');
        self::assertResponseIsSuccessful();

        $file = tempnam(sys_get_temp_dir(), 'xlsx_giveaways_');
        self::assertIsString($file);

        try {
            file_put_contents($file, (string) $browser->getInternalResponse()->getContent());
            $spreadsheet = IOFactory::createReader('Xlsx')->load($file);
        } finally {
            unlink($file);
        }

        self::assertSame('Results', $spreadsheet->getActiveSheet()->getTitle(), 'The results stay the first sheet');
        $sheet = $spreadsheet->getSheetByName('Giveaways');
        self::assertNotNull($sheet);
        self::assertSame(['Giveaway', 'Order', 'Name', 'E-mail', 'Prize', 'Chosen'], array_slice($sheet->rangeToArray('A1:F1')[0], 0, 6));
        self::assertSame(['Spring Giveaway', 'Olivia Online', 'olivia@example.com', 'A 1000-piece puzzle', 'By the winner'], [
            $sheet->getCell([1, 2])->getValue(),
            $sheet->getCell([3, 2])->getValue(),
            $sheet->getCell([4, 2])->getValue(),
            $sheet->getCell([5, 2])->getValue(),
            $sheet->getCell([6, 2])->getValue(),
        ]);
    }

    public function testAnIdOfAnotherEventIsA404AndAccessIsCheckedBeforeAnyLookup(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $elsewhere = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO online_giveaway (id, competition_id, title, pool, repeat_winners, excluded_participant_ids, created_at) VALUES (:id, :competition, 'Elsewhere', 'came', false, '[]', " . TestClock::SQL_NOW . ')',
            ['id' => $elsewhere, 'competition' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        );
        $missing = Uuid::uuid7()->toString();

        // Not a host of this event: refused before anything is looked up, also for an id that exists nowhere
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        foreach (['/' . $missing . '/draw', '/' . $missing . '/remove', '/winners/' . $missing . '/choose', '/winners/' . $missing . '/replace'] as $path) {
            $browser->request('POST', OnlineGiveawaysScene::HOSTS_PAGE . $path);
            self::assertResponseStatusCodeSame(403, $path);
        }

        // A host of this event saving with another event's giveaway id (a crafted form): 404, nothing changed there
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', OnlineGiveawaysScene::HOSTS_PAGE);
        $token = $crawler->filter('[data-online-giveaway-new] form input[name="_token"]')->attr('value');
        $browser->request('POST', OnlineGiveawaysScene::HOSTS_PAGE . '/save', [
            '_token' => $token,
            'giveaway_id' => $elsewhere,
            'giveaway_title' => 'Taken over',
            'pool_rule' => 'came',
            'prize_label' => ['Mug'],
            'prize_pieces' => ['1'],
        ]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('Elsewhere', $database->fetchOne('SELECT title FROM online_giveaway WHERE id = :id', ['id' => $elsewhere]));
        $browser->request('POST', OnlineGiveawaysScene::HOSTS_PAGE . '/' . $elsewhere . '/draw', ['_token' => $token, 'winners_count' => '1']);
        self::assertResponseStatusCodeSame(404);
    }
}
