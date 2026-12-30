<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineVenue;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Message\ConfirmVenuePartners;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\ParticipantLinkRequestRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineVenue\PartnersOfEvent;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Pairs and teams at check-in on the pages (docs/features/online-competitions/venue-parts.md §9): the folded question for
 * each round, what goes wrong said at its field, the pair on the competition page - and for everybody at the door the same
 * waiting page whatever the reason; the hosts' one answer for all of them, who came with whom and who has nobody.
 */
final class OnlineVenueTeamsPagesTest extends WebTestCase
{
    use CompeteApiRequests;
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
        // Under the default door, Balanced (the door itself: OnlineVenueDoorPagesTest); a test about partners nobody has on
        // the list sets the door that takes them
        OnlineVenueScene::build($this->database, $this->messageBus);
        // The answer is kept for seconds, also from one test to the next - the scenes' people are written by SQL, which tells nobody
        self::getContainer()->get(PartnersOfEvent::class)->forget(OnlineVenueScene::COMPETITION);
    }

    /**
     * venue.md "As built: A1": the questions are the check-in's own step after the name - "Who is your partner?", one
     * question a round, and one big "I'll tell the organiser later" for all of them. The step is the server's answer to
     * the check-in step: a name a host decides about is asked for every pair and team round still to come.
     */
    public function testPairAndTeamRoundsAreTheirOwnStepAfterTheNameAndThePairIsOnTheCompetitionPage(): void
    {
        // Individual rounds only: the form is what it was - one step, its button checks in
        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertCount(0, $crawler->filter('[data-venue-teams], [data-venue-partner-step]'));
        self::assertSame('submit', $crawler->filter('[data-venue-submit]')->attr('type'));
        self::assertSame('Check in', trim($crawler->filter('[data-venue-submit] [data-online-venue-form-target="label"]')->text()));
        self::assertNull($this->browser->getCookieJar()->get(OnlineVenueCookie::DEVICE_NAME, self::PAGE), 'Nothing is counted there');
        // ... and so is the competition page: nobody asks whom they play with
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', '/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS);
        self::assertStringNotContainsString('own.team_id', implode("\n", $this->executedSql($this->browser)));
        self::assertCount(0, $this->browser->getCrawler()->filter('[data-compete-panel="partners"]'));

        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $open = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Open teams', null, 400);
        $running = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Running pairs', startsInMinutes: 100);
        OnlineVenueScene::start($this->database, $running);

        $crawler = $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        // Step one: the name and "Check in" - nobody is asked about a partner before the door knows who they are
        $next = $crawler->filter('[data-venue-step="check-in"] [data-venue-submit]');
        self::assertSame('submit', $next->attr('type'));
        self::assertNull($next->attr('hidden'));
        self::assertSame('Check in', trim($next->filter('[data-online-venue-form-target="label"]')->text()));
        self::assertCount(0, $crawler->filter('[data-venue-partner-step], [data-venue-teams]'));
        // Step two, the answer to a name the list does not have: a question a round, never folded, then "Check in" and the
        // one big "I'll tell the organiser later" - the check-in step's fields kept out of sight, nothing written yet
        $crawler = $this->firstStep('Quinn Newcomer');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->database->fetchOne("SELECT COUNT(*) FROM online_check_in_request WHERE typed_name = 'Quinn Newcomer'"));
        self::assertNotNull($crawler->filter('[data-venue-step="check-in"]')->attr('hidden'));
        self::assertSame('Quinn Newcomer', $crawler->filter('input[name="name"]')->attr('value'));
        $step = $crawler->filter('form[data-venue-form] [data-venue-partner-step]');
        self::assertCount(1, $step);
        self::assertSame('1', $step->filter('input[name="partner_step"]')->attr('value'));
        self::assertNull($step->attr('data-venue-partner-error'));
        self::assertSame([$pairs, $teams, $open], $step->filter('section[data-venue-team]')->extract(['data-venue-team']));
        self::assertCount(0, $crawler->filter('details[data-venue-team], .online-venue-later'), 'No folds, no box a round');
        self::assertSame('Who is your partner?', trim($step->filter('[data-venue-team="' . $pairs . '"] .online-venue-team-question strong')->text()));
        // The round's name once when the kind says the same ("Pairs", never "Pairs · Pairs"); one help line
        self::assertSame(['Pairs', 'Teams · Teams of 4', 'Open teams · Teams'], $step->filter('[data-venue-team-round]')->each(static fn (Crawler $round): string => trim($round->text())));
        self::assertSame('Your partner can also check in on their own phone.', trim($step->filter('[data-venue-team="' . $pairs . '"] .online-join-why')->last()->text()));
        self::assertSame('submit', $step->filter('[data-venue-partner-submit]')->attr('type'));
        $later = $step->filter('button[data-venue-later-all]');
        self::assertSame(['submit', 'teams_later', '1'], [$later->attr('type'), $later->attr('name'), $later->attr('value')]);
        self::assertNotNull($later->attr('formnovalidate'));
        self::assertSame("I'll tell the organiser later", trim($later->filter('[data-venue-busy-label]')->text()));
        self::assertCount(0, $crawler->filter('[data-online-venue-form-target="same"]'), 'A pair, four and an open team: no two of one size');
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
        // ... and the page opens on the partner step (the script reads the mark)
        self::assertCount(1, $crawler->filter('[data-venue-partner-step][data-venue-partner-error]'));
        $question = $crawler->filter('section[data-venue-team="' . $teams . '"]');
        self::assertCount(1, $question);
        self::assertSame('You typed this name twice.', $question->filter('#venue-partner-' . $teams . '-2-error')->text());
        self::assertSame(['Wren Newcomer', '', 'wren newcomer', 'Corners'], $question->filter('input[type="text"]')->extract(['value']));

        $this->checkIn('Arthur Anonymous', [$pairs => ['members' => [['name' => 'Nora Notoken']], 'name' => '']]);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        // The page is about the individual round - and says who they are in with later
        self::assertSame([['roundId' => $pairs, 'round' => 'Pairs', 'state' => 'with', 'names' => 'Nora Notoken']], $this->partnersOn($crawler));
    }

    public function testAnEventOfPairsOnlyWantsAnAnswer(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo', starts_at = starts_at + INTERVAL '2 hours 45 minutes' WHERE id = :id", ['id' => OnlineVenueScene::SOLO]);

        // A new name: every pair round; Arthur of the list: the one he is entered in alone (the former solo round)
        $crawler = $this->firstStep('Quinn Newcomer');
        self::assertCount(2, $crawler->filter('[data-venue-partner-step] section[data-venue-team]'));
        self::assertCount(1, $crawler->filter('[data-venue-partner-step] [data-venue-later-all]'));
        self::assertSame([OnlineVenueScene::SOLO], $this->firstStep('Arthur Anonymous')->filter('[data-venue-partner-step] section[data-venue-team]')->extract(['data-venue-team']));

        // An answer is wanted, whoever is on the list
        foreach (['Arthur Anonymous', 'Quinn Newcomer'] as $name) {
            $crawler = $this->checkIn($name, [$pairs => ['members' => [['name' => ' ']], 'name' => '']]);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString("I'll tell the organiser later", $crawler->filter('#venue-partner-' . $pairs . '-0-error')->text());
        }

        // "I'll tell the organiser later": every round later at once, whatever was typed meanwhile - in, without a partner
        $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'passcode' => OnlineVenueScene::PASSCODE,
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
            'name' => 'Arthur Anonymous',
            'teams' => [$pairs => ['members' => [['name' => 'Half Typed']], 'name' => '']],
            'teams_later' => '1',
        ]);
        self::assertResponseRedirects('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, 303);
        self::assertSame([], $this->database->fetchFirstColumn("SELECT id FROM competition_participant WHERE name = 'Half Typed'"));
        $states = array_column($this->partnersOn($this->browser->followRedirect()), 'state');
        self::assertNotContains('with', $states, 'Nobody named as the partner');
    }

    /**
     * "Who is your partner?" only for the pair rounds this person plays in (a guest walk, 2026-12-23: somebody on the list
     * for Solo only was asked about the Pairs round): Solo only, or already in a full pair = straight in; entered in a pair
     * round alone = the question for that round only, then the whole check-in with the answer - without a second robot
     * check (its token is used up) and without paying the door's limit twice
     */
    public function testOnlyWhoPlaysInAPairRoundIsAskedAndOnlyAboutThatRound(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $more = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'More pairs', startsInMinutes: 300);
        $paula = OnlineVenueScene::addParticipant($this->database, 'Paula Pair');
        OnlineVenueScene::enter($this->database, $pairs, [$paula]);
        OnlineVenueScene::enter($this->database, $more, [OnlineVenueScene::addParticipant($this->database, 'Pete Paired'), OnlineVenueScene::addParticipant($this->database, 'Pia Paired')], together: true);

        // On the list for Solo only: straight in, no partner step
        $this->firstStep('Arthur Anonymous');
        self::assertResponseRedirects('/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS, 303);

        // In the organiser's full pair: nothing to ask either
        $this->browser->getCookieJar()->clear();
        $this->firstStep('Pete Paired');
        self::assertResponseRedirects('/en/compete/' . $this->tokenOf('Pete Paired'), 303);

        // Alone in a pair round: asked for that round only, nothing written yet
        $this->browser->getCookieJar()->clear();
        $crawler = $this->firstStep('Paula Pair');
        self::assertResponseStatusCodeSame(422);
        self::assertSame([$pairs], $crawler->filter('[data-venue-partner-step] section[data-venue-team]')->extract(['data-venue-team']));
        self::assertSame(0, $this->database->fetchOne("SELECT COUNT(*) FROM online_check_in_request WHERE typed_name = 'Paula Pair'"));
        self::assertNull($this->database->fetchOne('SELECT checked_in_at FROM competition_participant WHERE id = :id', ['id' => $paula]));
        // The step stands alone: the check-in step's fields go along out of sight; the robot check's widget stays with the
        // form (outside both steps), this answer spared it once
        self::assertNotNull($crawler->filter('[data-venue-step="check-in"]')->attr('hidden'));
        self::assertNotNull($crawler->filter('[data-venue-sign-in-first]')->attr('hidden'));
        self::assertNotNull($crawler->filter('[data-venue-more]')->attr('hidden'));
        self::assertCount(1, $crawler->filter('[data-venue-robot-check][data-turnstile-target="widget"]'));
        self::assertCount(1, $crawler->filter('[data-venue-partner-step][data-venue-pass-held]'));
        self::assertSame(OnlineVenueScene::PASSCODE, $crawler->filter('input[name="passcode"]')->attr('value'));
        $formKey = (string) $crawler->filter('input[name="form_key"]')->attr('value');

        // The answer: the whole check-in, without a robot check token - this very form passed one a moment ago
        $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'form_key' => $formKey,
            'partner_step' => '1',
            'passcode' => OnlineVenueScene::PASSCODE,
            'name' => 'Paula Pair',
            'teams' => [$pairs => ['members' => [['name' => 'Nora Notoken']], 'name' => '']],
        ]);
        self::assertResponseRedirects('/en/compete/' . $this->tokenOf('Paula Pair'), 303);
        self::assertSame([['roundId' => $pairs, 'round' => 'Pairs', 'state' => 'with', 'names' => 'Nora Notoken']], $this->partnersOn($this->browser->followRedirect()));

        // Another form, another name: no pass - the robot check is asked as ever
        $this->browser->getCookieJar()->clear();
        $petra = OnlineVenueScene::addParticipant($this->database, 'Petra Pair');
        OnlineVenueScene::enter($this->database, $pairs, [$petra]);
        $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'form_key' => $formKey,
            'partner_step' => '1',
            'passcode' => OnlineVenueScene::PASSCODE,
            'name' => 'Petra Pair',
            'teams' => [$pairs => ['members' => [['name' => '']], 'name' => '']],
            'teams_later' => '1',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-venue-error="form"]'));

        // "I'll tell the organiser later" answers the rounds asked about - none they are not in
        $crawler = $this->firstStep('Petra Pair');
        $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'form_key' => (string) $crawler->filter('input[name="form_key"]')->attr('value'),
            'partner_step' => '1',
            'passcode' => OnlineVenueScene::PASSCODE,
            'name' => 'Petra Pair',
            'teams' => [$pairs => ['members' => [['name' => '']], 'name' => '']],
            'teams_later' => '1',
        ]);
        self::assertResponseRedirects('/en/compete/' . $this->tokenOf('Petra Pair'), 303);
        $json = $this->database->fetchOne("SELECT teams FROM online_check_in_request WHERE typed_name = 'Petra Pair' AND status = 'admitted'");
        self::assertIsString($json);
        $stored = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($stored);
        self::assertSame([$pairs], array_column($stored, 'round'));

        // "I'm playing instead of …": a host decides, so every pair round is asked, as before - the name it replaces kept
        $this->browser->getCookieJar()->clear();
        $crawler = $this->firstStep('Sam Standin', ['instead_of' => 'Arthur Anonymous']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([$pairs, $more], $crawler->filter('[data-venue-partner-step] section[data-venue-team]')->extract(['data-venue-team']));
        self::assertSame('Arthur Anonymous', $crawler->filter('input[name="instead_of"]')->attr('value'));
        $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'form_key' => (string) $crawler->filter('input[name="form_key"]')->attr('value'),
            'partner_step' => '1',
            'passcode' => OnlineVenueScene::PASSCODE,
            'name' => 'Sam Standin',
            'instead_of' => 'Arthur Anonymous',
            'teams_later' => '1',
        ]);
        self::assertResponseRedirects();
        self::assertSame('pending', $this->database->fetchOne("SELECT status FROM online_check_in_request WHERE typed_name = 'Sam Standin' AND instead_of_name = 'Arthur Anonymous'"));

        // In a pair only another guest's form made (Paula typed Nora): still asked - their own word stands above a form
        $this->browser->getCookieJar()->clear();
        $crawler = $this->firstStep('Nora Notoken');
        self::assertResponseStatusCodeSame(422);
        self::assertSame([$pairs], $crawler->filter('[data-venue-partner-step] section[data-venue-team]')->extract(['data-venue-team']));
    }

    /**
     * The partner step's answer is spared the robot check and the door's count once, for exactly what was asked - else it
     * is checked in full like the first step, by the widget it carries too. Nobody honest is stuck, nothing typed is lost.
     */
    public function testThePartnerStepsPassIsForOneAnswerOfExactlyWhatWasAsked(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        OnlineVenueScene::enter($this->database, $pairs, [OnlineVenueScene::addParticipant($this->database, 'Paula Pair')]);
        OnlineVenueScene::enter($this->database, $pairs, [OnlineVenueScene::addParticipant($this->database, 'Petra Pair')]);
        $ipRoom = self::getContainer()->get('limiter.online_venue_ip')->create('127.0.0.1');
        $room = static fn (): int => $ipRoom->consume(0)->getRemainingTokens();
        $answer = fn (string $formKey, string $name, array $extra = []): Crawler => $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'form_key' => $formKey,
            'partner_step' => '1',
            'passcode' => OnlineVenueScene::PASSCODE,
            'name' => $name,
            'teams' => [$pairs => ['members' => [['name' => 'Nora Notoken']], 'name' => '']],
        ] + $extra);

        // The pass ran out (10 minutes on the step, the cache lost it): the widget's token lets them in - and before it
        // passed, the refusal keeps what they typed for the partner
        $before = $room();
        $formKey = $this->formKeyOf($this->firstStep('Paula Pair'));
        self::assertSame($before - 1, $room(), 'the first step counts at the door');
        self::getContainer()->get('cache.app')->delete('online_venue_partner_step.' . hash('sha256', $formKey));
        $crawler = $answer($formKey, 'Paula Pair');
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('[data-venue-partner-step] [data-venue-error="form"]'));
        self::assertNull($crawler->filter('[data-venue-partner-step]')->attr('hidden'));
        self::assertSame('Nora Notoken', $crawler->filter('input[name="teams[' . $pairs . '][members][0][name]"]')->attr('value'));
        self::assertCount(0, $crawler->filter('[data-venue-pass-held]'), 'no pass is made again');
        self::assertCount(1, $crawler->filter('[data-venue-robot-check]'));
        $answer($formKey, 'Paula Pair', ['cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN]);
        self::assertResponseRedirects('/en/compete/' . $this->tokenOf('Paula Pair'), 303);
        self::assertSame($before - 2, $room(), 'checked in full: counted at the door like the first step');

        // Bound to exactly what was asked: "instead of" somebody typed meanwhile = no pass - and that pass is used up
        $this->browser->getCookieJar()->clear();
        $before = $room();
        $formKey = $this->formKeyOf($this->firstStep('Petra Pair'));
        $answer($formKey, 'Petra Pair', ['instead_of' => 'Arthur Anonymous']);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-venue-error="form"]'));
        $answer($formKey, 'Petra Pair');
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->browser->getCrawler()->filter('[data-venue-error="form"]'), 'one use: a refusal does not leave it');
        $answer($formKey, 'Petra Pair', ['cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN]);
        self::assertResponseRedirects('/en/compete/' . $this->tokenOf('Petra Pair'), 303);
        self::assertSame($before - 2, $room());

        // The pass spares the door's count once: the first step counts, its answer does not
        $this->browser->getCookieJar()->clear();
        OnlineVenueScene::enter($this->database, $pairs, [OnlineVenueScene::addParticipant($this->database, 'Pia Pair')]);
        $before = $room();
        $formKey = $this->formKeyOf($this->firstStep('Pia Pair'));
        $answer($formKey, 'Pia Pair');
        self::assertResponseRedirects('/en/compete/' . $this->tokenOf('Pia Pair'), 303);
        self::assertSame($before - 1, $room());
    }

    /**
     * Back from the partner step, the name corrected: a check-in step again - the server asks anew for whom it is now -
     * with the typed partners filled in again, never taken as an answer
     */
    public function testBackFromThePartnerStepKeepsTheTypedPartnersForTheNewQuestion(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        OnlineVenueScene::enter($this->database, $pairs, [OnlineVenueScene::addParticipant($this->database, 'Paula Pair')]);
        $formKey = $this->formKeyOf($this->firstStep('Paula Pir'));

        $crawler = $this->firstStep('Paula Pair', [
            'form_key' => $formKey,
            'partners_back' => '1',
            'teams' => [$pairs => ['members' => [['name' => 'Nora Notoken']], 'name' => '']],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([$pairs], $crawler->filter('[data-venue-partner-step] section[data-venue-team]')->extract(['data-venue-team']));
        self::assertSame('Nora Notoken', $crawler->filter('input[name="teams[' . $pairs . '][members][0][name]"]')->attr('value'));
        self::assertSame(0, $this->database->fetchOne("SELECT COUNT(*) FROM online_check_in_request WHERE typed_name IN ('Paula Pair', 'Paula Pir')"));
    }

    /**
     * A refusal about the check-in step's own fields after the partner step (here the passcode): that step first, the
     * typed partners along out of sight - its next POST is the whole check-in with them
     */
    public function testARefusedPasscodeOnThePartnerStepKeepsThePartners(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        OnlineVenueScene::enter($this->database, $pairs, [OnlineVenueScene::addParticipant($this->database, 'Paula Pair')]);
        $formKey = $this->formKeyOf($this->firstStep('Paula Pair'));

        $crawler = $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'form_key' => $formKey,
            'partner_step' => '1',
            'passcode' => 'wrong one',
            'name' => 'Paula Pair',
            'teams' => [$pairs => ['members' => [['name' => 'Nora Notoken']], 'name' => '']],
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($crawler->filter('[data-venue-step="check-in"]')->attr('hidden'));
        self::assertCount(1, $crawler->filter('[data-venue-step="check-in"] [data-venue-error="passcode"]'));
        self::assertNotNull($crawler->filter('[data-venue-partner-step]')->attr('hidden'));
        self::assertSame('Nora Notoken', $crawler->filter('input[name="teams[' . $pairs . '][members][0][name]"]')->attr('value'));

        // The page's form as it is (the partner step's fields in it), the passcode right this time
        $values = $crawler->filter('form[data-venue-form]')->form()->getPhpValues();
        $this->browser->request('POST', self::PAGE, ['passcode' => OnlineVenueScene::PASSCODE, 'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN] + $values);
        self::assertResponseRedirects('/en/compete/' . $this->tokenOf('Paula Pair'), 303);
        self::assertSame([['roundId' => $pairs, 'round' => 'Pairs', 'state' => 'with', 'names' => 'Nora Notoken']], $this->partnersOn($this->browser->followRedirect()));
    }

    /**
     * A signed-in player the same way: their place decides, the account is the proof - one tap for Solo only
     */
    public function testASignedInPlayerIsAskedOnlyAboutTheirOwnPairRound(): void
    {
        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', self::PAGE);
        $this->firstStep(null);
        self::assertResponseRedirects('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, 303);

        // Entered in the pair round alone (a host took the first check-in back meanwhile - here: a fresh event day)
        $this->database->executeStatement('DELETE FROM online_check_in_request');
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        OnlineVenueScene::enter($this->database, $pairs, [OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        $crawler = $this->firstStep(null);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([$pairs], $crawler->filter('[data-venue-partner-step] section[data-venue-team]')->extract(['data-venue-team']));

        $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'form_key' => (string) $crawler->filter('input[name="form_key"]')->attr('value'),
            'partner_step' => '1',
            'passcode' => OnlineVenueScene::PASSCODE,
            'teams' => [$pairs => ['members' => [['name' => '']], 'name' => '']],
            'teams_later' => '1',
        ]);
        self::assertResponseRedirects('/en/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED, 303);
    }

    /**
     * Nobody at the door learns why a host has to confirm: a similar name, an account, a private player, somebody who plays
     * with another one, somebody who came, a round that takes nobody new - in at once, the same answer and the same words
     */
    public function testEveryReasonToConfirmLooksTheSame(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $closed = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Pairs', startsInMinutes: 300);
        $this->database->executeStatement('UPDATE online_round SET join_open = false WHERE round_id = :id', ['id' => $closed]);
        OnlineVenueScene::enter($this->database, $pairs, [OnlineVenueScene::addParticipant($this->database, 'Bea Busy'), OnlineVenueScene::addParticipant($this->database, 'Cleo Company')], together: true);
        OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        OnlineVenueScene::addParticipant($this->database, 'Sam Double');
        $private = OnlineVenueScene::addParticipant($this->database, 'Pia Private');
        OnlineVenueScene::link($this->database, $private, PlayerFixture::PLAYER_PRIVATE, ParticipantLinkMethod::Organiser);
        $this->database->executeStatement('UPDATE competition_participant SET checked_in_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OnlineVenueScene::addParticipant($this->database, 'Ben Here')]);
        $answers = [];
        $people = ['Gus Harbour', 'Hilda Meadow', 'Ivo Quarry', 'Jana Orchard', 'Karl Lantern', 'Lena Whistle', 'Milo Tundra'];

        foreach (['Nora' => $pairs, 'Olivia Online' => $pairs, 'Pia Private' => $pairs, 'Bea Busy' => $pairs, 'Sam Double' => $pairs, 'Ben Here' => $pairs, 'Zelda Fields' => $closed] as $partner => $round) {
            $this->browser->getCookieJar()->clear();
            $name = (string) array_shift($people);
            OnlineVenueScene::addParticipant($this->database, $name);
            $this->checkIn($name, [$round => ['members' => [['name' => $partner]], 'name' => '']]);
            $response = $this->browser->getResponse();
            self::assertResponseStatusCodeSame(303, $partner);
            $token = $this->database->fetchOne('SELECT online_token FROM competition_participant WHERE name = :name', ['name' => $name]);
            self::assertIsString($token);
            self::assertSame('/en/compete/' . $token, $response->headers->get('Location'), $partner . ': in at once');
            $this->browser->request('GET', '/api/compete/' . $token . '/partners');
            /** @var array{partners: list<array<string, string>>} $read */
            $read = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([['roundId' => $round, 'round' => 'Pairs', 'state' => 'to_confirm', 'names' => $partner]], $read['partners']);
            $answers[] = array_map(static fn (\Symfony\Component\HttpFoundation\Cookie $cookie): string => $cookie->getName() . $cookie->getPath(), $response->headers->getCookies());
        }

        self::assertCount(1, array_unique($answers, SORT_REGULAR));
        // What they typed, never whom it may be
        self::assertSame('Nora', $this->partnersOn($this->browser->request('GET', '/en/compete/' . $this->tokenOf('Gus Harbour')))[0]['names'] ?? null);
    }

    /**
     * A browser names partners so many times in a while - a hall behind one connection is many browsers, and a check-in
     * without a name never counts
     */
    public function testCheckInsThatNamePartnersAreCounted(): void
    {
        $this->partnersNobodyHasComeIn();
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $named = [$pairs => ['members' => [['name' => 'Olivia Online']], 'name' => '']];
        $this->browser->request('GET', self::PAGE);
        self::assertNotNull($this->browser->getCookieJar()->get(OnlineVenueCookie::DEVICE_NAME, self::PAGE));

        foreach (['Gus Harbour', 'Hilda Meadow', 'Ivo Quarry', 'Jana Orchard', 'Karl Lantern', 'Lena Whistle', 'Milo Tundra', 'Petra Violin', 'Quinn Ferry', 'Rosa Blanket'] as $name) {
            $this->checkIn($name, $named);
            self::assertResponseStatusCodeSame(303, $name);
            $this->browser->getCookieJar()->expire(OnlineVenueCookie::NAME, self::PAGE);
        }

        $crawler = $this->checkIn('Arthur Anonymous', $named);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Too many tries. Please wait a few minutes.', $crawler->filter('[data-venue-error="form"]')->text());

        $this->checkIn('Arthur Anonymous', [$pairs => ['members' => [['name' => '']], 'name' => '', 'later' => '1']]);
        self::assertResponseStatusCodeSame(303);

        // The neighbour's browser, the same address
        $this->browser->getCookieJar()->clear();
        $this->browser->request('GET', self::PAGE);
        $this->checkIn('Nora Notoken', $named);
        self::assertResponseStatusCodeSame(303);
    }

    /**
     * Somebody who came for the pair round only: their page is about that round from the first second - never "You are not
     * entered in this round" about a round they have nothing to do with
     */
    public function testThePageOpensAtTheRoundThatWaitsForAHostAndMovesOnByItself(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $more = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'More pairs', startsInMinutes: 400);

        foreach (['Gus Harbour' => null, 'Hilda Meadow' => null, 'Ivo Quarry' => $pairs, 'Jana Orchard' => null] as $name => $round) {
            $id = OnlineVenueScene::addParticipant($this->database, $name);
            $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => $id]);

            if ($round !== null) {
                OnlineVenueScene::enter($this->database, $round, [$id]);
            }
        }

        // To be confirmed - entered in the round without a partner already, or in nothing at all; the later pair is clear to nobody
        foreach (['Gus Harbour', 'Ivo Quarry'] as $name) {
            $this->checkIn($name, [$pairs => ['members' => [['name' => 'Olivia Online']], 'name' => ''], $more => ['members' => [['name' => '']], 'name' => '', 'later' => '1']]);
            $crawler = $this->browser->followRedirect();
            $screen = $crawler->filter('[data-compete-screen="not_entered"]:not([hidden])');
            self::assertCount(1, $screen, $name);
            self::assertSame('You are checked in', trim($screen->filter('h1 > :not([hidden])')->text()));
            self::assertStringContainsString('Pairs, ', $screen->filter('[data-compete-show="roundTimes"]:not([hidden]) [data-compete-only-round="' . $pairs . '"]')->text(), 'The round and its time');
            self::assertStringContainsString('changes by itself', $screen->filter('[data-compete-show="awaitsHost"]:not([hidden])')->text());
            self::assertCount(0, $screen->filter('[data-compete-field="notEntered"]:not([hidden]), [role="timer"]:not([hidden])'), 'No clock at 0:00 of a round hours away');
            self::assertSame([$pairs, 'to_confirm', null], $this->stateOf($name));
            $this->browser->getCookieJar()->clear();
        }

        // "I don't know yet" only
        $this->checkIn('Hilda Meadow', [$more => ['members' => [['name' => '']], 'name' => '', 'later' => '1']]);
        $screen = $this->browser->followRedirect()->filter('[data-compete-screen="not_entered"]:not([hidden])');
        self::assertSame('You are checked in', trim($screen->filter('h1 > :not([hidden])')->text()));
        self::assertStringContainsString('no partner', $screen->filter('[data-compete-show="awaitsPartner"]:not([hidden])')->text());
        self::assertSame([$more, 'nobody', null], $this->stateOf('Hilda Meadow'));
        $this->browser->getCookieJar()->clear();

        // Really in no round, and nothing to wait for: the old words
        $this->checkIn('Jana Orchard', []);
        $screen = $this->browser->followRedirect()->filter('[data-compete-screen="not_entered"]:not([hidden])');
        self::assertSame('You are not entered in this round', trim($screen->filter('h1 > :not([hidden])')->text()));
        self::assertCount(1, $screen->filter('[role="timer"]:not([hidden])'));
        self::assertStringContainsString('ask the organiser to add you', $screen->filter('[data-compete-field="notEntered"]:not([hidden])')->text());
        self::assertSame([OnlineVenueScene::SOLO, null, null], $this->stateOf('Jana Orchard'));

        // Somebody's individual round comes first: their page is about that one and has the pair round's time ready, for when it
        // moves there by itself - on the screen that waits and on those they see once they are in
        $this->browser->getCookieJar()->clear();
        $this->checkIn('Arthur Anonymous', [$pairs => ['members' => [['name' => 'Olivia Online']], 'name' => '']]);
        $page = $this->browser->followRedirect();
        self::assertSame([OnlineVenueScene::SOLO, null], array_slice($this->stateOf('Arthur Anonymous'), 0, 2));

        foreach (['not_entered' => 'Pairs, ', 'welcome' => 'You are in Pairs, ', 'waiting' => 'You are in Pairs'] as $screen => $text) {
            $line = $page->filter('[data-compete-screen="' . $screen . '"] [data-compete-only-round="' . $pairs . '"][hidden]');
            self::assertCount(1, $line, $screen);
            self::assertStringStartsWith($text, trim($line->text()));
        }

        // The waiting screen names the round only: its countdown says when, no second start time under it
        self::assertSame('You are in Pairs', trim($page->filter('[data-compete-screen="waiting"] [data-compete-only-round="' . $pairs . '"]')->text()));
        // ... and its planned moment for the browser, which writes it in the viewer's own zone while no start is scheduled
        $planned = $page->filter('[data-compete-screen="waiting"] [data-compete-only-round="' . $pairs . '"] [data-compete-planned-at][hidden]');
        self::assertCount(1, $planned);
        self::assertMatchesRegularExpression('/^\d{13}$/', (string) $planned->attr('data-compete-planned-at'));

        // Another round runs meanwhile: theirs is still the one that waits
        OnlineVenueScene::start($this->database, OnlineVenueScene::SOLO);
        self::assertSame([$pairs, 'to_confirm', null], $this->stateOf('Gus Harbour'));

        // The host's yes: the same round, they are entered
        $request = $this->database->fetchOne("SELECT id FROM online_check_in_request WHERE typed_name = 'Gus Harbour'");
        self::assertIsString($request);
        $this->messageBus->dispatch(new ConfirmVenuePartners(OnlineVenueScene::COMPETITION, $request, true, [$pairs => [OnlineRoundsFixture::PARTICIPANT_CONNECTED]]));
        [$round, $awaits, $entry] = $this->stateOf('Gus Harbour');
        self::assertSame([$pairs, null], [$round, $awaits]);
        self::assertNotNull($entry);

        // The round began without an answer: the page says so, with the round's clock - a yes still lets them start
        OnlineVenueScene::start($this->database, $pairs);
        $this->clockChanged($pairs);
        self::assertSame([$pairs, 'to_confirm', null], $this->stateOf('Ivo Quarry'));
        $screen = $this->browser->request('GET', '/en/compete/' . $this->tokenOf('Ivo Quarry'))->filter('[data-compete-screen="not_entered"]:not([hidden])');
        self::assertSame('You are checked in', trim($screen->filter('h1 > :not([hidden])')->text()));
        self::assertSame(['Pairs', '00:00:00'], array_map(trim(...), $screen->filter('p[data-compete-show="lateClock"][data-compete-field]:not([hidden]), [role="timer"]:not([hidden])')->each(static fn (Crawler $node): string => $node->text())));
        self::assertStringContainsString('The round has started. The organiser has not confirmed', $screen->filter('[data-compete-show="awaitsHostLate"]:not([hidden])')->text());
        self::assertCount(0, $screen->filter('[data-compete-show="awaitsHost"]:not([hidden]), [data-compete-show="roundTimes"]:not([hidden]), [data-compete-show="notEntered"]:not([hidden])'));

        // Over without an answer: it is not theirs any more, what is left is the later one without a partner
        OnlineVenueScene::start($this->database, $pairs, '61 minutes');
        $this->clockChanged($pairs);
        self::assertSame([$more, 'nobody', null], $this->stateOf('Ivo Quarry'));
    }

    /**
     * The round is over and no host said a word: not "You are not entered in this round", but what happened - however it ended,
     * and only for whom a question was still open
     */
    public function testARoundThatEndedWithoutAnAnswerSaysSo(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);

        foreach (['Gus Harbour', 'Jana Orchard', 'Hilda Meadow'] as $name) {
            $id = OnlineVenueScene::addParticipant($this->database, $name);
            $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => $id]);
            $this->checkIn($name, $name === 'Hilda Meadow' ? [] : [$pairs => ['members' => [['name' => 'Olivia Online']], 'name' => '']]);
        }

        $jana = $this->database->fetchOne("SELECT id FROM online_check_in_request WHERE typed_name = 'Jana Orchard'");
        self::assertIsString($jana);
        $this->messageBus->dispatch(new ConfirmVenuePartners(OnlineVenueScene::COMPETITION, $jana, false));
        $stateOf = function (string $name): array {
            $this->browser->request('GET', '/api/compete/' . $this->tokenOf($name) . '/state');
            /** @var array{round: array<string, mixed>, entry: mixed} $state */
            $state = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

            return [$state['round']['id'], $state['round']['awaits'] ?? null, $state['round']['notConfirmed'] ?? null, $state['entry']];
        };

        // The time limit; a Reset brings the question back; the organiser's End now
        OnlineVenueScene::start($this->database, $pairs, '61 minutes');
        $this->clockChanged($pairs);
        self::assertSame([$pairs, null, true, null], $stateOf('Gus Harbour'));
        $this->database->executeStatement('UPDATE competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL WHERE id = :id', ['id' => $pairs]);
        $this->clockChanged($pairs);
        self::assertSame([$pairs, 'to_confirm', null, null], $stateOf('Gus Harbour'));
        self::assertSame(['to_confirm'], array_column($this->partnersOn($this->browser->request('GET', '/en/compete/' . $this->tokenOf('Gus Harbour'))), 'state'));
        OnlineVenueScene::start($this->database, $pairs, '20 minutes');
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = " . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $pairs]);
        $this->clockChanged($pairs);
        self::assertSame([$pairs, null, true, null], $stateOf('Gus Harbour'));

        $page = $this->browser->request('GET', '/en/compete/' . $this->tokenOf('Gus Harbour'));
        $screen = $page->filter('[data-compete-screen="not_entered"]:not([hidden])');
        self::assertSame('Your pair or team was not confirmed', trim($screen->filter('h1 > :not([hidden])')->text()));
        self::assertSame(['Pairs is over, and the organiser did not confirm who you play with. If you played, please write to the organiser.'], $screen->filter('p[data-compete-show]:not([hidden])')->each(static fn (Crawler $line): string => trim($line->text())));
        self::assertCount(0, $screen->filter('[role="timer"]:not([hidden])'));
        self::assertSame([['roundId' => $pairs, 'round' => 'Pairs', 'state' => 'not_confirmed', 'names' => 'Olivia Online']], $this->partnersOn($page), 'The line stays, with how it ended');

        // A host said there is no partner, or nobody was named: as ever
        foreach (['Jana Orchard', 'Hilda Meadow'] as $name) {
            self::assertNotContains(true, $stateOf($name), $name);
        }
    }

    /**
     * Why a clear name waits for the host: a solve recorded in advance is the whole pair's. Only the host reads it
     */
    public function testTheHostReadsWhyAPairWithASolveInAdvanceWaits(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $nora = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
        $ivo = OnlineVenueScene::addParticipant($this->database, 'Ivo Quarry');
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Harbour');
        OnlineVenueScene::addParticipant($this->database, 'Hilda Meadow');
        $noras = (string) OnlineVenueScene::enter($this->database, $pairs, [$nora], together: true);
        OnlineVenueScene::enter($this->database, $pairs, [$ivo, $gus]);
        OnlineVenueScene::solvedInAdvance($this->database, $nora, $pairs, $noras);
        OnlineVenueScene::solvedInAdvance($this->database, $ivo, $pairs);

        // Into a pair with a recording; with somebody who solved it alone; at the door with one only similar
        $this->checkIn('Arthur Anonymous', [$pairs => ['members' => [['name' => 'Nora Notoken']], 'name' => '']]);
        $page = $this->browser->followRedirect();
        self::assertStringNotContainsString('advance', strtolower($page->filter('[data-compete-screen="not_entered"]')->text() . json_encode($this->partnersOn($page))));
        $this->checkIn('Gus Harbour', [$pairs => ['members' => [['name' => 'Ivo Quarry']], 'name' => '']]);
        $this->checkIn('Hilda', [$pairs => ['members' => [['name' => 'Nora Notoken']], 'name' => '']]);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $list = $this->browser->request('GET', self::ATTENDANCE . '?part=list');
        $why = static fn (Crawler $row): array => $row->filter('[data-venue-solved-ahead]')->each(static fn (Crawler $line): string => trim($line->text()));
        self::assertSame([
            'Arthur Anonymous' => ['Nora Notoken solved this round in advance. Whoever joins counts as having solved it too.'],
            'Gus Harbour' => ['Ivo Quarry solved this round in advance alone. Together with Gus Harbour, that solve does not count.'],
        ], array_combine(
            $list->filter('[data-venue-confirm] > p:first-child')->each(static fn (Crawler $name): string => trim($name->text())),
            $list->filter('[data-venue-confirm]')->each($why),
        ));
        self::assertSame(['Nora Notoken solved this round in advance. Whoever joins counts as having solved it too.'], $why($list->filter('[data-venue-waiting]')));

        // Given up by the hosts: nothing to read
        $this->database->executeStatement("UPDATE online_advance_run SET status = 'dropped'");
        self::assertCount(0, $this->browser->request('GET', self::ATTENDANCE . '?part=list')->filter('[data-venue-solved-ahead]'));
    }

    /**
     * Into a pair that has finished: the first tap changes nothing and says what it means - in the page's dialog, or without
     * JavaScript on a page of its own whose button sends the same answer again
     */
    public function testAHostReadsWhatItMeansBeforeSomebodyJoinsAPairThatHasFinished(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $nora = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
        $noras = (string) OnlineVenueScene::enter($this->database, $pairs, [$nora], together: true);
        $this->checkIn('Arthur Anonymous', [$pairs => ['members' => [['name' => 'Nora']], 'name' => '']]);
        $request = $this->database->fetchOne('SELECT id FROM online_check_in_request');
        self::assertIsString($request);
        OnlineVenueScene::start($this->database, $pairs, '50 minutes');
        OnlineVenueScene::plays($this->database, $nora, $pairs, $noras);
        $this->clockChanged($pairs);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $url = self::ATTENDANCE . '/' . $request . '/partners';
        $form = ['_token' => 'csrf-token', 'decision' => 'yes', 'rounds' => [$pairs], 'partners' => [$pairs => [$nora]]];

        // She plays
        $this->browser->request('POST', $url, $form, server: ['HTTP_ACCEPT' => 'application/json']);
        $question = self::json($this->browser);
        self::assertSame(['question', 'Did they solve it together?', 'Yes, together', null], [$question['level'], $question['title'], $question['yes'], $question['card']]);
        self::assertIsString($question['message']);
        self::assertMatchesRegularExpression('/^Pairs, Nora Notoken: playing since \d\d:\d\d \(.+\)\. Add Arthur Anonymous only if they are solving it together\.$/', $question['message']);
        self::assertSame(1, $this->toConfirmIn($pairs));

        // ... and has finished when the host says yes to that: another question, here without JavaScript
        OnlineVenueScene::finished($this->database, $nora, $pairs, 48 * 60 + 12);
        $page = $this->browser->request('POST', $url, $form + ['together' => $question['together']]);
        self::assertResponseStatusCodeSame(422);
        $card = $page->filter('[data-venue-together]');
        self::assertStringContainsString('Pairs, Nora Notoken: finished already, in 48:12. Add Arthur Anonymous only if they solved it together.', $card->text());
        self::assertStringEndsWith(self::ATTENDANCE . '#venue-partners', (string) $card->filter('a')->attr('href'));
        self::assertSame(1, $this->toConfirmIn($pairs));
        $this->browser->submit($page->filter('[data-venue-together] form')->form());
        self::assertResponseRedirects(self::ATTENDANCE . '#venue-answer', 303);
        self::assertSame(0, $this->toConfirmIn($pairs));
        self::assertSame(2, $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant_round WHERE team_id = :id', ['id' => $noras]));
    }

    /**
     * 150 people, a busy host, GO: the question comes to the top, one tap makes the pair and they play at once - on the
     * round's clock, as everybody who comes late
     */
    public function testAPairConfirmedWhileItsRoundRunsPlaysAtOnce(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        OnlineVenueScene::addParticipant($this->database, 'Gus Harbour');
        $this->checkIn('Gus Harbour', [$pairs => ['members' => [['name' => 'Olivia Online']], 'name' => '']]);
        $token = $this->tokenOf('Gus Harbour');
        $this->browser->getCookieJar()->clear();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        // Before the start: a hint wherever the round is started from - and nothing of it for individuals
        foreach (['/en/online-rounds/' . $pairs . '/control', '/en/manage-round-stopwatch/' . $pairs] as $page) {
            $hint = $this->browser->request('GET', $page)->filter('[data-online-pairs-to-confirm]:not([hidden]) a');
            self::assertSame(['1 pair or team to confirm', self::ATTENDANCE], [$hint->text(), $hint->attr('href')], $page);
        }

        foreach (['/en/online-rounds/' . OnlineVenueScene::SOLO . '/control', '/en/manage-round-stopwatch/' . OnlineVenueScene::SOLO] as $page) {
            self::assertCount(0, $this->browser->request('GET', $page)->filter('[data-online-pairs-to-confirm]'), $page);
        }

        self::assertSame([1, null], [$this->toConfirmIn($pairs), $this->toConfirmIn(OnlineVenueScene::SOLO)]);

        OnlineVenueScene::start($this->database, $pairs, '10 minutes');
        $this->clockChanged($pairs);
        self::assertSame(1, $this->toConfirmIn($pairs), 'Still to be answered');
        $urgent = $this->browser->request('GET', self::ATTENDANCE . '?part=list')->filter('[data-venue-attendance-list] > section')->first();
        self::assertSame($pairs, $urgent->attr('data-venue-urgent'));
        $form = $urgent->filter('[data-venue-confirm-as="' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '"]')->form();
        $this->browser->submit($form);
        self::assertResponseRedirects(self::ATTENDANCE . '#venue-answer', 303);
        self::assertSame(0, $this->toConfirmIn($pairs));

        [$round, $awaits, $entry] = $this->stateOf('Gus Harbour');
        self::assertSame([$pairs, null], [$round, $awaits]);
        self::assertNotNull($entry);

        // Ready, start, finished - as anybody whose phone came to a running round
        $now = self::nowMs();
        $this->browser->getCookieJar()->clear();
        self::postJson($this->browser, self::api($token, 'events'), ['deviceId' => 'phone-gus', 'events' => array_map(static fn (string $type, int $agoMs): array => [
            'id' => Uuid::uuid7()->toString(),
            'type' => $type,
            'clientMs' => $now - $agoMs,
            'perfMs' => 1_000.5,
            'offsetMs' => 0,
            'rttMs' => 40,
            'data' => [],
            'roundId' => $pairs,
        ], ['device.ready', 'finish.button'], [60_000, 1_000])]);
        self::assertResponseIsSuccessful();
        self::assertSame([], self::json($this->browser)['refused']);

        $this->browser->request('GET', self::api($token, 'state'));
        $state = self::json($this->browser);
        self::assertIsArray($state['entry']);
        self::assertIsArray($state['round']);
        self::assertIsArray($state['entry']['finish'] ?? null);
        self::assertIsInt($state['round']['startedAtMs']);
        self::assertSame($state['round']['startedAtMs'] + 599_000, $state['entry']['finish']['momentMs'], 'The round\'s time, not since they came in');
    }

    /**
     * Partners nobody has on the list become people of their own only where anyone may come - the door every venue had
     * before its settings (Balanced makes no new people of partners' names: OnlineVenueDoorTest)
     */
    private function partnersNobodyHasComeIn(): void
    {
        OnlineVenueScene::door($this->messageBus, OnlineVenueScene::anyoneWithThePasscode());
    }

    private function toConfirmIn(string $roundId): mixed
    {
        $this->browser->request('GET', '/en/online-rounds/' . $roundId . '/live.json', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return self::json($this->browser)['partnersToConfirm'] ?? null;
    }

    private function clockChanged(string $roundId): void
    {
        self::getContainer()->get(OnlineAccessLight::class)->roundClockChanged($roundId, OnlineVenueScene::COMPETITION);
    }

    /**
     * A hall of pages reads its lines again after each person: one answer for the event, two statements for all of them - and
     * whoever just checked in finds theirs in it
     */
    public function testAHallSharesOneReadOfThePartners(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $reads = function (string $name, string $endpoint = 'partners'): int {
            $token = $this->tokenOf($name);
            $this->startCountingQueries($this->browser);
            $this->browser->request('GET', '/api/compete/' . $token . '/' . $endpoint);
            self::assertStringContainsString('"to_confirm"', (string) $this->browser->getResponse()->getContent(), $name);

            return count(array_filter($this->executedSql($this->browser), static fn (string $sql): bool => str_contains($sql, 'own.team_id') || str_contains($sql, 'partners_to_confirm')));
        };
        $names = ['Gus Harbour', 'Hilda Meadow', 'Ivo Quarry'];

        foreach ($names as $i => $name) {
            // In no round: their page is about the pair that waits
            $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => OnlineVenueScene::addParticipant($this->database, $name)]);
            $this->checkIn($name, [$pairs => ['members' => [['name' => 'Olivia Online']], 'name' => '']]);
            $this->browser->getCookieJar()->clear();
            self::assertSame(2, $reads($name), 'Their own check-in is in the first answer');

            foreach (array_slice($names, 0, $i) as $earlier) {
                foreach (['partners' => 'The others take that one', 'state' => 'and so does the state of their page'] as $endpoint => $why) {
                    // It is kept for 3 real seconds (PartnersOfEvent::TTL_SECONDS), which a slow machine may pass between two
                    // reads: built anew for somebody else right before, three times at most
                    $try = 0;

                    do {
                        self::getContainer()->get(PartnersOfEvent::class)->forget(OnlineVenueScene::COMPETITION);
                        self::assertSame(2, $reads($name));
                        $statements = $reads($earlier, $endpoint);
                    } while ($statements > 0 && ++$try < 3);

                    self::assertSame(0, $statements, $why);
                }
            }
        }
    }

    /**
     * The address' room is counted in people, whatever device numbers a script makes up (venue-parts.md §9)
     */
    public function testPeopleAFormMakesAreCountedForTheAddress(): void
    {
        $this->partnersNobodyHasComeIn();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $room = self::getContainer()->get('limiter.online_venue_partners_people');
        $room = $room->create('127.0.0.1');
        $all = $room->consume(0)->getRemainingTokens();
        $this->browser->request('GET', self::PAGE);

        // Themselves and the two nobody had on the list; Nora is nobody new
        $this->checkIn('Gus Harbour', [$teams => ['members' => [['name' => 'Hilda Meadow'], ['name' => 'Ivo Quarry'], ['name' => 'Nora Notoken']], 'name' => '']]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($all - 3, $room->consume(0)->getRemainingTokens());

        // Room for one more person: a form with two new ones makes none of them, one with a single new one is a pair
        $room->consume($all - 4);
        $came = function (string $name, array $partners) use ($teams): string {
            $this->browser->getCookieJar()->clear();
            $this->browser->request('GET', self::PAGE);
            $this->checkIn($name, [$teams => ['members' => array_map(static fn (string $partner): array => ['name' => $partner], $partners), 'name' => '']]);
            self::assertResponseStatusCodeSame(303, $name);
            self::assertStringContainsString('/compete/', (string) $this->browser->getResponse()->headers->get('Location'), 'Nobody is kept at the door for it');

            return $this->partnersOn($this->browser->followRedirect())[0]['state'] ?? '';
        };
        $people = fn (): int => count($this->database->fetchFirstColumn('SELECT id FROM competition_participant WHERE competition_id = :id', ['id' => OnlineVenueScene::COMPETITION]));
        OnlineVenueScene::addParticipant($this->database, 'Milo Tundra');
        OnlineVenueScene::addParticipant($this->database, 'Petra Violin');
        OnlineVenueScene::addParticipant($this->database, 'Quinn Ferry');
        OnlineVenueScene::addParticipant($this->database, 'Rosa Blanket');
        $before = $people();
        self::assertSame('to_confirm', $came('Arthur Anonymous', ['Karl Lantern', 'Lena Whistle']));
        self::assertSame($before, $people());

        // None left: names nobody has wait for a host, the list's own people are a pair as ever - no form is refused
        self::assertSame(0, $room->consume(0)->getRemainingTokens());
        self::assertSame('to_confirm', $came('Milo Tundra', ['Karl Lantern']));
        self::assertSame($before, $people());
        self::assertSame('with', $came('Petra Violin', ['Quinn Ferry']));

        // Somebody new alone is let in as well; whom they named is the host's to make
        self::assertSame('to_confirm', $came('Sven Harvest', ['Tara Beacon']));
        self::assertSame($before + 1, $people());
    }

    public function testTheLastRoomOfAnAddressIsUsed(): void
    {
        $this->partnersNobodyHasComeIn();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $room = self::getContainer()->get('limiter.online_venue_partners_people')->create('127.0.0.1');
        $room->consume($room->consume(0)->getRemainingTokens() - 1);
        $this->browser->request('GET', self::PAGE);

        $this->checkIn('Arthur Anonymous', [$teams => ['members' => [['name' => 'Karl Lantern']], 'name' => '']]);

        self::assertSame('with', $this->partnersOn($this->browser->followRedirect())[0]['state'] ?? null);
        self::assertSame(0, $room->consume(0)->getRemainingTokens());
    }

    /**
     * The picked account's yes after somebody else came under the name: said as it is, and the hosts see it at the name
     */
    public function testAnAccountsYesAfterSomebodyElseCameIsTheOrganisers(): void
    {
        $this->partnersNobodyHasComeIn();
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->checkIn(null, [$pairs => ['members' => [['name' => '', 'pick' => PlayerFixture::PLAYER_WITH_FAVORITES]], 'name' => '']]);
        $michael = $this->database->fetchOne('SELECT place.participant_id FROM competition_join_invite invite INNER JOIN competition_participant_round place ON place.id = invite.participant_round_id');
        self::assertIsString($michael);
        $this->browser->getCookieJar()->clear();
        $this->checkIn('Michael Johnson', []);
        $request = $this->database->fetchOne("SELECT id FROM online_check_in_request WHERE status = 'pending'");
        self::assertIsString($request);
        $this->messageBus->dispatch(new AnswerVenueCheckInRequest(OnlineVenueScene::COMPETITION, $request, PlayerFixture::PLAYER_WITH_STRIPE, accept: true, participantId: $michael));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $url = '/en/team-invite/' . $michael;
        self::assertSame('open', $this->browser->request('GET', $url)->filter('[data-join-invite]')->attr('data-join-invite'));
        $this->browser->request('POST', $url, ['_token' => 'csrf-token', 'answer' => 'accept']);
        self::assertResponseRedirects($url, 303);
        $page = $this->browser->followRedirect()->filter('[data-join-invite="somebody_came"]');
        self::assertStringContainsString('Somebody has come under this name', $page->text());
        self::assertStringContainsString('The organiser will sort it out', $page->text());
        self::assertCount(0, $page->filter('form'));

        $asks = $this->browser->request('GET', self::ATTENDANCE)->filter('[data-venue-person="' . $michael . '"] [data-venue-account-asks]');
        self::assertStringContainsString('somebody else came under this name', $asks->text());
        self::assertSame('/en/participants-sheet/' . OnlineVenueScene::COMPETITION, $asks->filter('a')->attr('href'));

        // The organiser did not confirm it: the page says so, nothing is left to answer
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $claims = self::getContainer()->get(ParticipantLinkRequestRepository::class)->pendingOfParticipant(self::getContainer()->get(CompetitionParticipantRepository::class)->get($michael));
        self::assertCount(1, $claims);
        self::getContainer()->get(ParticipantLinks::class)->decline($claims[0], null, TestClock::now());
        $entityManager->flush();
        $page = $this->browser->request('GET', $url)->filter('[data-join-invite="not_confirmed"]');
        self::assertStringContainsString('The organiser did not confirm it', $page->text());
        self::assertCount(0, $page->filter('form'));

        // The organiser linked the account after all
        OnlineVenueScene::link($this->database, $michael, PlayerFixture::PLAYER_WITH_FAVORITES, ParticipantLinkMethod::ClaimApproved);
        self::assertSame('accepted', $this->browser->request('GET', $url)->filter('[data-join-invite]')->attr('data-join-invite'));
    }

    public function testADeviceNumberWeDidNotGiveIsNone(): void
    {
        OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $this->browser->request('GET', self::PAGE);
        $jar = $this->browser->getCookieJar();
        $ours = $jar->get(OnlineVenueCookie::DEVICE_NAME, self::PAGE);
        self::assertNotNull($ours);

        $this->browser->request('GET', self::PAGE);
        self::assertSame($ours->getValue(), $jar->get(OnlineVenueCookie::DEVICE_NAME, self::PAGE)?->getValue(), 'A known one stays');

        // Made up, as one of a release before would be: a new one, nobody is refused
        $madeUp = OnlineToken::generate();
        $jar->set(new Cookie(OnlineVenueCookie::DEVICE_NAME, $madeUp, null, self::PAGE, 'localhost', true));
        $this->browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertNotSame($madeUp, $jar->get(OnlineVenueCookie::DEVICE_NAME, self::PAGE)?->getValue());
    }

    public function testASecondPairRoundOffersTheSamePartner(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $more = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'More pairs', startsInMinutes: 400);

        $same = $this->firstStep('Quinn Newcomer')->filter('[data-online-venue-form-target="same"]');

        self::assertCount(1, $same);
        self::assertSame([[$more, $pairs, 'Same partner as in %round%']], $same->extract(['data-into', 'data-from', 'data-label']));
        self::assertNotNull($same->attr('hidden'), 'Nothing to take yet, and nothing without the script');
        self::assertNotSame($teams, $same->attr('data-into'));
    }

    public function testAnotherCompetitionsQuestionsWaitUntilItIsChosenAndAPlayerPicksFromTheirCoPuzzlers(): void
    {
        $this->partnersNobodyHasComeIn();
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
        OnlineVenueScene::coPuzzlers($this->database, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN);
        $this->database->executeStatement('INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (gen_random_uuid(), :blocker, :blocked, ' . TestClock::SQL_NOW . ')', ['blocker' => PlayerFixture::PLAYER_ADMIN, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE]);

        // A host of the event: "Take part yourself" (?form=1) past the host card
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', self::PAGE . '?form=1');
        $crawler = $this->firstStep(null);
        self::assertResponseStatusCodeSame(422);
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
        // Only similar to Arthur: the person waits at the door, and their partners with them
        $this->checkIn('Arthur', [
            $pairs => ['members' => [['name' => 'Nora Notoken']], 'name' => 'Quick <b>Corners'],
            $teams => ['members' => [['name' => 'Olivia Online'], ['name' => 'Wren Newcomer']], 'name' => ''],
        ]);
        self::assertResponseRedirects(self::PAGE, 303);
        $requestId = $this->database->fetchOne('SELECT id FROM online_check_in_request');
        self::assertIsString($requestId);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->browser->request('GET', self::ATTENDANCE);
        $row = $crawler->filter('[data-venue-waiting="' . $requestId . '"]');
        self::assertCount(1, $row->filter('form[data-venue-team-answer]'));
        self::assertCount(0, $row->filter('[data-venue-let-in-new], [data-venue-candidate]'));
        self::assertStringContainsString('Quick <b>Corners', $row->text());
        // Nora and Wren are one line each; Arthur is only similar, and Olivia has an account: both are asked
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, 'new'], $row->filter('details[data-venue-decided]:not([open])')->extract(['data-venue-decided']));
        self::assertCount(2, $row->filter('[data-venue-undecided]'));
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, 'new'], $row->filter('input[type="radio"][checked]')->extract(['value']));
        // She opened her link, and has not checked in: so says the question, and so says the list
        self::assertStringContainsString('opened their link already', $row->filter('[data-venue-partners="' . $teams . '"] [data-venue-undecided]')->text());
        self::assertStringNotContainsString('already checked in', $row->text());
        self::assertCount(1, $crawler->filter('[data-venue-group="missing"] [data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '"]'));
        // One row of buttons, "Don't let in" among them
        self::assertCount(3, $row->filter('.online-venue-buttons button'));

        $form = ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'with' => 'all'];
        $this->browser->request('POST', self::ATTENDANCE . '/' . $requestId, $form, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertStringContainsString('Choose who each partner is', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('POST', self::ATTENDANCE . '/' . $requestId, $form + [
            'partners' => [$teams => [OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'none']],
        ], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertStringContainsString('Arthur Anonymous is in, together with Nora Notoken, Olivia Online.', (string) $this->browser->getResponse()->getContent());

        $crawler = $this->browser->request('GET', self::ATTENDANCE . '?part=list');
        $nora = $crawler->filter('[data-venue-group="arrived"] [data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN . '"]');
        self::assertSame('Came with Arthur Anonymous', $nora->filter('[data-venue-came-with]')->text());
        self::assertCount(0, $nora->filter('[data-venue-take-back]'), 'They have not checked in: there is nothing to take back');
        // Nora is not entered in the teams, Olivia not in the pairs, and neither said a word: nobody is missing a partner
        self::assertCount(0, $crawler->filter('[data-venue-without-partner]'));
    }

    /**
     * In already, only the pair waits: below those at the door, one tap where one name is asked
     */
    public function testPairsToConfirmStandBelowTheDoor(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $doubles = [OnlineVenueScene::addParticipant($this->database, 'Sam Double'), OnlineVenueScene::addParticipant($this->database, 'Sam Double')];
        OnlineVenueScene::addParticipant($this->database, 'Ida Undecided');
        OnlineVenueScene::enter($this->database, $pairs, [OnlineVenueScene::addParticipant($this->database, 'Eve Entered')]);
        $this->checkIn('Arthur Anonymous', [$pairs => ['members' => [['name' => 'Sam Double']], 'name' => '']]);
        $this->checkIn('Nora Notoken', [$pairs => ['members' => [['name' => 'Olivia Online']], 'name' => ''], $teams => ['members' => [['name' => 'Sam Double'], ['name' => 'Wren Newcomer']], 'name' => '']]);
        $this->checkIn('Ida Undecided', [$pairs => ['members' => [['name' => '']], 'name' => '', 'later' => '1']]);
        $this->checkIn('Eve Entered', []);
        OnlineVenueScene::addParticipant($this->database, 'Gus Harbour');
        $this->checkIn('Gus Harbour', [$pairs => ['members' => [['name' => 'Olivia Online']], 'name' => '']]);
        $this->checkIn('Olivia', []);
        $requests = $this->database->fetchAllKeyValue('SELECT typed_name, id FROM online_check_in_request');
        $arthur = $requests['Arthur Anonymous'] ?? null;
        $nora = $requests['Nora Notoken'] ?? null;
        $gus = $requests['Gus Harbour'] ?? null;
        $olivia = $requests['Olivia'] ?? null;
        self::assertTrue(is_string($arthur) && is_string($nora) && is_string($gus) && is_string($olivia));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->browser->request('GET', self::ATTENDANCE);
        self::assertSame(['venue-waiting', 'venue-partners'], $crawler->filter('[data-venue-attendance-list] > section[id]')->extract(['id']));
        self::assertCount(1, $crawler->filter('#venue-waiting [data-venue-waiting]'));
        self::assertStringContainsString('Waiting for your answer: at the door (1)', $crawler->filter('#venue-waiting')->text());
        $one = $crawler->filter('[data-venue-confirm="' . $arthur . '"]');
        self::assertSame([...$doubles, 'new'], $one->filter('[data-venue-confirm-as]')->extract(['data-venue-confirm-as']));
        self::assertStringContainsString('2 people called Sam Double', $one->filter('[data-venue-alike]')->text());
        self::assertCount(0, $one->filter('input[type="radio"]'));
        self::assertCount(1, $one->filter('[data-venue-no-partner]'));
        $two = $crawler->filter('[data-venue-confirm="' . $nora . '"]');
        self::assertSame(['new'], $two->filter('details[data-venue-decided]')->extract(['data-venue-decided']));
        self::assertCount(2, $two->filter('[data-venue-undecided]'));
        self::assertCount(1, $two->filter('[data-venue-confirm-all]'));
        // Entered without anybody, or "I don't know yet" - never those whose pair waits for the host
        self::assertSame('Pairs (2): Eve Entered, Ida Undecided', trim((string) preg_replace('/\s+/', ' ', $crawler->filter('[data-venue-without-partner] .mng-card')->text())));
        self::assertSame('nobody', $this->partnersOn($this->browser->request('GET', '/en/compete/' . $this->tokenOf('Ida Undecided')))[0]['state'] ?? null);

        // One tap; the page without the script comes back to the same place: its words right above the pairs still to confirm
        $this->browser->request('POST', self::ATTENDANCE . '/' . $arthur . '/partners', ['_token' => 'csrf-token', 'decision' => 'yes', 'partners' => [$pairs => [$doubles[1]]]]);
        self::assertResponseRedirects(self::ATTENDANCE . '#venue-answer', 303);
        $landed = $this->browser->followRedirect();
        self::assertCount($landed->filter('#venue-partners')->count(), $landed->filter('#venue-answer[data-venue-answer="success"] + #venue-partners'));
        self::assertCount(1, $landed->filter('#venue-answer'));
        self::assertSame('with', $this->partnersOn($this->browser->request('GET', '/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS))[0]['state'] ?? null);

        // A hint before the start, above all and with the way there
        $crawler = $this->browser->request('GET', self::ATTENDANCE . '?part=list');
        self::assertCount(1, $crawler->filter('[data-venue-confirm="' . $gus . '"]'));
        self::assertSame('2 pairs or teams are waiting for your answer before the start', $crawler->filter('[data-venue-confirm-hint] a[href="#venue-partners"]')->text());

        // Scheduled: the page reads again at the start itself, nothing is pushed then
        self::assertCount(0, $crawler->filter('[data-venue-changes-at]'));
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = " . TestClock::SQL_NOW . " + INTERVAL '10 seconds' WHERE id = :id", ['id' => $pairs]);
        self::assertSame((string) ((TestClock::now()->getTimestamp() + 10) * 1000), $this->browser->request('GET', self::ATTENDANCE . '?part=list')->filter('[data-venue-attendance-list]')->attr('data-venue-changes-at'));

        // The round began meanwhile: its questions are the first thing, each with its own answer - the later round's waits below
        OnlineVenueScene::start($this->database, $pairs);
        $crawler = $this->browser->request('GET', self::ATTENDANCE . '?part=list');
        self::assertSame(['venue-partners-' . $pairs, 'venue-waiting', 'venue-partners'], $crawler->filter('[data-venue-attendance-list] > section[id]')->extract(['id']));
        self::assertSame('Pairs has started', trim($crawler->filter('[data-venue-urgent] .online-venue-urgent-mark')->text()));
        self::assertSame([$nora . '-' . $pairs, $gus . '-' . $pairs], $crawler->filter('[data-venue-urgent="' . $pairs . '"] [data-venue-confirm]')->extract(['data-venue-confirm']));
        self::assertSame([$nora], $crawler->filter('#venue-partners [data-venue-confirm]')->extract(['data-venue-confirm']));
        self::assertSame([$teams], $crawler->filter('#venue-partners [data-venue-partners]')->extract(['data-venue-partners']));
        self::assertSame('1 pair or team is waiting for your answer before the start', $crawler->filter('[data-venue-confirm-hint]')->text());
        self::assertCount($crawler->filter('[data-venue-urgent] form')->count(), $crawler->filter('[data-venue-urgent] form input[name="rounds[]"][value="' . $pairs . '"]'));

        // "No partner" there is about that round alone
        $this->browser->request('POST', self::ATTENDANCE . '/' . $nora . '/partners', ['_token' => 'csrf-token', 'decision' => 'no', 'rounds' => [$pairs]], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame([$gus . '-' . $pairs, $nora], $this->browser->request('GET', self::ATTENDANCE . '?part=list')->filter('[data-venue-confirm]')->extract(['data-venue-confirm']));

        // Over: the question nobody answered is gone by itself, the later one stays
        OnlineVenueScene::start($this->database, $pairs, '61 minutes');
        $crawler = $this->browser->request('GET', self::ATTENDANCE . '?part=list');
        self::assertSame([$nora], $crawler->filter('[data-venue-confirm]')->extract(['data-venue-confirm']));
        self::assertSame([$teams], $crawler->filter('[data-venue-confirm] [data-venue-partners]')->extract(['data-venue-partners']));

        // A form from before names somebody the organiser took off the list meanwhile
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $doubles[0]]);
        $this->browser->request('POST', self::ATTENDANCE . '/' . $nora . '/partners', ['_token' => 'csrf-token', 'decision' => 'yes', 'partners' => [$teams => [$doubles[0], 'new']]], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no longer on the list', (string) $this->browser->getResponse()->getContent());
        $this->browser->request('POST', self::ATTENDANCE . '/' . $olivia, ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => $doubles[0]]);
        self::assertResponseRedirects(self::ATTENDANCE . '#venue-answer', 303);
        $landed = $this->browser->followRedirect();
        self::assertStringContainsString('no longer on the list', $landed->filter('#venue-answer[data-venue-answer="warning"]')->text());
        self::assertCount(1, $landed->filter('#venue-answer + #venue-waiting'));
        $this->browser->request('POST', self::ATTENDANCE . '/take-back/' . $doubles[0], ['_token' => 'csrf-token'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no longer on the list', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('POST', self::ATTENDANCE . '/' . $nora . '/partners', ['_token' => 'csrf-token', 'decision' => 'no'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertStringContainsString('Nora Notoken has no partner for now.', (string) $this->browser->getResponse()->getContent());
        $crawler = $this->browser->request('GET', self::ATTENDANCE . '?part=list');
        self::assertCount(0, $crawler->filter('[data-venue-to-confirm]'));
        self::assertSame('Teams (1): Nora Notoken', trim((string) preg_replace('/\s+/', ' ', $crawler->filter('[data-venue-without-partner] .mng-card')->text())));
        $this->browser->request('POST', self::ATTENDANCE . '/' . $nora . '/partners', ['_token' => 'csrf-token', 'decision' => 'no'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertStringContainsString('Someone already answered this.', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * A partner's form put them together, and they name somebody else themselves: both read that a host decides, the host reads
     * both words - a yes takes them apart and says who is alone now, a no leaves them and never says "no partner"
     */
    public function testWhomSomebodyNamesThemselvesStandsAboveAFormOnEveryPage(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);

        foreach (['Hilda Brook', 'Gus Meadow', 'Jana Orchard', 'Ivo Quarry', 'Karl Lantern', 'Lena Whistle'] as $name) {
            OnlineVenueScene::addParticipant($this->database, $name);
        }

        foreach ([['Hilda Brook', 'Gus Meadow'], ['Gus Meadow', 'Jana Orchard'], ['Ivo Quarry', 'Karl Lantern'], ['Karl Lantern', 'Lena Whistle']] as [$name, $partner]) {
            $this->browser->getCookieJar()->clear();
            $this->checkIn($name, [$pairs => ['members' => [['name' => $partner]], 'name' => '']]);
            self::assertResponseStatusCodeSame(303);
        }

        self::assertSame([['roundId' => $pairs, 'round' => 'Pairs', 'state' => 'to_confirm', 'names' => 'Jana Orchard']], $this->linesOf('Gus Meadow'));
        self::assertSame([['roundId' => $pairs, 'round' => 'Pairs', 'state' => 'with', 'names' => 'Gus Meadow']], $this->linesOf('Hilda Brook'));
        $requests = $this->database->fetchAllKeyValue('SELECT typed_name, id FROM online_check_in_request');
        [$gus, $karl] = [$requests['Gus Meadow'], $requests['Karl Lantern']];
        self::assertTrue(is_string($gus) && is_string($karl));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $list = $this->browser->request('GET', self::ATTENDANCE . '?part=list');
        $card = $list->filter('[data-venue-confirm="' . $gus . '-' . $pairs . '"]');
        self::assertSame('Hilda Brook named Gus Meadow. Gus Meadow wants to play with Jana Orchard. With your yes, Gus Meadow no longer plays with Hilda Brook.', trim($card->filter('[data-venue-together="form"]')->text()));
        self::assertSame('Stays with Hilda Brook', trim($card->filter('[data-venue-no-partner]')->text()));
        // The one thing to do is not "Nobody is waiting", and it has one name on the page
        self::assertStringNotContainsString('Nobody is waiting', $list->text());
        self::assertStringContainsString('Waiting for your answer: pairs and teams (2)', $list->filter('#venue-partners')->text());

        $answer = function (string $request, array $form): string {
            $this->browser->request('POST', self::ATTENDANCE . '/' . $request . '/partners', ['_token' => 'csrf-token', ...$form], server: ['HTTP_ACCEPT' => 'application/json']);
            $said = self::json($this->browser)['message'];
            self::assertIsString($said);

            return $said;
        };
        self::assertSame('Gus Meadow plays with Jana Orchard. Pairs: Hilda Brook has no partner now.', $answer($gus, ['decision' => 'yes', 'rounds' => [$pairs]]));
        self::assertSame('Karl Lantern stays with Ivo Quarry.', $answer($karl, ['decision' => 'no', 'rounds' => [$pairs]]));

        self::assertSame(['with', 'Jana Orchard'], array_values(array_slice($this->linesOf('Gus Meadow')[0] ?? [], 2)));
        self::assertSame('nobody', $this->linesOf('Hilda Brook')[0]['state'] ?? null);
        self::assertSame(['with', 'Ivo Quarry'], array_values(array_slice($this->linesOf('Karl Lantern')[0] ?? [], 2)));
        self::assertSame('Pairs (1): Hilda Brook', trim((string) preg_replace('/\s+/', ' ', $this->browser->request('GET', self::ATTENDANCE . '?part=list')->filter('[data-venue-without-partner] .mng-card')->text())));
    }

    /**
     * The organiser's own pair stays: they read who put them together, the host at the door reads it before "Let in all" - and
     * who plays with others in a full pair can not be chosen, with the reason
     */
    public function testAnOrganisersPairStaysAndNobodyIsOfferedWhoHasNoPlace(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $gus = OnlineVenueScene::addParticipant($this->database, 'Gus Meadow');
        $ivo = OnlineVenueScene::addParticipant($this->database, 'Ivo Quarry');
        $ben = OnlineVenueScene::addParticipant($this->database, 'Ben Harbour');
        OnlineVenueScene::enter($this->database, $pairs, [$gus, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN], together: true);
        OnlineVenueScene::enter($this->database, $pairs, [$ivo, OnlineVenueScene::addParticipant($this->database, 'Hilda Brook')], together: true);
        OnlineVenueScene::enter($this->database, $pairs, [$ben, OnlineVenueScene::addParticipant($this->database, 'Cleo Company')], together: true);
        $named = static fn (string $partner): array => [$pairs => ['members' => [['name' => $partner]], 'name' => '']];

        $this->checkIn('Gus Meadow', $named('Olivia Online'));
        self::assertSame([['roundId' => $pairs, 'round' => 'Pairs', 'state' => 'by_organiser', 'names' => 'Nora Notoken']], $this->partnersOn($this->browser->followRedirect()));
        $this->browser->getCookieJar()->clear();
        $this->checkIn('Ivo', $named('Olivia Online'));
        $this->browser->getCookieJar()->clear();
        $this->checkIn('Arthur Anonymous', $named('Ben Harbour'));
        $requests = $this->database->fetchAllKeyValue('SELECT typed_name, id FROM online_check_in_request');
        [$ivos, $arthurs, $guss] = [$requests['Ivo'], $requests['Arthur Anonymous'], $requests['Gus Meadow']];
        self::assertTrue(is_string($ivos) && is_string($arthurs) && is_string($guss));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $list = $this->browser->request('GET', self::ATTENDANCE . '?part=list');
        self::assertCount(0, $list->filter('[data-venue-confirm^="' . $guss . '"]'));
        $door = $list->filter('[data-venue-waiting="' . $ivos . '"]');
        self::assertSame('Ivo Quarry plays with Hilda Brook here: the organiser put them together, and that stays. To change it, use the participants sheet.', trim($door->filter('[data-venue-together="organiser"]')->text()));
        self::assertSame(['none'], $door->filter('[data-venue-partners="' . $pairs . '"] input[type="radio"][checked]')->extract(['value']));
        $asked = $list->filter('[data-venue-confirm="' . $arthurs . '"]');
        self::assertCount(1, $asked->filter('button[disabled][data-venue-confirm-as="' . $ben . '"]'));
        self::assertStringContainsString('with Cleo Company', $asked->text());
        self::assertStringContainsString("No spot left there, so you can't choose them here", $asked->text());

        $this->browser->request('POST', self::ATTENDANCE . '/' . $ivos, ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => $ivo, 'with' => 'all', 'partners' => [$pairs => ['none']]], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame('Ivo Quarry is in, together with Hilda Brook. Their page opens by itself.', self::json($this->browser)['message']);
    }

    /**
     * The first name typed for a pair is its name: who typed another one reads which it has - nobody else does, nor who typed the
     * same one
     */
    public function testWhoTypedAnotherTeamNameReadsWhichOneTheTeamHas(): void
    {
        $this->partnersNobodyHasComeIn();
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $line = static fn (string $partner, string ...$name): array => [['roundId' => $pairs, 'round' => 'Pairs', 'state' => 'with', 'names' => $partner, ...$name]];

        foreach ([['Bo Lin', 'Ada Poe', 'The Corner Pieces'], ['Ada Poe', 'Bo Lin', 'Second Thoughts'], ['Uma Larch', 'Wim Aspen', ''], ['Wim Aspen', 'Uma Larch', 'Late Namers'], ['Cy Moss', 'Leo Marsh', 'Tea and Edges'], ['Leo Marsh', 'Cy Moss', 'tea and  edges']] as [$name, $partner, $teamName]) {
            $this->browser->getCookieJar()->clear();
            $this->checkIn($name, [$pairs => ['members' => [['name' => $partner]], 'name' => $teamName]]);
            self::assertResponseStatusCodeSame(303);
        }

        self::assertSame($line('Bo Lin', teamName: 'The Corner Pieces'), $this->linesOf('Ada Poe'));
        self::assertSame($line('Ada Poe'), $this->linesOf('Bo Lin'));
        self::assertSame($line('Uma Larch'), $this->linesOf('Wim Aspen'), 'It is the name they typed');
        self::assertSame($line('Wim Aspen'), $this->linesOf('Uma Larch'));
        self::assertSame($line('Cy Moss'), $this->linesOf('Leo Marsh'));
    }

    /**
     * In a pair round with nobody - entered by the organiser, nothing typed - is never "You are not entered", before the start,
     * while the round runs and once it is over
     */
    public function testEnteredWithoutAPartnerIsSaidSo(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $rosa = OnlineVenueScene::addParticipant($this->database, 'Rosa Field');
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => $rosa]);
        OnlineVenueScene::enter($this->database, $pairs, [$rosa]);
        $this->checkIn('Rosa Field', []);
        $screen = fn (): Crawler => $this->browser->request('GET', '/en/compete/' . $this->tokenOf('Rosa Field'))->filter('[data-compete-screen="not_entered"]:not([hidden])');

        $page = $this->browser->request('GET', '/en/compete/' . $this->tokenOf('Rosa Field'));
        self::assertSame('nobody', $this->partnersOn($page)[0]['state'] ?? null);
        self::assertSame('You are checked in', trim($screen()->filter('h1 > :not([hidden])')->text()));
        self::assertStringContainsString('no partner', $screen()->filter('[data-compete-show="awaitsPartner"]:not([hidden])')->text());

        // The same after the host took the check-in back
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('POST', self::ATTENDANCE . '/take-back/' . $rosa, ['_token' => 'csrf-token'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $this->clockChanged($pairs);
        self::assertSame([$pairs, 'nobody', null], $this->stateOf('Rosa Field'));

        OnlineVenueScene::start($this->database, $pairs);
        $this->clockChanged($pairs);
        self::assertSame([$pairs, 'nobody', null], $this->stateOf('Rosa Field'));
        self::assertStringContainsString('no partner', $screen()->filter('[data-compete-show="awaitsPartner"]:not([hidden])')->text());
        self::assertCount(1, $screen()->filter('[role="timer"]:not([hidden])'));
        self::assertCount(0, $screen()->filter('[data-compete-show="roundTimes"]:not([hidden]), [data-compete-field="notEntered"]:not([hidden])'));

        // The event's last round, the individual one is over too
        OnlineVenueScene::start($this->database, OnlineVenueScene::SOLO, '200 minutes');
        OnlineVenueScene::start($this->database, $pairs, '61 minutes');
        $this->clockChanged($pairs);
        $over = $screen();
        self::assertSame('You had no partner in this round', trim($over->filter('h1 > :not([hidden])')->text()));
        self::assertStringContainsString('Pairs is over. If you played, please write to the organiser.', $over->text());
        self::assertCount(0, $over->filter('[data-compete-show="awaitsPartner"]:not([hidden]), [data-compete-show="practiceHint"]:not([hidden]), [role="timer"]:not([hidden])'));
    }

    /**
     * "Your team's only link" only where it is: a member of three who checked in has their own
     */
    public function testATeamReadsOnlyLinkOnlyWhenItIs(): void
    {
        $this->partnersNobodyHasComeIn();
        $teams = OnlineVenueScene::addTeamRound($this->database, $this->messageBus, 'Teams', 4, 300);
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :arthur', ['arthur' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        $this->checkIn('Arthur Anonymous', [$teams => ['members' => [['name' => 'Karl Lantern'], ['name' => 'Lena Whistle']], 'name' => '']]);
        $hint = fn (): string => $this->browser->request('GET', '/en/compete/' . OnlineRoundsFixture::TOKEN_ANONYMOUS)->filter('[data-compete-field="teamHint"]')->text();
        self::assertStringContainsString("team's only link", $hint());

        $this->browser->getCookieJar()->clear();
        $this->checkIn('Karl Lantern', []);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('Your team competes on one phone - the one that gets ready last runs the timing.', trim($hint()));
    }

    /**
     * A null byte and other control characters from a script: cleaned or refused, never a server error - whoever types them
     */
    public function testControlCharactersAreNeverAServerError(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $this->checkIn("Gus\0 Har\x07bour", [$pairs => ['members' => [['name' => "Wren\0 New\x1Bcomer"]], 'name' => "Quick\0 Cor\x08ners"]]);
        self::assertContains($this->browser->getResponse()->getStatusCode(), [303, 422]);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM competition_participant WHERE name ~ '[[:cntrl:]]'"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM competition_team WHERE name ~ '[[:cntrl:]]'"));

        $this->browser->getCookieJar()->clear();
        $this->checkIn('Arthur', [$pairs => ['members' => [['name' => 'Nora']], 'name' => '']]);
        $request = $this->database->fetchOne("SELECT id FROM online_check_in_request WHERE typed_name = 'Arthur'");
        self::assertIsString($request);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('POST', self::ATTENDANCE . '/' . $request, ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => 'new', 'shown_name' => "Arthur\0 of\x07 Corners", 'with' => 'all', 'partners' => [$pairs => ['new']], 'partner_names' => [$pairs => ["Nora\0 of\x1B Corners"]]], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame('Arthur of Corners is in, together with Nora of Corners. Their page opens by itself.', self::json($this->browser)['message']);

        // "I'm playing instead of ..."
        $this->browser->getCookieJar()->clear();
        $this->browser->request('POST', self::PAGE, ['_token' => 'csrf-token', 'act' => 'check_in', 'passcode' => OnlineVenueScene::PASSCODE, 'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN, 'name' => 'Sub Stitute', 'instead_of' => "Nora\0 No\x07token"]);
        self::assertContains($this->browser->getResponse()->getStatusCode(), [303, 422]);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM online_check_in_request WHERE concat(typed_name, instead_of_name) ~ '[[:cntrl:]]'"));
    }

    /**
     * @phpstan-impure
     *
     * @return list<array<string, string>>
     */
    private function linesOf(string $name): array
    {
        return $this->partnersOn($this->browser->request('GET', '/en/compete/' . $this->tokenOf($name)));
    }

    private function scalar(string $sql): string|int
    {
        $value = $this->database->fetchOne($sql);
        self::assertTrue(is_string($value) || is_int($value));

        return $value;
    }

    public function testTheHostLetsInThePersonAlone(): void
    {
        $pairs = OnlineVenueScene::addTeamRound($this->database, $this->messageBus);
        $this->checkIn('Arthur', [$pairs => ['members' => [['name' => 'Nora']], 'name' => '']]);
        $requestId = $this->database->fetchOne('SELECT id FROM online_check_in_request');
        self::assertIsString($requestId);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('POST', self::ATTENDANCE . '/' . $requestId, ['_token' => 'csrf-token', 'decision' => 'yes', 'participant' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'with' => 'none']);
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();

        self::assertCount(1, $crawler->filter('[data-venue-group="arrived"] [data-venue-person]'));
        self::assertStringContainsString('Arthur Anonymous', $crawler->filter('[data-venue-without-partner]')->text());
        self::assertCount(1, $crawler->filter('[data-venue-group="missing"] [data-venue-person="' . OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN . '"]'));
    }

    /**
     * @return list<array<string, string>> the lines the page brings along (partners_panel.js draws them at once)
     */
    private function partnersOn(Crawler $page): array
    {
        /** @var list<array<string, string>> $lines */
        $lines = json_decode((string) $page->filter('[data-compete-panel="partners"]')->attr('data-compete-partners'), true, flags: JSON_THROW_ON_ERROR);

        return $lines;
    }

    private function tokenOf(string $name): string
    {
        $token = $this->database->fetchOne('SELECT online_token FROM competition_participant WHERE name = :name', ['name' => $name]);
        self::assertIsString($token);

        return $token;
    }

    private function formKeyOf(Crawler $page): string
    {
        self::assertResponseStatusCodeSame(422);

        return (string) $page->filter('input[name="form_key"]')->attr('value');
    }

    /**
     * The check-in step as the page sends it: no partner field yet - the server answers with the partner step, or lets in
     *
     * @param array<string, mixed> $extra
     */
    private function firstStep(null|string $name, array $extra = []): Crawler
    {
        return $this->browser->request('POST', self::PAGE, [
            '_token' => 'csrf-token',
            'act' => 'check_in',
            'passcode' => OnlineVenueScene::PASSCODE,
            'cf-turnstile-response' => TurnstileHttpMock::PASSING_VENUE_TOKEN,
        ] + ($name !== null ? ['name' => $name] : []) + $extra);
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

    /**
     * @return array{mixed, mixed, mixed} the round the person's page is about, what they wait for there, their entry
     */
    private function stateOf(string $name): array
    {
        $this->browser->request('GET', '/api/compete/' . $this->tokenOf($name) . '/state');
        self::assertResponseIsSuccessful();
        /** @var array{round: array<string, mixed>, entry: mixed} $state */
        $state = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return [$state['round']['id'], $state['round']['awaits'] ?? null, $state['entry']];
    }
}
