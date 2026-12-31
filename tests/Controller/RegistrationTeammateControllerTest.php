<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\AskForTeammate;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Add" on a free place of a pair or team, on "Your registration" and behind the personal link
 * (docs/features/competitions-management/registration.md "Own questions"). The rules are AskForTeammateTest's.
 */
final class RegistrationTeammateControllerTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string TEAMS = '018d0005-0000-0000-0000-0000000000c2';
    private const string TEAM = '018d0005-0000-0000-0000-0000000000c3';
    private const string PAGE = '/en/my-registration/' . self::EVENT;
    private const string ADD = self::PAGE . '/teammate/' . self::TEAMS;
    private const string GUEST = '/en/register-without-account/' . self::EVENT;
    private const string PLACES = '#team-places-' . self::TEAMS;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database()->executeStatement("UPDATE competition SET date_from = '2026-12-13', date_to = NULL WHERE id = ?", [self::EVENT]);
        $this->database()->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, category, team_size) SELECT ?, competition_id, 'Teams', 60, starts_at + INTERVAL '1 day', 'team', 3 FROM competition_round WHERE id = ?",
            [self::TEAMS, CompetitionRoundFixture::ROUND_CZECH_FINAL],
        );
        $this->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
            roundChoice: new RoundChoiceSettings(true, places: []),
            withoutAccount: true,
        ));
        $this->dispatch(new AddRegistrationQuestion(self::EVENT, Uuid::uuid7(), RegistrationQuestionKind::PairOrTeam, new RegistrationQuestionDraft(asksTeamName: true, asksPeople: true, roundIds: [self::TEAMS])));
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_WITH_FAVORITES, [self::TEAMS]));
        $this->database()->insert('competition_team', ['id' => self::TEAM, 'round_id' => self::TEAMS, 'name' => 'Edge Pieces']);
    }

    public function testAskedForInThePlainPageAndTakenBack(): void
    {
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_ADMIN, [self::TEAMS]));
        $this->together();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $page = $this->browser->request('GET', self::PAGE);
        $form = $this->browser->click($page->filter(self::PLACES . ' [data-add-teammate]')->link());
        self::assertSelectorTextSame('h1', 'Add a teammate');
        self::assertSelectorTextContains('#teammate-help', 'The organisers decide.');

        // Nothing written: said at the field
        $form = $this->browser->submit($form->filter('[data-teammate-form]')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('#teammate-error', 'Write a name.');
        self::assertSelectorExists('form[data-controller="refused-field"] .field #teammate-error', 'Goes with the first letter of a name');

        $this->post(self::ADD, $form->filter('[data-teammate-form]'), ['teammate' => ['people' => [1 => 'Alex <b>Rowe</b>']]]);
        self::assertResponseRedirects(self::PAGE, 303);
        $page = $this->browser->followRedirect();
        self::assertSame(['mine'], $page->filter(self::PLACES . ' [data-free-place]')->extract(['data-free-place']));
        self::assertSelectorTextContains(self::PLACES . ' [data-free-place]', 'Alex <b>Rowe</b> waits for the organisers');
        self::assertSelectorNotExists('[data-add-teammate]');

        // The other one reads that somebody is asked for: neither whom nor by whom
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertSelectorTextSame(self::PLACES . ' [data-free-place="asked"]', 'Somebody is asked for this place. The organisers decide.');
        self::assertStringNotContainsString('Rowe', $page->html());
        self::assertSelectorNotExists('[name="take_back"]');

        // The organisers find it where they come in, and it leads to the round
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $manage = $this->browser->request('GET', '/en/manage-event/' . self::EVENT);
        self::assertSelectorTextSame('[data-waits-for-you]', "1\u{a0}teammate asked for");
        self::assertStringContainsString('tab=' . self::TEAMS, (string) $manage->filter('.mng-row:has([data-waits-for-you]) a')->attr('href'));

        $page = $this->browser->request('GET', self::PAGE);
        $this->browser->submit($page->filter('[name="take_back"]')->form());
        self::assertResponseRedirects(self::PAGE, 303);
        $this->browser->followRedirect();
        self::assertSelectorExists(self::PLACES . ' [data-free-place="free"] [data-add-teammate]');
        $this->browser->request('GET', '/en/manage-event/' . self::EVENT);
        self::assertSelectorNotExists('[data-waits-for-you]');
    }

    public function testInTheWindowTheAnswersOnThePageBehindItStay(): void
    {
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_ADMIN, [self::TEAMS]));
        $this->together();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $window = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html'];

        $form = $this->browser->request('GET', self::ADD, server: $window);
        self::assertSame(self::ADD, $form->filter('turbo-frame#modal-frame form')->attr('action'));
        $this->browser->request('POST', self::ADD, ['teammate' => ['people' => [1 => 'Alex Rowe']], '_token' => $form->filter('[name="_token"]')->attr('value')], server: $window);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        $stream = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('target="team-places-' . self::TEAMS . '"', $stream);
        self::assertStringContainsString('Alex Rowe', $stream);

        // An old form, a page from before
        $this->browser->request('POST', self::ADD, ['teammate' => ['people' => [1 => 'Kim']], '_token' => 'old'], server: $window);
        self::assertResponseStatusCodeSame(422);
        $this->database()->executeStatement('UPDATE competition_participant_round SET team_id = NULL');
        $this->browser->request('GET', self::ADD, server: $window);
        self::assertSelectorExists('turbo-frame#modal-frame a[href="' . self::PAGE . '"]');
    }

    /**
     * The one free place is asked for by somebody else. Whoever tries the right name learns nothing: the same status and the same words as
     * for any other - with an account and by the personal link.
     */
    public function testARefusalNeverTellsWhomTheOtherOneAskedFor(): void
    {
        $guest = $this->guest();
        $this->together();
        $this->dispatch(new AskForTeammate(self::EVENT, PlayerFixture::PLAYER_WITH_FAVORITES, null, self::TEAMS, 'Alex Rowe', null));
        self::assertSame([[422], ['Somebody is asked for every free place already.']], $this->tries($guest . '/teammate/' . self::TEAMS));

        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_ADMIN, [self::TEAMS]));
        $this->database()->executeStatement('UPDATE competition_participant_round SET team_id = NULL WHERE participant_id IN (SELECT participant_id FROM guest_registration)');
        $this->database()->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE participant_id IN (SELECT id FROM competition_participant WHERE player_id = ?) AND round_id = ?', [self::TEAM, PlayerFixture::PLAYER_ADMIN, self::TEAMS]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertSame([[422], ['Somebody is asked for every free place already.']], $this->tries(self::ADD));

        // Nor whom the organisers did not add: the place is free again, for the same name as for another
        $this->database()->executeStatement('UPDATE competition_team_wish SET declined_at = asked_at');
        $this->browser->request('GET', self::PAGE);
        self::assertSelectorNotExists('[data-teammate-declined]');
        $this->post(self::ADD, $this->browser->request('GET', self::ADD), ['teammate' => ['people' => [1 => 'Alex Rowe']]]);
        self::assertResponseRedirects(self::PAGE, 303);
    }

    /**
     * With places left, by the page and by the personal link: a name that belongs to an account, a private one, one that blocked whoever
     * asks and nobody's get the same answer and the same page - written once, and once more.
     */
    public function testATypedNameNeverTellsWhoHasAnAccount(): void
    {
        $guest = $this->guest();
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_ADMIN, [self::TEAMS]));
        $this->together();
        $this->database()->executeStatement('UPDATE competition_round SET team_size = 6 WHERE id = ?', [self::TEAMS]);
        $this->database()->executeStatement("UPDATE player SET name = 'Jane Private' WHERE id = ?", [PlayerFixture::PLAYER_PRIVATE]);
        $this->database()->insert('user_block', ['id' => Uuid::uuid7()->toString(), 'blocker_id' => PlayerFixture::PLAYER_WITH_STRIPE, 'blocked_id' => PlayerFixture::PLAYER_ADMIN, 'blocked_at' => TestClock::sqlParameter(), 'source' => 'self']);
        $names = [PlayerFixture::PLAYER_REGULAR_NAME, 'Jane Private', PlayerFixture::PLAYER_WITH_STRIPE_NAME, 'Nobody Atall'];

        foreach ([[$guest, $guest . '/teammate/' . self::TEAMS], [self::PAGE, self::ADD]] as [$page, $add]) {
            $page === self::PAGE && TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
            $seen = [];

            foreach ($names as $name) {
                $this->database()->executeStatement('DELETE FROM competition_team_wish');

                foreach ([$name, mb_strtoupper($name)] as $written) {
                    $this->dispatch(null);
                    $this->post($add, $this->browser->request('GET', $add), ['teammate' => ['people' => [1 => $written]]]);
                    self::assertResponseRedirects($page, 303);
                    $places = $this->browser->followRedirect()->filter(self::PLACES)->outerHtml();
                    self::assertStringContainsString($name, $places, 'Canary');
                    $wish = $this->database()->fetchOne('SELECT string_agg(id::text, \' \') FROM competition_team_wish');
                    self::assertIsString($wish);
                    $seen[$name][] = preg_replace('/(name="_token" value=)"[^"]*"/', '$1', str_replace([$name, $wish], ['NAME', 'WISH'], $places));
                }
            }

            self::assertSame(array_fill_keys($names, $seen['Nobody Atall']), $seen, $page === self::PAGE ? 'page' : 'personal link');
            self::assertSame($seen['Nobody Atall'][0], $seen['Nobody Atall'][1], 'Written once more it is the same wish');
        }
    }

    /**
     * @return array{list<int>, list<string>} every status and every message there was, over the right name and wrong ones
     */
    private function tries(string $url): array
    {
        // The window opens while the place is free, the other one was faster
        $this->database()->executeStatement('UPDATE competition_round SET team_size = 4 WHERE id = ?', [self::TEAMS]);
        $form = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->database()->executeStatement('UPDATE competition_round SET team_size = 3 WHERE id = ?', [self::TEAMS]);
        [$statuses, $messages, $pages] = [[], [], []];

        foreach (['Alex Rowe', 'alex rowe', 'Alex Rowes', 'Kim Novak'] as $name) {
            $this->dispatch(null);
            $answer = $this->post($url, $form, ['teammate' => ['people' => [1 => $name]]]);
            $statuses[] = $this->browser->getResponse()->getStatusCode();
            $messages[] = $answer->filter('#teammate-error')->text();
            $pages[] = str_replace($name, 'NAME', (string) preg_replace('/name="_token" value="[^"]*"/', '', $answer->filter('[data-teammate-form]')->outerHtml()));
        }

        self::assertCount(1, array_unique($pages));

        return [array_values(array_unique($statuses)), array_values(array_unique($messages))];
    }

    /** Everybody in the round is one team */
    private function together(): void
    {
        $this->database()->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE round_id = ?', [self::TEAM, self::TEAMS]);
    }

    /** @return string the address of the personal link */
    private function guest(): string
    {
        self::getContainer()->get('limiter.guest_registration_email')->create('teammate@example.com')->reset();
        $this->post(self::GUEST, $this->browser->request('GET', self::GUEST)->filter('[data-guest-registration-form]'), ['name' => 'Robin Reed', 'email' => 'teammate@example.com', 'country' => '', 'rounds' => [self::TEAMS], 'cf-turnstile-response' => TurnstileHttpMock::PASSING_GUEST_TOKEN]);
        $mails = self::getMailerMessages();
        $mail = end($mails);
        self::assertInstanceOf(TemplatedEmail::class, $mail);
        self::assertSame(1, preg_match('~/en/registration/\w+~', (string) $mail->getHtmlBody(), $link));
        $this->browser->submit($this->browser->request('GET', $link[0])->filter('[data-guest-confirm]')->form());
        self::assertResponseRedirects($link[0], 303);

        return $link[0];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(string $url, Crawler $form, array $fields): Crawler
    {
        return $this->browser->request('POST', $url, $fields + ['_token' => $form->filter('input[name="_token"]')->first()->attr('value')]);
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
