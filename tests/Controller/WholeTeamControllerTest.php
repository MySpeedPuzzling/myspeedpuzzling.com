<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Events\RegistrationPlacesChanged;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\LeaveWholeTeam;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\TeammateToRegister;
use SpeedPuzzling\Web\Value\TeamToRegister;
use SpeedPuzzling\Web\Value\WholeTeamActor;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * One person registers the whole pair or team, on the pages (docs/features/competitions-management/registration.md): the form, "Your
 * registration" of the captain and of a teammate, the windows, the opened link and the way there from the bell. The rules are
 * WholeTeamPeopleTest's.
 */
final class WholeTeamControllerTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string FIRST = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string TEAMS = '018d0005-0000-0000-0000-0000000000c2';
    private const string PAGE = '/en/my-registration/' . self::EVENT;
    private const string TEAM_PAGE = self::PAGE . '/team/' . self::TEAMS;
    private const string ROUNDS = '/en/choose-rounds/' . self::EVENT;
    private const string GUEST = '/en/register-without-account/' . self::EVENT;
    private const string CARD = '#whole-team-' . self::TEAMS;
    private const array WINDOW = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'];
    private const string CAPTAIN = PlayerFixture::PLAYER_REGULAR;
    private const string MATE = PlayerFixture::PLAYER_WITH_FAVORITES;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database()->executeStatement("UPDATE competition SET date_from = '2026-12-13', date_to = NULL WHERE id = ?", [self::EVENT]);
        $this->database()->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, category, team_size) SELECT ?, competition_id, 'Teams', 60, starts_at + INTERVAL '1 day', 'team', 4 FROM competition_round WHERE id = ?",
            [self::TEAMS, self::FIRST],
        );
        $this->settings(payment: 'Bank 123/0100');
    }

    public function testTheFormAsksForTheTeamAndTheWholeTeamIsRegistered(): void
    {
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $form = $this->browser->request('GET', self::ROUNDS);
        self::assertSelectorTextContains('body', 'Teams - one person registers everybody');
        self::assertSelectorTextNotContains('body', 'each member registers');
        self::assertSelectorTextContains('[data-whole-team-field="team"]', 'Your team takes all 4 places.');
        self::assertSelectorTextContains('[data-whole-team-field="team"]', 'Only write down people who know about it.');
        self::assertSelectorExists('[data-whole-team-field="team"][hidden]', 'It comes with its round');

        // Too many: said at the field, everything else stays
        $page = $this->post(self::ROUNDS, $form, ['rounds' => [self::TEAMS], 'team' => [self::TEAMS => ['asked' => '1', 'text' => 'Night Owls', 'people' => ['Kim', 'Lee', 'Sam', 'Alex']]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('There are more people than places.', $page->filter('[data-whole-team-field="team"]')->text());
        self::assertSelectorNotExists('[data-whole-team-field="team"][hidden]');
        self::assertInputValueSame('team[' . self::TEAMS . '][text]', 'Night Owls');

        $this->dispatch(null);
        $this->post(self::ROUNDS, $form, ['rounds' => [self::TEAMS], 'team' => [self::TEAMS => ['asked' => '1', 'text' => 'Night <b>Owls</b>', 'people' => ['Kim', '', 'Lee <i>Rowe</i>']]]]);
        self::assertResponseStatusCodeSame(303);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertSelectorTextContains(self::CARD . ' h2', 'Night <b>Owls</b>');
        self::assertSame(['captain', 'not_used', 'not_used', 'free'], $page->filter(self::CARD . ' [data-whole-team-person]')->extract(['data-whole-team-person']));
        self::assertSelectorTextContains(self::CARD, 'Lee <i>Rowe</i>');
        self::assertSelectorTextContains(self::CARD, 'Looks after the team');
        self::assertSelectorNotExists('[data-registration-leave="button"]');
        self::assertSelectorExists('[data-registration-leave="whole_team"]', 'Their only round: what becomes of the team is asked');
        self::assertStringNotContainsString('/en/claim/', $page->html(), 'A link only in its own window');
    }

    /** Where people register one by one the pages stay as they were */
    public function testARoundWithoutTheSettingHasNoneOfIt(): void
    {
        $this->settings(isWhole: false);
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $page = $this->browser->request('GET', self::ROUNDS)->html();
        self::assertStringNotContainsString('one person registers everybody', $page);
        self::assertStringNotContainsString('data-whole-team', $page);
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, self::CAPTAIN, [self::TEAMS]));
        self::assertStringNotContainsString('whole-team', $this->browser->request('GET', self::PAGE)->filter('main')->html());
        $this->browser->request('GET', self::TEAM_PAGE . '?do=add');
        self::assertResponseRedirects(self::PAGE);
    }

    /** Until the events of February 2027 are over the pages of an online one change no word and no distance */
    public function testAnOnlineEventKeepsItsWordsAndRows(): void
    {
        $this->settings(isWhole: false);
        $this->database()->insert('competition_participant', ['id' => Uuid::uuid7()->toString(), 'competition_id' => self::EVENT, 'name' => 'Robin Listed', 'source' => 'imported']);
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, self::CAPTAIN, [self::TEAMS]));
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $change = 'a[href="/en/join-event/' . self::EVENT . '"]';

        foreach ([['false', 'Change my name', 1], ['true', 'Change name', 0]] as [$isOnline, $words, $roomy]) {
            $this->database()->executeStatement("UPDATE competition SET is_online = {$isOnline} WHERE id = ?", [self::EVENT]);
            self::assertSame($words, $this->browser->request('GET', self::PAGE)->filter($change)->text());
            self::assertCount($roomy, $this->browser->request('GET', self::ROUNDS)->filter('.rr-months--roomy'));
        }
    }

    public function testTheCaptainsWindows(): void
    {
        $this->register(['Kim', 'Lee']);
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);

        // Somebody more: the card comes back in the place of the old one
        $form = $this->open('add');
        self::assertSelectorTextContains('.modal-title', 'Add a teammate');
        $this->window('add', $form, ['team' => [self::TEAMS => ['asked' => '1', 'people' => [1 => '']]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#whole-team-error', 'Write a name.');
        $this->window('add', $form, ['team' => [self::TEAMS => ['asked' => '1', 'people' => [1 => 'Sam']]]]);
        $stream = $this->stream();
        self::assertStringContainsString('target="whole-team-' . self::TEAMS . '"', $stream);
        self::assertStringContainsString('Sam', $stream);
        self::assertStringContainsString('Added. Now send them their link.', $stream);

        // Kim's link, only in Kim's window
        $kim = $this->idOf('Kim');
        $window = $this->open('person', $kim);
        self::assertStringContainsString('/en/claim/' . $this->tokenOf('Kim'), $window->html());
        self::assertStringNotContainsString($this->tokenOf('Lee'), $window->html());

        $this->window('person-name', $this->open('person-name', $kim), ['name' => 'Kim Novak'], $kim);
        self::assertStringContainsString('Kim Novak', $this->stream());
        $this->window('team-name', $this->open('team-name'), ['team' => [self::TEAMS => ['asked' => '1', 'text' => 'Night Owls']]]);
        self::assertStringContainsString('Night Owls', $this->stream());
        $this->window('take-off', $this->open('take-off', $kim), [], $kim);
        self::assertStringContainsString('Kim Novak is not on the list any more. The place is free.', $this->stream());
        self::assertSame(0, $this->peopleNamed('Kim Novak'));

        // An old form changes nothing, a page from before opens the page again
        $this->browser->request('POST', self::TEAM_PAGE . '?do=team-name', ['_token' => 'old', 'team' => [self::TEAMS => ['asked' => '1', 'text' => 'Old']]], server: self::WINDOW);
        self::assertResponseStatusCodeSame(422);
        $this->browser->request('GET', self::TEAM_PAGE . '?do=take-off&person=' . $kim, server: self::WINDOW);
        self::assertSelectorExists('turbo-frame#modal-frame a[href="' . self::PAGE . '"]');

        // Without JavaScript every window is a page
        $this->browser->request('GET', self::TEAM_PAGE . '?do=add');
        self::assertSelectorTextSame('h1', 'Add a teammate');
    }

    /** Somebody picked from the suggestions needs no link. That a block stopped the question is not told by other words */
    public function testAfterAPickedPlayerTheLinkIsNotTheOnlyWay(): void
    {
        $this->register(['Kim']);
        $this->database()->insert('user_block', ['id' => Uuid::uuid7()->toString(), 'blocker_id' => PlayerFixture::PLAYER_WITH_STRIPE, 'blocked_id' => self::CAPTAIN, 'blocked_at' => '2026-10-01 10:00:00', 'source' => 'self']);
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);

        foreach ([self::MATE => PlayerFixture::PLAYER_WITH_FAVORITES_NAME, PlayerFixture::PLAYER_WITH_STRIPE => PlayerFixture::PLAYER_WITH_STRIPE_NAME] as $playerId => $name) {
            $this->window('add', $this->open('add'), ['team' => [self::TEAMS => ['asked' => '1', 'people' => [1 => $name], 'players' => [1 => $playerId]]]]);
            $stream = $this->stream();
            self::assertStringContainsString($name, $stream);
            self::assertStringContainsString('Added. They&#039;re asked in their bell, and you can send them their link too.', $stream);
        }
    }

    public function testATeammateSeesWhoPaysAndNoLinkAndLeaves(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->takePlace('Kim', self::MATE);
        $token = $this->tokenOf('Lee');
        TestingLogin::asPlayer($this->browser, self::MATE);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertSame(['taken', 'captain', 'not_used', 'free'], $page->filter(self::CARD . ' [data-whole-team-person]')->extract(['data-whole-team-person']));
        self::assertSelectorTextContains('[data-whole-team-pays]', 'John Doe looks after the payment for the whole team.');
        self::assertStringNotContainsString('Bank 123/0100', $page->html(), 'Whoever pays reads how');
        self::assertStringContainsString('You can change this until ', $page->filter('[data-registration-until]')->text(), 'As long as the captain can');

        foreach (['add', 'person&person=' . $this->idOf('Lee'), 'take-off&person=' . $this->idOf('Lee'), 'hand-over'] as $step) {
            $window = $this->browser->request('GET', self::TEAM_PAGE . '?do=' . $step, server: self::WINDOW);
            self::assertSelectorNotExists('form', $step);
            self::assertStringNotContainsString($token, $window->html());
        }

        $form = $this->open('end');
        self::assertSelectorTextContains('[data-whole-team-form="end"]', 'John Doe can give it to somebody else.');
        $this->window('end', $form, []);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->peopleNamed('Kim'));
        self::assertSame(1, $this->peopleNamed('Lee'));
    }

    public function testTheCaptainSaysWhatBecomesOfTheTeam(): void
    {
        $this->register(['Kim', 'Lee']);
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $form = $this->open('end');
        self::assertSelectorTextContains('[data-whole-team-lost]', 'Everybody loses their place, also: Kim, Lee.');

        // Kim takes the place while the window is open: nothing goes, the page tells anew
        $this->takePlace('Kim', self::MATE);
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $this->window('end', $form, []);
        self::assertSame(1, $this->peopleNamed('Lee'));

        $form = $this->open('end');
        self::assertSelectorTextContains('[data-whole-team-choice]', 'Kim looks after the team');
        self::assertSelectorTextContains('[data-whole-team-choice]', 'Cancel the whole team');
        $this->window('end', $form, ['team_end' => [self::TEAMS => $this->idOf('Kim')]]);
        self::assertSame($this->idOf('Kim'), $this->database()->fetchOne('SELECT captain_id FROM competition_team_registration'));

        TestingLogin::asPlayer($this->browser, self::MATE);
        $this->window('end', $this->open('end'), ['team_end' => [self::TEAMS => 'all']]);
        self::assertSame([0, 0], [$this->database()->fetchOne('SELECT COUNT(*) FROM competition_team_registration'), $this->peopleNamed('Lee')]);
    }

    public function testTheOpenedLinkTakesThePlaceOrSaysNo(): void
    {
        $this->register(['Kim', 'Lee']);
        $kim = '/en/claim/' . $this->tokenOf('Kim');

        // A mail program opens links by itself: nothing changes
        $page = $this->browser->request('GET', $kim . '?not_playing=1');
        self::assertSelectorTextContains('[data-claim-team]', 'John Doe registered you for a team.');
        self::assertSelectorTextContains('[data-team-place="team"]', 'In the team: John Doe, Lee, Kim');
        self::assertSelectorTextContains('[data-claim-message]', "Kim won't play at Czech National Championship 2024?");
        self::assertSelectorTextSame('[data-claim-way-back]', 'John Doe will see it. If you change your mind, ask them for a new link.');
        self::assertSame(1, $this->peopleNamed('Kim'));
        $this->browser->request('GET', $kim . '/not-playing');
        self::assertResponseStatusCodeSame(405);

        // Without an account
        $this->browser->submit($page->filter('[data-claim-not-playing]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->peopleNamed('Kim'));
        $gone = $this->browser->request('GET', $kim);
        self::assertResponseStatusCodeSame(404);
        self::assertStringContainsString('Ask the person who gave it to you for a new one.', $gone->filter('[data-claim-message]')->text(), 'From the organisers or from a captain: true for both');

        $lee = '/en/claim/' . $this->tokenOf('Lee');
        $this->browser->request('GET', $lee);
        self::assertSelectorTextContains('[data-claim-message]', 'To take your place, sign in or create an account.');
        self::assertSelectorExists('[data-claim-not-me]');
        TestingLogin::asPlayer($this->browser, self::MATE);
        $page = $this->browser->request('GET', $lee);
        self::assertSelectorTextSame('[data-claim-confirm]', 'Take my place');
        $this->browser->submit($page->filter('[data-claim-confirm]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::MATE, $this->database()->fetchOne('SELECT player_id FROM competition_participant WHERE id = ?', [$this->idOf('Lee')]));

        // Taken: the link takes nobody off any more
        $this->browser->request('GET', $lee . '?not_playing=1');
        self::assertSelectorNotExists('[data-claim-not-playing]');
        self::assertSelectorNotExists('[data-claim-ask-not-playing]');
    }

    /** A personal link of somebody in no team that one person registered says none of it */
    public function testAnotherPersonalLinkStaysAsItWas(): void
    {
        $this->database()->insert('competition_participant', ['id' => Uuid::uuid7()->toString(), 'competition_id' => self::EVENT, 'name' => 'Robin Listed', 'source' => 'imported', 'claim_token' => 'C1aimRobinListed222222']);
        $this->browser->request('GET', '/en/claim/C1aimRobinListed222222');
        self::assertSelectorTextContains('[data-claim-message]', 'Is this you?');
        self::assertSelectorNotExists('[data-claim-team], [data-claim-ask-not-playing], [data-claim-not-me]');
    }

    public function testTheBellLeadsToTheOpenedLink(): void
    {
        $this->register([new TeammateToRegister(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, self::MATE)]);
        $this->work();
        $asked = self::PAGE . '/team-place/' . self::TEAMS;
        TestingLogin::asPlayer($this->browser, self::MATE);
        $bell = $this->browser->request('GET', '/en/notifications');
        self::assertSelectorTextContains('[data-testid="registered-for-team-notification"]', 'John Doe registered you for their team');
        self::assertStringNotContainsString($this->tokenOf(PlayerFixture::PLAYER_WITH_FAVORITES_NAME), $bell->html());
        $this->browser->click($bell->filter('[data-testid="team-place-not-playing"]')->link());
        self::assertResponseRedirects('/en/claim/' . $this->tokenOf(PlayerFixture::PLAYER_WITH_FAVORITES_NAME) . '?not_playing=1');

        // Nobody else gets there
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->request('GET', $asked);
        self::assertResponseRedirects(self::PAGE);
    }

    public function testATickTakenOffAsksTheSameBesideTheOtherRounds(): void
    {
        $this->register(['Kim']);
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, self::CAPTAIN, [self::FIRST]));
        $this->takePlace('Kim', self::MATE);
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $form = $this->browser->request('GET', self::ROUNDS);
        self::assertSelectorExists('[data-round-choice-target="teamEnd"][data-round="' . self::TEAMS . '"]');

        $this->post(self::ROUNDS, $form, ['rounds' => [self::FIRST], 'had' => [self::FIRST, self::TEAMS]]);
        self::assertSame($this->rowOf(self::CAPTAIN), $this->database()->fetchOne('SELECT captain_id FROM competition_team_registration'), 'Not said what becomes of the team');
        $this->dispatch(null);
        $this->post(self::ROUNDS, $form, ['rounds' => [self::FIRST], 'had' => [self::FIRST, self::TEAMS], 'team_end' => [self::TEAMS => $this->idOf('Kim')]]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame($this->idOf('Kim'), $this->database()->fetchOne('SELECT captain_id FROM competition_team_registration'));
        self::assertSame([self::FIRST], $this->database()->fetchFirstColumn('SELECT round_id FROM competition_participant_round WHERE participant_id = ?', [$this->rowOf(self::CAPTAIN)]));
    }

    /** Kim was to look after it and has left: the others keep their places, and nothing is saved */
    public function testATeamIsNeverCancelledBecauseWhoWasChosenLeft(): void
    {
        $this->register(['Kim', 'Lee']);
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, self::CAPTAIN, [self::FIRST]));
        $this->takePlace('Kim', self::MATE);
        $kim = $this->idOf('Kim');
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $form = $this->browser->request('GET', self::ROUNDS);
        $window = $this->open('end');
        $this->dispatch(new LeaveWholeTeam(new WholeTeamActor(self::EVENT, self::TEAMS, self::MATE)));

        $page = $this->post(self::ROUNDS, $form, ['rounds' => [], 'had' => [self::FIRST, self::TEAMS], 'team_end' => [self::TEAMS => $kim]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('They have not taken their place, or left it. Choose somebody else.', $page->text());
        $this->window('end', $window, ['team_end' => [self::TEAMS => $kim]]);
        self::assertSame([$this->rowOf(self::CAPTAIN), 1], [$this->database()->fetchOne('SELECT captain_id FROM competition_team_registration'), $this->peopleNamed('Lee')]);
        self::assertSame(2, $this->database()->fetchOne('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = ?', [$this->rowOf(self::CAPTAIN)]));
    }

    /** The round began while the form was open: the other rounds are saved by then, and the page says both */
    public function testWhatIsSavedIsSaidWhenTheTeamStays(): void
    {
        $this->register(['Kim']);
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, self::CAPTAIN, [self::FIRST]));
        $this->takePlace('Kim', self::MATE);
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $form = $this->browser->request('GET', self::ROUNDS);
        $this->database()->executeStatement('UPDATE competition_round SET starts_at = ? WHERE id = ?', [self::getContainer()->get(ClockInterface::class)->now()->modify('-1 hour')->format('Y-m-d H:i:s'), self::TEAMS]);

        $this->dispatch(null);
        $this->post(self::ROUNDS, $form, ['rounds' => [], 'had' => [self::FIRST, self::TEAMS], 'team_end' => [self::TEAMS => $this->idOf('Kim')]]);
        self::assertResponseStatusCodeSame(303);
        self::assertStringContainsString('Your other changes are saved. Your pair or team stayed as it was', $this->browser->followRedirect()->text());
        self::assertSame($this->rowOf(self::CAPTAIN), $this->database()->fetchOne('SELECT captain_id FROM competition_team_registration'));
        self::assertSame([self::TEAMS], $this->database()->fetchFirstColumn('SELECT round_id FROM competition_participant_round WHERE participant_id = ?', [$this->rowOf(self::CAPTAIN)]));
    }

    /** Without an account: written down with the form, on the lists once the e-mail is confirmed, changed behind the personal link */
    public function testAGuestRegistersTheWholeTeam(): void
    {
        self::getContainer()->get('limiter.guest_registration_email')->create('captain@example.com')->reset();
        $form = $this->browser->request('GET', self::GUEST)->filter('[data-guest-registration-form]');
        $this->post(self::GUEST, $form, [
            'name' => 'Robin Reed', 'email' => 'captain@example.com', 'country' => '', 'rounds' => [self::TEAMS], 'cf-turnstile-response' => TurnstileHttpMock::PASSING_GUEST_TOKEN,
            'team' => [self::TEAMS => ['asked' => '1', 'text' => 'Night Owls', 'people' => ['Kim', '', 'Lee']]],
        ]);
        self::assertSame(0, $this->peopleNamed('Kim'), 'Nobody before the address is confirmed');
        $mails = self::getMailerMessages();
        $mail = end($mails);
        self::assertInstanceOf(TemplatedEmail::class, $mail);
        self::assertSame(1, preg_match('~/en/registration/\w+~', (string) $mail->getHtmlBody(), $link));
        $this->browser->submit($this->browser->request('GET', $link[0])->filter('[data-guest-confirm]')->form());
        self::assertResponseRedirects($link[0], 303);

        $page = $this->browser->request('GET', $link[0]);
        self::assertSame(['captain', 'not_used', 'not_used', 'free'], $page->filter(self::CARD . ' [data-whole-team-person]')->extract(['data-whole-team-person']));
        self::assertNull($this->database()->fetchOne('SELECT teams FROM guest_registration'), 'Kept only until then');
        $window = $this->browser->request('GET', $link[0] . '/team/' . self::TEAMS . '?do=person&person=' . $this->idOf('Kim'), server: self::WINDOW);
        self::assertStringContainsString($this->tokenOf('Kim'), $window->html());

        $add = $link[0] . '/team/' . self::TEAMS . '?do=add';
        $this->post($add, $this->browser->request('GET', $add), ['team' => [self::TEAMS => ['asked' => '1', 'people' => [1 => 'Sam']]]]);
        self::assertResponseRedirects($link[0], 303);
        self::assertSame(1, $this->peopleNamed('Sam'));

        // Another round given back together with the team, whose round began meanwhile: both are said
        $captain = $this->idOf('Robin Reed');
        $this->post($link[0], $this->browser->request('GET', $link[0]), ['action' => 'rounds', 'rounds' => [self::FIRST, self::TEAMS], 'had' => [self::TEAMS]]);
        self::assertResponseRedirects($link[0], 303);
        $kim = $this->idOf('Kim');
        $this->takePlace('Kim', self::MATE);
        $form = $this->browser->request('GET', $link[0]);
        $this->database()->executeStatement('UPDATE competition_round SET starts_at = ? WHERE id = ?', [self::getContainer()->get(ClockInterface::class)->now()->modify('-1 hour')->format('Y-m-d H:i:s'), self::TEAMS]);
        $this->dispatch(null);
        $this->post($link[0], $form, ['action' => 'rounds', 'rounds' => [], 'had' => [self::FIRST, self::TEAMS], 'team_end' => [self::TEAMS => $kim]]);
        self::assertResponseRedirects($link[0], 303);
        self::assertStringContainsString('Your other changes are saved. Your pair or team stayed as it was', $this->browser->followRedirect()->text());
        self::assertSame([self::TEAMS], $this->database()->fetchFirstColumn('SELECT round_id FROM competition_participant_round WHERE participant_id = ?', [$captain]));
    }

    /** The captain answers for somebody until they take their place - from then on the answers are theirs */
    public function testAnswersForSomebodyEndWithTheirPlaceTaken(): void
    {
        $question = Uuid::uuid7();
        $this->dispatch(new AddRegistrationQuestion(self::EVENT, $question, RegistrationQuestionKind::ShortText, new RegistrationQuestionDraft(label: 'T-shirt size')));
        $this->register(['Kim']);
        $kim = $this->idOf('Kim');
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $this->window('answer', $this->open('answer', $kim), ['own' => [$question->toString() => ['text' => 'Medium']]], $kim);
        self::assertStringContainsString('Saved.', $this->stream());

        $this->takePlace('Kim', self::MATE);
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $window = $this->browser->request('GET', self::TEAM_PAGE . '?do=answer&person=' . $kim, server: self::WINDOW);
        self::assertStringNotContainsString('Medium', $window->html());
        self::assertStringNotContainsString('Medium', $this->browser->request('GET', self::PAGE)->html());
        TestingLogin::asPlayer($this->browser, self::MATE);
        self::assertStringContainsString('Medium', $this->browser->request('GET', self::PAGE)->html());
    }

    private function settings(bool $isWhole = true, null|string $payment = null): void
    {
        $this->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: $payment,
            roundChoice: new RoundChoiceSettings(true, places: [new RoundPlaces(self::TEAMS, null, false, wholeTeams: $isWhole)]),
            withoutAccount: true,
        ));
    }

    /**
     * @param list<string|TeammateToRegister> $people
     */
    private function register(array $people): void
    {
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, self::CAPTAIN, [self::TEAMS], teams: [self::TEAMS => new TeamToRegister(null, $people)]));
    }

    /** What the worker finds: the places themselves put it there */
    private function work(): void
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);
        $queued = array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $queue->getSent()), static fn (object $message): bool => $message instanceof RegistrationPlacesChanged);
        $queue->reset();

        foreach ($queued as $message) {
            $this->dispatch(new Envelope($message, [new ReceivedStamp('async')]));
        }
    }

    private function takePlace(string $name, string $playerId): void
    {
        TestingLogin::asPlayer($this->browser, $playerId);
        $this->browser->submit($this->browser->request('GET', '/en/claim/' . $this->tokenOf($name))->filter('[data-claim-confirm]')->form());
        self::assertResponseStatusCodeSame(303);
        $this->dispatch(null);
    }

    private function open(string $step, null|string $person = null): Crawler
    {
        $this->dispatch(null);
        $window = $this->browser->request('GET', self::TEAM_PAGE . '?do=' . $step . ($person !== null ? '&person=' . $person : ''), server: self::WINDOW);
        self::assertResponseIsSuccessful();

        return $window;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function window(string $step, Crawler $form, array $fields, null|string $person = null): void
    {
        $this->dispatch(null);
        $this->browser->request('POST', self::TEAM_PAGE . '?do=' . $step . ($person !== null ? '&person=' . $person : ''), $fields + ['_token' => $form->filter('input[name="_token"]')->attr('value')], server: self::WINDOW);
    }

    private function stream(): string
    {
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');

        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(string $url, Crawler $form, array $fields): Crawler
    {
        return $this->browser->request('POST', $url, $fields + ['_token' => $form->filter('input[name="_token"]')->first()->attr('value')]);
    }

    private function rowOf(string $playerId): string
    {
        return $this->string('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ? AND deleted_at IS NULL', self::EVENT, $playerId);
    }

    private function idOf(string $name): string
    {
        return $this->string('SELECT id FROM competition_participant WHERE competition_id = ? AND name = ? AND deleted_at IS NULL', self::EVENT, $name);
    }

    private function tokenOf(string $name): string
    {
        return $this->string('SELECT claim_token FROM competition_participant WHERE competition_id = ? AND name = ? AND deleted_at IS NULL', self::EVENT, $name);
    }

    private function string(string $sql, string ...$parameters): string
    {
        $value = $this->database()->fetchOne($sql, array_values($parameters));
        self::assertIsString($value);

        return $value;
    }

    private function peopleNamed(string $name): mixed
    {
        return $this->database()->fetchOne('SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND name = ? AND deleted_at IS NULL', [self::EVENT, $name]);
    }

    /** From what the database holds now, not from what an entity remembers */
    private function dispatch(null|object $message): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        if ($message !== null) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
            $entityManager->clear();
        }
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
