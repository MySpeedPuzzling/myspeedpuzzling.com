<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineVenue;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Pairs and teams at check-in on the pages (docs/features/online-competitions/venue-parts.md §9): the folded question for
 * each round, what goes wrong said at its field, the pair on the competition page - and for everybody at the door the same
 * waiting page whatever the reason; the hosts' one answer for all of them, who came with whom and who has nobody.
 */
final class OnlineVenueTeamsPagesTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string PAGE = '/en/play/' . OnlineVenueScene::SLUG;
    private const string ATTENDANCE = '/en/online-competitions/' . OnlineVenueScene::COMPETITION . '/attendance';

    private KernelBrowser $browser;
    private Connection $database;
    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        TurnstileHttpMock::reset();
        $this->browser = self::createClient(server: ['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://localhost']);
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        OnlineVenueScene::build($this->database, $this->messageBus);
    }

    public function testEachPairAndTeamRoundIsAFoldedQuestionAndThePairIsOnTheCompetitionPage(): void
    {
        // Individual rounds only: the form is what it was
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-venue-teams]'));
        // ... and so is the competition page: nobody asks whom they play with
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', '/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertStringNotContainsString('own.team_id', implode("\n", $this->executedSql($this->browser)));

        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $open = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Open teams', null, 400);
        $running = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Running pairs', startsInMinutes: 100);
        OnlineVenueScene::start($this->database, $running);

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame([$pairs, $teams, $open], $crawler->filter('details[data-venue-team]')->extract(['data-venue-team']));
        self::assertCount(0, $crawler->filter('details[data-venue-team][open]'), 'Folded');
        self::assertCount(0, $crawler->filter('.online-venue-later'), 'An optional question needs no "I don\'t know yet"');
        self::assertCount(1, $crawler->filter('[data-venue-team="' . $pairs . '"] [data-online-join-target="partner"]'));
        self::assertCount(3, $crawler->filter('[data-venue-team="' . $teams . '"] [data-online-join-target="partner"]:not([hidden])'));
        self::assertCount(1, $crawler->filter('[data-venue-team="' . $open . '"] [data-online-join-target="partner"]:not([hidden])'));
        self::assertCount(1, $crawler->filter('[data-venue-team="' . $open . '"] [data-online-join-target="add"]'));
        // A guest picks nobody, and reads nobody's name
        self::assertCount(0, $crawler->filter('[data-online-join-target="pick"]'));
        self::assertStringNotContainsString('Nora Notoken', (string) $this->browser->getResponse()->getContent());

        // What is wrong stands at its field, and what was typed stays
        $crawler = $this->checkIn('Arthur Anonymous', [$teams => ['members' => [['name' => 'Wren Newcomer'], ['name' => ''], ['name' => 'wren newcomer']], 'name' => 'Corners']]);
        self::assertResponseStatusCodeSame(422);
        $question = $crawler->filter('details[data-venue-team="' . $teams . '"][open]');
        self::assertCount(1, $question);
        self::assertSame('You typed this name twice.', $question->filter('#venue-partner-' . $teams . '-2-error')->text());
        self::assertSame(['Wren Newcomer', '', 'wren newcomer', 'Corners'], $question->filter('input[type="text"]')->extract(['value']));

        $this->checkIn('Arthur Anonymous', [$pairs => ['members' => [['name' => 'Nora Notoken']], 'name' => '']]);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        // The page is about the individual round - and says who they are in with later
        self::assertSame('Pairs: you are in with Nora Notoken', $crawler->filter('[data-compete-partners="' . $pairs . '"]')->first()->text());
    }

    public function testAnEventOfPairsOnlyWantsAnAnswer(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo', starts_at = starts_at + INTERVAL '2 hours 45 minutes' WHERE id = :id", ['id' => OnlineVenueScene::SOLO]);

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(2, $crawler->filter('details[data-venue-team][open]'));
        self::assertCount(2, $crawler->filter('.online-venue-later input'));

        // Asked of everybody, whoever is on the list
        foreach (['Arthur Anonymous', 'Quinn Newcomer'] as $name) {
            $crawler = $this->checkIn($name, [$pairs => ['members' => [['name' => ' ']], 'name' => '']]);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString("I don't know yet", $crawler->filter('#venue-partner-' . $pairs . '-0-error')->text());
        }

        $this->checkIn('Arthur Anonymous', [$pairs => ['members' => [['name' => '']], 'name' => '', 'later' => '1']]);
        self::assertResponseRedirects('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, 303);
    }

    /**
     * Nobody at the door learns why they wait: a similar name, an account, a private player, somebody who plays with
     * another one, a round that takes nobody new - the same answer and the same page, to the last character
     */
    public function testEveryReasonToWaitLooksTheSame(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $closed = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Pairs', startsInMinutes: 300);
        $this->database->executeStatement('UPDATE online_round SET join_open = false WHERE round_id = :id', ['id' => $closed]);
        OnlineVenueScene::enter($this->database, $pairs, [OnlineVenueScene::addParticipant($this->database, 'Bea Busy'), OnlineVenueScene::addParticipant($this->database, 'Cleo Company')], together: true);
        OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        $private = OnlineVenueScene::addParticipant($this->database, 'Pia Private');
        OnlineVenueScene::link($this->database, $private, PlayerFixture::PLAYER_PRIVATE, ParticipantLinkMethod::Organiser);
        $pages = [];

        foreach (['Nora' => $pairs, 'Olivia Online' => $pairs, 'Pia Private' => $pairs, 'Bea Busy' => $pairs, 'Sam Double' => $pairs, 'Zelda Fields' => $closed] as $partner => $round) {
            $this->browser->getCookieJar()->clear();
            $this->checkIn('Arthur Anonymous', [$round => ['members' => [['name' => $partner]], 'name' => '']]);
            $response = $this->browser->getResponse();
            self::assertResponseRedirects(self::PAGE, 303, $partner);
            $cookies = array_map(static fn (\Symfony\Component\HttpFoundation\Cookie $cookie): string => $cookie->getName() . $cookie->getPath() . ($cookie->getValue() === null ? '-' : strlen($cookie->getValue())), $response->headers->getCookies());
            $wait = array_find($response->headers->getCookies(), static fn (\Symfony\Component\HttpFoundation\Cookie $cookie): bool => str_starts_with($cookie->getName(), OnlineVenueCookie::NAME) && $cookie->getPath() === self::PAGE && $cookie->getValue() !== null);
            self::assertNotNull($wait);
            $this->browser->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie($wait->getName(), $wait->getValue(), null, self::PAGE, 'localhost', true, true));
            $crawler = $this->browser->request('GET', self::PAGE);
            self::assertCount(1, $crawler->filter('[data-venue-state="waiting"]'), $partner);
            self::assertSame('Pairs: with ' . $partner, $crawler->filter('[data-venue-typed-partners]')->text());
            $pages[$partner] = [$cookies, preg_replace(['/[0-9a-f]{8}-[0-9a-f-]{27}/', '/nonce="[^"]*"/'], '', str_replace($partner, '', $crawler->filter('main')->outerHtml()))];
        }

        self::assertCount(1, array_unique($pages, SORT_REGULAR));
    }

    public function testAnotherCompetitionsQuestionsWaitUntilItIsChosenAndAPlayerPicksFromTheirCoPuzzlers(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN);
        $this->database->executeStatement('INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (gen_random_uuid(), :blocker, :blocked, ' . TestClock::SQL_NOW . ')', ['blocker' => PlayerFixture::PLAYER_ADMIN, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE]);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', self::PAGE);
        $offered = $crawler->filter('[data-venue-team="' . $pairs . '"] select option')->extract(['value']);
        self::assertContains(PlayerFixture::PLAYER_WITH_FAVORITES, $offered);
        // Somebody who blocks them is missing, like anybody they never played with
        self::assertNotContains(PlayerFixture::PLAYER_ADMIN, $offered);

        $this->checkIn(null, [$pairs => ['members' => [['name' => '', 'pick' => PlayerFixture::PLAYER_WITH_FAVORITES]], 'name' => '']]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES, $this->database->fetchOne('SELECT invited_player_id FROM competition_join_invite'));
    }

    public function testTheHostAnswersForAllOfThem(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $this->checkIn('Arthur Anonymous', [
            $pairs => ['members' => [['name' => 'Nora']], 'name' => 'Quick <b>Corners'],
            $teams => ['members' => [['name' => 'Olivia Online'], ['name' => 'Wren Newcomer']], 'name' => ''],
        ]);
        self::assertResponseStatusCodeSame(303);
        $requestId = $this->database->fetchOne('SELECT id FROM online_check_in_request');
        self::assertIsString($requestId);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->browser->request('GET', self::ATTENDANCE);
        $row = $crawler->filter('[data-venue-waiting="' . $requestId . '"]');
        // One form: who Arthur is is clear, Nora is only similar, Olivia and Wren are clear
        self::assertCount(1, $row->filter('form[data-venue-team-answer]'));
        self::assertCount(0, $row->filter('[data-venue-let-in-new], [data-venue-candidate]'));
        self::assertStringContainsString('Quick <b>Corners', $row->text());
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'new'], $row->filter('input[type="radio"][checked]')->extract(['value']));
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, 'new', 'none'], $row->filter('[data-venue-partners="' . $pairs . '"] input[type="radio"]')->extract(['value']));

        $form = ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'with' => 'all'];
        $this->browser->request('POST', self::ATTENDANCE . '/' . $requestId, $form, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertStringContainsString('Choose who each partner is', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('POST', self::ATTENDANCE . '/' . $requestId, $form + [
            'partners' => [$pairs => [OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN], $teams => [OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'none']],
        ], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertStringContainsString('Arthur Anonymous is in, together with Nora Notoken, Olivia Online.', (string) $this->browser->getResponse()->getContent());

        $crawler = $this->browser->request('GET', self::ATTENDANCE . '?part=list');
        $nora = $crawler->filter('[data-venue-group="arrived"] [data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN . '"]');
        self::assertSame('Came with Arthur Anonymous', $nora->filter('[data-venue-came-with]')->text());
        self::assertCount(0, $nora->filter('[data-venue-take-back]'), 'They have not checked in: there is nothing to take back');
        // Nora is here and on no team; Arthur and Olivia have each other in both rounds or one
        self::assertSame('Pairs (1): Olivia Online Teams (1): Nora Notoken', trim((string) preg_replace('/\s+/', ' ', $crawler->filter('[data-venue-without-partner] .mng-card')->text())));
    }

    public function testTheHostLetsInThePersonAlone(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        $this->checkIn('Arthur Anonymous', [$pairs => ['members' => [['name' => 'Nora']], 'name' => ''], $teams => ['members' => [['name' => 'Sam Double']], 'name' => '']]);
        $requestId = $this->database->fetchOne('SELECT id FROM online_check_in_request');
        self::assertIsString($requestId);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        // Two partners the host can not tell apart either are said so
        $crawler = $this->browser->request('GET', self::ATTENDANCE);
        self::assertStringContainsString('2 people called Sam Double', $crawler->filter('[data-venue-alike]')->text());
        $this->browser->request('POST', self::ATTENDANCE . '/' . $requestId, ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'with' => 'none']);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();

        self::assertCount(1, $crawler->filter('[data-venue-group="arrived"] [data-venue-person]'));
        self::assertStringContainsString('Arthur Anonymous', $crawler->filter('[data-venue-without-partner]')->text());
        self::assertCount(1, $crawler->filter('[data-venue-group="missing"] [data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN . '"]'));
    }

    /**
     * @param array<string, array<string, mixed>> $teams
     */
    private function checkIn(null|string $name, array $teams): Crawler
    {
        return $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'passcode' => OnlineVenueScene::PASSCODE,
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
            'teams' => $teams,
        ] + ($name !== null ? ['name' => $name] : []));
    }
}
