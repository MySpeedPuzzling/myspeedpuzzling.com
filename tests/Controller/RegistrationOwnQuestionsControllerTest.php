<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Query\GetEventsViewerData;
use SpeedPuzzling\Web\Query\GetEventAttendance;
use SpeedPuzzling\Web\Message\JoinCompetition;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\TestWith;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Services\OrganisersContactUrl;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft as Draft;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind as Kind;
use SpeedPuzzling\Web\Value\RegistrationQuestionOptionDraft;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The organiser's own questions on the pages (docs/features/competitions-management/registration.md "Own questions"): each way to
 * register asks them, a refused form keeps every answer, and "Your registration" changes them until the last day. The rules
 * themselves are RegistrationOwnQuestionsTest's.
 */
final class RegistrationOwnQuestionsControllerTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string ROUND = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string PAIRS = '018d0005-0000-0000-0000-0000000000c2';
    private const string EVENT_PAGE = '/en/events/czech-nationals-2024';
    private const string JOIN = '/en/join-event/' . self::EVENT;
    private const string CHOOSE = '/en/choose-rounds/' . self::EVENT;
    private const string GUEST = '/en/register-without-account/' . self::EVENT;
    private const string ANSWERS = '/en/my-registration/' . self::EVENT;
    private const string ANSWERS_FORM = '.rr-page form[data-saves-part]';
    private const string CONFIRM = '[data-registration-confirm] form';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database()->executeStatement("UPDATE competition SET date_from = '2026-12-13', date_to = NULL WHERE id = ?", [self::EVENT]);
    }

    public function testWithoutQuestionsNoPageAsksAnything(): void
    {
        $this->settings();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->submit($this->browser->request('GET', self::JOIN)->filter(self::CONFIRM)->form());
        self::assertResponseRedirects();

        foreach ([self::JOIN, self::EVENT_PAGE] as $page) {
            $this->browser->request('GET', $page);
            self::assertSelectorNotExists('[data-registration-question], [name^="own"]');
        }

        $crawler = $this->browser->request('GET', self::ANSWERS);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Your registration');
        self::assertSelectorTextContains('[data-my-registration-status]', 'spot');
        self::assertCount(0, $crawler->filter(self::ANSWERS_FORM . ', .own-answers'));

        // An event that manages no registration has no such page
        $this->database()->executeStatement('UPDATE competition SET registration_managed = false WHERE id = ?', [self::EVENT]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertResponseRedirects(self::EVENT_PAGE);
    }

    /**
     * The card, "Your events" and the e-mail lead to the page at every event - but an online one that asks nothing stays as it
     * is until the events of February 2027 are over (RegistrationPageIsLinked). An edition is online by its series
     */
    #[TestWith([false, null, false, true], 'in person')]
    #[TestWith([false, null, true, true], 'in person, with questions')]
    #[TestWith([true, null, false, false], 'online')]
    #[TestWith([true, null, true, true], 'online, with questions')]
    #[TestWith([false, true, false, false], 'an edition of an online series')]
    #[TestWith([true, false, false, true], 'an edition of a series in person')]
    public function testWhereTheCardYourEventsAndTheMailLeadToThePage(bool $isOnline, null|bool $isSeriesOnline, bool $asks, bool $isLinked): void
    {
        $this->settings();
        $this->database()->executeStatement('UPDATE competition SET is_online = ? WHERE id = ?', [$isOnline, self::EVENT], [ParameterType::BOOLEAN]);

        if ($isSeriesOnline !== null) {
            $this->database()->executeStatement('UPDATE competition SET series_id = ? WHERE id = ?', [CompetitionSeriesFixture::SERIES_OFFLINE, self::EVENT]);
            $this->database()->executeStatement('UPDATE competition_series SET is_online = ? WHERE id = ?', [$isSeriesOnline, CompetitionSeriesFixture::SERIES_OFFLINE], [ParameterType::BOOLEAN]);
        }

        if ($asks) {
            $this->ask(Kind::ShortText, new Draft('Where from?'));
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN));
        self::assertSame($isLinked, str_contains($this->newestMail(), self::ANSWERS), 'the e-mail');
        $event = self::getContainer()->get(GetCompetitionEvents::class)->byId(self::EVENT);
        self::assertSame($isLinked, self::getContainer()->get(GetEventAttendance::class)->forEvent($event, PlayerFixture::PLAYER_ADMIN, true)->registration?->hasPageOfItsOwn(), 'the card');
        self::assertSame($isLinked, self::getContainer()->get(GetEventsViewerData::class)->forPlayer(PlayerFixture::PLAYER_ADMIN)->hasRegistrationPage(self::EVENT), '"Your events"');
    }

    /**
     * What the card offers until the event begins, whom they play with, and afterwards only to read
     */
    public function testThePageOffersWhatTheCardOffersUntilTheEventBegins(): void
    {
        $this->settings();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_ADMIN));
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_REGULAR));
        $team = '018d0005-0000-0000-0000-0000000000d1';
        $this->database()->executeStatement("INSERT INTO competition_team (id, round_id, name) VALUES (?, ?, 'Edge <Pieces>')", [$team, self::ROUND]);
        $this->database()->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) SELECT gen_random_uuid(), id, ?, ? FROM competition_participant WHERE competition_id = ? AND player_id IN (?, ?)', [self::ROUND, $team, self::EVENT, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR]);
        $mate = $this->text('SELECT name FROM competition_participant WHERE deleted_at IS NULL AND player_id = ? AND competition_id = \'' . self::EVENT . "'", PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorExists('#registration [data-my-registration="0"]');
        self::assertSelectorNotExists('[data-my-registration] .text-muted');
        $page = $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorTextContains('[data-my-team]', 'Edge <Pieces> · with ' . $mate);
        self::assertSelectorExists('[data-registration-leave="reserved"] [data-inline-confirm-target="cancel"]');
        self::assertSelectorTextContains('[data-registration-until]', 'You can change this until ');

        // Today is its day: open until its first round begins
        $this->database()->executeStatement("UPDATE competition SET date_from = '2026-10-14' WHERE id = ?", [self::EVENT]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorExists('[data-registration-leave]');
        $this->database()->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 09:00:00' WHERE id = ?", [self::ROUND]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-my-registration-status]', 'spot');
        self::assertSelectorNotExists('.rr-page form, .rr-page button');

        // From a page opened before: the round that began stays theirs, and the registration with it
        $this->browser->submit($page->filter('[data-registration-leave] form')->form());
        self::assertResponseRedirects(self::EVENT_PAGE);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorExists('[data-my-team]');

        $this->database()->executeStatement("UPDATE competition SET date_from = '2026-10-15' WHERE id = ?", [self::EVENT]);
        $this->database()->executeStatement("UPDATE competition_round SET starts_at = '2026-10-15 09:00:00' WHERE id = ?", [self::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->browser->submit($page->filter('[data-registration-leave] form')->form());
        self::assertResponseRedirects(self::EVENT_PAGE);
        $this->browser->request('GET', self::ANSWERS);
        self::assertResponseRedirects(self::EVENT_PAGE . '#registration');
    }

    /**
     * Where people choose their rounds: one that began cannot be given back, one the organiser put into a pair is theirs to
     * change, and a closed registration still lets them give back the rest - each says so
     */
    public function testWhatIsClosedSaysSoRoundByRound(): void
    {
        $this->settings(byRound: true);
        $this->database()->executeStatement("UPDATE competition SET date_to = '2026-12-14' WHERE id = ?", [self::EVENT]);
        $this->database()->executeStatement("UPDATE competition_round SET starts_at = '2026-12-13 09:00:00' WHERE id = ?", [self::ROUND]);
        $this->database()->executeStatement("UPDATE competition_round SET starts_at = '2026-12-14 09:00:00' WHERE id = ?", [self::PAIRS]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_ADMIN, [self::ROUND, self::PAIRS]));

        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorExists('[data-registration-action]');
        self::assertSelectorExists('[data-registration-leave]');
        self::assertSelectorTextSame('[data-registration-until]', 'You can change each round until it begins.');

        $team = '018d0005-0000-0000-0000-0000000000d2';
        $this->database()->executeStatement('INSERT INTO competition_team (id, round_id) VALUES (?, ?)', [$team, self::PAIRS]);
        $this->database()->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE round_id = ?', [$team, self::PAIRS]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorTextContains('[data-registration-leave] [data-leave-includes]', 'That includes your pair or team: Pairs.');
        $this->database()->executeStatement('UPDATE competition_participant_round SET team_id = NULL WHERE round_id = ?', [self::PAIRS]);

        $this->database()->executeStatement("UPDATE competition SET registration_closes_at = '2026-10-13 12:00:00' WHERE id = ?", [self::EVENT]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorTextContains('[data-registration-until]', 'Registration is closed. You can still give back a spot');

        $this->database()->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 09:00:00' WHERE id = ?", [self::ROUND]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorTextContains('[data-registration-until]', 'You can change this until ');
        self::assertSelectorTextContains('[data-registration-until]', 'A round that has started can no longer be changed. To cancel, write to the organisers.');
        self::assertSelectorTextContains('[data-earlier-rounds]', 'You had a spot');
        self::assertSelectorExists('[data-registration-action]', 'The other one can still be given back');
        self::assertSelectorNotExists('[data-registration-leave]');

        $this->database()->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE round_id = ?', [$team, self::PAIRS]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorTextContains('[data-only-organisers]', 'Only the organisers can change this round.');
        self::assertSelectorNotExists('[data-registration-action]');

        $this->database()->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 10:00:00' WHERE id = ?", [self::PAIRS]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorTextSame('[data-registration-until]', 'Your registration can no longer be changed here.');
        self::assertSelectorNotExists('.rr-page form, .rr-page .btn');
    }

    /**
     * The card was open when the first round began: the yes gives back what is ahead, the round that began stays - and is said
     */
    public function testAnOpenPageGivesBackOnlyWhatIsStillAhead(): void
    {
        $this->settings(byRound: true);
        $this->database()->executeStatement("UPDATE competition SET date_to = '2026-12-14' WHERE id = ?", [self::EVENT]);
        $this->database()->executeStatement("UPDATE competition_round SET starts_at = '2026-12-13 09:00:00' WHERE id = ?", [self::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChooseRegistrationRounds(self::EVENT, PlayerFixture::PLAYER_ADMIN, [self::ROUND, self::PAIRS]));
        $yes = $this->browser->request('GET', self::EVENT_PAGE)->filter('[data-registration-leave="reserved"] form')->form();

        $this->database()->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 09:00:00' WHERE id = ?", [self::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->browser->submit($yes);
        self::assertResponseRedirects(self::EVENT_PAGE);
        $page = $this->browser->followRedirect();
        self::assertStringContainsString('A round that has begun stays yours. The rounds still ahead are given back.', $page->html());
        self::assertSame([self::ROUND], $this->database()->fetchFirstColumn('SELECT round_id FROM competition_participant_round cpr JOIN competition_participant cp ON cp.id = cpr.participant_id WHERE cp.player_id = ? AND cp.competition_id = ? AND cp.deleted_at IS NULL', [PlayerFixture::PLAYER_ADMIN, self::EVENT]));
        self::assertSelectorNotExists('[data-registration-leave]', 'Nothing is left to give back');
    }

    public function testJoiningWithAnAccountAsksAndARefusedFormKeepsEveryAnswer(): void
    {
        $this->settings();
        $size = $this->ask(Kind::OneOfList, new Draft('Shirt size', isRequired: true, options: self::options('S', 'M')));
        $days = $this->ask(Kind::SeveralOfList, new Draft('Which days?', options: self::options('Friday', 'Saturday')));
        $dinner = $this->ask(Kind::YesNo, new Draft('Dinner?'));
        $people = $this->ask(Kind::People, new Draft('Who comes along?', maxPeople: 5));
        $age = $this->ask(Kind::Number, new Draft('How many chairs?'));
        [$small] = $this->optionIds($size);
        [$friday, $saturday] = $this->optionIds($days);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $this->browser->request('GET', self::JOIN);
        self::assertResponseIsSuccessful();
        self::assertCount(5, $crawler->filter('[data-registration-question]'));
        self::assertSelectorExists('[data-registration-question="one_of_list"] legend.required');
        self::assertSame(['Shirt size', 'Which days?', 'Dinner?', 'Who comes along?', 'How many chairs?'], $crawler->filter('[data-own-questions-privacy] li')->each(static fn (Crawler $question): string => $question->text()));
        self::assertStringContainsString('The people you name are shown to the organisers.', $crawler->filter('[data-own-questions-privacy]')->text());
        self::assertSame(['1', '2', '3', '4', '5'], $crawler->filter("#own-$people [data-named-puzzlers-target=\"line\"]")->each(static fn (Crawler $line): string => (string) preg_replace('/^.*\[(\d+)]$/', '$1', (string) $line->attr('name'))));

        // Everything to correct at once, each with whose it is and a link to it
        $typed = [$size => ['asked' => '1'], $days => ['asked' => '1', 'options' => [$friday, $saturday]], $dinner => ['asked' => '1', 'text' => 'yes'], $people => ['asked' => '1', 'people' => ['Kim <b>', '', 'Sam Sample']], $age => ['asked' => '1', 'text' => 'two']];
        $crawler = $this->post(self::JOIN, $crawler->filter(self::CONFIRM), ['self_join' => '1', 'own' => $typed]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(
            ["#own-$size" => 'Shirt size: Please answer this question, or tick “I don\'t know yet”.', "#own-$age" => 'How many chairs? Please write a whole number.'],
            array_column($crawler->filter('[data-registration-mistakes="2"] a')->each(static fn (Crawler $link): array => [(string) $link->attr('href'), $link->text()]), 1, 0),
        );
        self::assertCount(2, $crawler->filter("#own-$size, #own-{$age}[aria-invalid=\"true\"]"));
        $this->assertTyped($crawler, [$friday, $saturday, 'yes'], ['Kim <b>', 'Sam Sample'], $people);
        self::assertSame(0, $this->rows('competition_participant'));

        // The page was open while they were signed out and in again: one more tap sends the same
        $typed[$size] += ['options' => [$small]];
        $typed[$age]['text'] = '2';
        $crawler = $this->post(self::JOIN, $crawler->filter(self::CONFIRM), ['self_join' => '1', 'own' => $typed, '_token' => 'of the session before']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-registration-refusal]', 'expired');
        $this->assertTyped($crawler, [$small, $friday, $saturday, 'yes'], ['Kim <b>', 'Sam Sample'], $people);
        $this->browser->submit($crawler->filter(self::CONFIRM)->form());
        self::assertResponseRedirects();
        self::assertSame(5, $this->rows('competition_registration_answer'));
        self::assertSame(['Kim <b>', 'Sam Sample'], $this->database()->fetchFirstColumn('SELECT name FROM competition_registration_named_puzzler ORDER BY position'));

        // The e-mail leads to the answers and holds none
        self::assertStringContainsString(self::ANSWERS, $this->newestMail());
        self::assertStringNotContainsString('Sam Sample', $this->newestMail());
    }

    public function testYourAnswersAreChangedUntilTheLastDay(): void
    {
        $this->settings();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->submit($this->browser->request('GET', self::JOIN)->filter(self::CONFIRM)->form());

        // Asked after they registered
        $size = $this->ask(Kind::OneOfList, new Draft('Shirt size', isRequired: true, options: self::options('S', 'M')));
        $days = $this->ask(Kind::SeveralOfList, new Draft('Which days?', options: self::options('Friday', 'Saturday')));
        $note = $this->ask(Kind::LongText, new Draft('Anything else?'));
        [$small, $medium] = $this->optionIds($size);
        [$friday] = $this->optionIds($days);
        $this->browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorTextContains('[data-my-registration="3"]', '3 still open');

        $crawler = $this->browser->request('GET', self::ANSWERS);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorNotExists('[data-own-answers="answered"]');
        $form = '[data-own-answers="open"]';
        self::assertCount(3, $crawler->filter($form . ' [data-registration-question]'));

        // Refused: nothing is written, what was typed stays. One that nobody touched stays open and holds nothing back
        $crawler = $this->post(self::ANSWERS, $crawler->filter(self::ANSWERS_FORM), ['own' => [$size => ['asked' => '1', 'options' => ['forged']], $note => ['asked' => '1', 'text' => 'Two lines']], 'had_own' => [$size => ['text' => ''], $note => ['text' => '']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame("[data-registration-mistakes=\"1\"] a[href=\"#own-$size\"]", 'Shirt size: Please choose from the list.');
        self::assertSelectorTextSame("#own-$note", 'Two lines');
        self::assertSame(0, $this->rows('competition_registration_answer'));

        // "I don't know yet" is an answer: it is kept, the page still counts it as open, and nothing asks for it again
        $this->post(self::ANSWERS, $crawler->filter(self::ANSWERS_FORM), ['own' => [$size => ['asked' => '1', 'unknown' => '1']], 'had_own' => [$size => ['text' => '']]]);
        self::assertResponseRedirects(self::ANSWERS, 303);
        self::assertSame(1, $this->rows('competition_registration_answer'));
        $this->browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorTextContains('[data-my-registration="3"]', '3 still open');
        $crawler = $this->browser->request('GET', self::ANSWERS);
        self::assertSame(["own[$size][unknown]"], $crawler->filter($form . ' input[type="checkbox"][checked]')->each(static fn (Crawler $tick): string => (string) $tick->attr('name')));
        self::assertCount(1, $crawler->filter('[name$="[unknown]"][type="checkbox"]'), 'What may be left empty needs none');

        // As the page made it, with what it showed them: an answer wins over the tick
        $this->browser->request('POST', self::ANSWERS, array_replace_recursive($crawler->filter(self::ANSWERS_FORM)->form()->getPhpValues(), [
            'own' => [$size => ['options' => [$small]], $days => ['options' => [$friday]], $note => ['text' => "One\r\nTwo"]],
        ]));
        self::assertResponseRedirects(self::ANSWERS, 303);
        self::assertSame(3, $this->rows('competition_registration_answer'));
        $this->browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorExists('[data-my-registration="0"]');
        self::assertSelectorNotExists('[data-my-registration] .text-muted');

        // The organiser corrects the size while the page is open. A browser sends line breaks its own way: saving what nobody
        // touched changes nothing. All marks off send nothing of their own and are an answer taken back
        $crawler = $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorNotExists('[data-own-answers="open"]');
        $this->database()->executeStatement('UPDATE competition_registration_answer SET option_ids = ? WHERE question_id = ?', [json_encode([$medium]), $size]);
        $this->database()->executeStatement("UPDATE competition_registration_answer SET text = 'One Two' WHERE question_id = ?", [$note]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->post(self::ANSWERS, $crawler->filter(self::ANSWERS_FORM), [
            'own' => [$size => ['asked' => '1', 'options' => [$small]], $days => ['asked' => '1'], $note => ['asked' => '1', 'text' => "One\r\nTwo"]],
            'had_own' => [$size => ['text' => '', 'options' => [$small]], $days => ['text' => '', 'options' => [$friday]], $note => ['text' => "One\nTwo"]],
        ]);
        self::assertResponseRedirects();
        self::assertSame([$medium], json_decode($this->text('SELECT option_ids FROM competition_registration_answer WHERE question_id = ?', $size), true));
        self::assertSame('One Two', $this->text('SELECT text FROM competition_registration_answer WHERE question_id = ?', $note));
        self::assertSame(2, $this->rows('competition_registration_answer'));

        // After the organiser's last day: to read, and a form opened before it changes nothing
        $crawler = $this->browser->request('GET', self::ANSWERS);
        $this->database()->executeStatement("UPDATE competition SET registration_answers_until = '2026-10-13' WHERE id = ?", [self::EVENT]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $crawler = $this->post(self::ANSWERS, $crawler->filter(self::ANSWERS_FORM), ['own' => [$note => ['asked' => '1', 'text' => 'Late']], 'had_own' => [$note => ['text' => 'One Two']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-answers-refusal]', 'Nothing was changed');
        self::assertStringContainsString('The last day for changes was 13 October 2026.', $crawler->filter('.rr-page')->text());
        self::assertCount(0, $crawler->filter(self::ANSWERS_FORM));
        self::assertSelectorTextSame('[data-own-answer="one_of_list"] dd', 'M');
        self::assertSelectorTextSame('[data-own-answer="several_of_list"] dd', 'Not answered');
        self::assertSame('One Two', $this->text('SELECT text FROM competition_registration_answer WHERE question_id = ?', $note));

        // Three states, never two of them the same
        $this->database()->executeStatement("UPDATE competition_registration_answer SET option_ids = '[]' WHERE question_id = ?", [$size]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorTextSame('[data-own-answer="one_of_list"] dd', 'Not known yet');

        // Deleted sixty days after the event: nothing says that they did not answer
        $this->database()->executeStatement('DELETE FROM competition_registration_answer');
        $this->browser->request('GET', self::ANSWERS);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.own-answers');
        $this->browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorExists('[data-my-registration="0"]');

        // Cancelled in another window meanwhile: to the event, not to an error
        $this->database()->executeStatement('UPDATE competition SET registration_answers_until = NULL WHERE id = ?', [self::EVENT]);
        $crawler = $this->browser->request('GET', self::ANSWERS);
        $this->database()->executeStatement('UPDATE competition_participant SET deleted_at = registered_at WHERE competition_id = ?', [self::EVENT]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->browser->submit($crawler->filter(self::ANSWERS_FORM)->form());
        self::assertResponseRedirects(self::EVENT_PAGE . '#registration', 303);

        // Nobody else's: a player who is not registered is led to the event
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', self::ANSWERS);
        self::assertResponseRedirects(self::EVENT_PAGE . '#registration');
    }

    /**
     * Whoever did not know something yet comes back to it: from the e-mail and from "Your events", on the web and in both apps
     */
    public function testOneTapLeadsToWhatIsStillOpenAndAfterTheLastDayToTheOrganisers(): void
    {
        $this->settings();
        $partner = $this->ask(Kind::ShortText, new Draft('Who do you puzzle with?', help: 'A first name is enough.', isRequired: true));
        $food = $this->ask(Kind::ShortText, new Draft('Anything you cannot eat?'));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->post(self::JOIN, $this->browser->request('GET', self::JOIN)->filter(self::CONFIRM), ['self_join' => '1', 'own' => [$partner => ['asked' => '1', 'unknown' => '1']]]);
        self::assertResponseRedirects();
        self::assertSame(1, preg_match('~href="[^"]*(/en/my-registration/[^"]+)"~', $this->newestMail(), $mailed));
        $this->database()->executeStatement("UPDATE competition_participant SET registration_status = 'waitlisted' WHERE competition_id = ? AND player_id = ?", [self::EVENT, PlayerFixture::PLAYER_ADMIN]);

        foreach (['web' => NativeChromeTest::WEB, 'ios' => NativeChromeTest::ios('leave-guard'), 'android' => NativeChromeTest::android('leave-guard')] as $where => $userAgent) {
            $this->browser->setServerParameter('HTTP_USER_AGENT', $userAgent);
            $card = $this->browser->request('GET', '/en/events')->filter('.ev-your-event:has([data-your-registration])');
            self::assertCount(1, $card, $where);
            self::assertSame('On the waitlist', $card->filter('.ev-mark-waiting')->text(), $where);
            self::assertStringNotContainsString('·', $card->filter('.ev-your-meta')->text(), $where);

            foreach ([$mailed[1], (string) $card->filter('[data-your-registration]')->attr('href')] as $address) {
                $page = $this->browser->request('GET', $address);
                self::assertResponseIsSuccessful($where);
                self::assertCount(1, $page->filter("[data-own-answers=\"open\"] input[name=\"own[$partner][text]\"]"), $where);
                self::assertNotNull($page->filter("[name=\"own[$partner][unknown]\"]")->attr('checked'), $where);
                self::assertCount(1, $page->filter(self::ANSWERS_FORM . ' button[type="submit"]'), $where);
                self::assertStringContainsString('13 Dec', $page->filter('.page-head-facts')->text(), "$where: when it is");
                self::assertCount(1, $page->filter('[data-controller~="leave-question"] form [name^="own["][type="text"]')->first(), "$where: \"Add or change rounds\" asks before typed answers are lost");
                self::assertCount($where === 'web' ? 0 : 1, $page->filter('[data-controller~="leave-question"][data-controller~="native-leave-guard"]'), "$where: the Back of the app asks too");
            }
        }

        // The tick taken off and nothing written: said at the question, and what was typed elsewhere stays
        $page = $this->post($mailed[1], $this->browser->request('GET', $mailed[1])->filter(self::ANSWERS_FORM), ['own' => [$partner => ['asked' => '1', 'text' => ''], $food => ['asked' => '1', 'text' => 'No nuts']], 'had_own' => [$partner => ['unknown' => '1'], $food => ['text' => '']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $page->filter("[data-registration-mistakes=\"1\"] a[href=\"#own-$partner\"]"));
        self::assertInputValueSame("own[$food][text]", 'No nuts');
        self::assertSelectorTextSame("#own-$partner-help", 'A first name is enough.', 'The organiser\'s words stay beside the error');
        self::assertSame("own-$partner-error own-$partner-help", $page->filter("[name=\"own[$partner][text]\"]")->attr('aria-describedby'));
        self::assertSame(1, $this->rows('competition_registration_answer'), 'A refused form changes nothing');

        // The event's name is a link over the whole card: under it a tap on this one would open the event
        self::assertMatchesRegularExpression('~\n\.ev-your-partners \{[^}]*position: relative;\s+z-index: 1;~', (string) file_get_contents(__DIR__ . '/../../assets/styles/_events-page.scss'));

        // Nothing to press after the last day: whom to write to, at an event without any address its page here
        $this->database()->executeStatement("UPDATE competition SET registration_answers_until = '2026-10-13', link = NULL WHERE id = ?", [self::EVENT]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $page = $this->browser->request('GET', $mailed[1]);
        self::assertCount(0, $page->filter(self::ANSWERS_FORM));
        self::assertCount(1, $page->filter('.rr-page form'), 'The event is still ahead: only the way out of it is left');
        self::assertStringContainsString('To change something, write to the organisers.', $page->filter('.rr-page')->text());
        self::assertSame(self::EVENT_PAGE, $page->selectLink('write to the organisers')->attr('href'));

        $edition = self::getContainer()->get(GetCompetitionEvents::class)->byId(OrganizationFixture::EDITION_LANTERN_1);
        self::assertStringEndsWith('/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG, self::getContainer()->get(OrganisersContactUrl::class)->of($edition), 'An edition has the organisation of its series');
    }

    public function testChoosingRoundsAsksWhatComesWithThem(): void
    {
        $this->settings(byRound: true);
        $everybody = $this->ask(Kind::ShortText, new Draft('Where from?', isRequired: true));
        $pair = $this->ask(Kind::PairOrTeam, new Draft(asksTeamName: true, asksPeople: true, roundIds: [self::PAIRS]));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::CHOOSE);
        self::assertSelectorExists('[data-testid="own-questions"]');
        self::assertSelectorExists("#own-{$pair}[hidden][data-rounds=\"" . self::PAIRS . '"]');
        self::assertSelectorTextContains("#own-$pair legend", 'Your pair in “Pairs”');
        self::assertSelectorTextSame("#own-$pair .named-puzzlers-left", '', 'A pair is one other person');

        $form = '.rr-page form';
        $crawler = $this->post(self::CHOOSE, $crawler->filter($form), ['rounds' => [self::ROUND, self::PAIRS], 'own' => [$everybody => ['asked' => '1', 'text' => ''], $pair => ['asked' => '1', 'text' => 'Edge <Pieces>', 'people' => ['Kim']]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains("[data-registration-mistakes=\"1\"] a[href=\"#own-$everybody\"]", 'Where from?');
        self::assertCount(2, $crawler->filter('input[name="rounds[]"][checked]'));
        self::assertSelectorNotExists("#own-{$pair}[hidden]");
        self::assertInputValueSame("own[$pair][text]", 'Edge <Pieces>');
        self::assertInputValueSame("own[$pair][people][1]", 'Kim');

        // Without the round nobody is asked about it, whatever a form still sends
        $this->post(self::CHOOSE, $crawler->filter($form), ['rounds' => [self::ROUND], 'own' => [$everybody => ['asked' => '1', 'text' => 'Brno'], $pair => ['asked' => '1', 'text' => 'Left behind']]]);
        self::assertResponseRedirects();
        self::assertSame(1, $this->rows('competition_registration_answer'));

        // The pairs added later bring their question, and nothing that was asked before
        $crawler = $this->browser->request('GET', self::CHOOSE);
        self::assertCount(1, $crawler->filter('[data-registration-question]'));
        self::assertSelectorExists('[data-testid="own-questions"][hidden]');
        $this->post(self::CHOOSE, $crawler->filter($form), ['rounds' => [self::ROUND, self::PAIRS], 'own' => [$pair => ['asked' => '1', 'text' => '', 'people' => ['Kim']]]]);
        self::assertResponseRedirects();
        self::assertSame(2, $this->rows('competition_registration_answer'));

        $crawler = $this->browser->request('GET', self::ANSWERS);
        self::assertCount(2, $crawler->filter('[data-own-answers="answered"] [data-registration-question]'));
        self::assertInputValueSame("own[$pair][people][1]", 'Kim');
        $this->browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorExists('[data-my-registration="0"]');
    }

    public function testWithoutAnAccountTheAnswersComeWithTheConfirmationAndAreChangedByTheLink(): void
    {
        self::getContainer()->get('limiter.guest_registration_email')->create('own@example.com')->reset();
        $this->settings(byRound: true);
        $size = $this->ask(Kind::ShortText, new Draft('Where from?', isRequired: true, mayStayOpen: false));
        $pair = $this->ask(Kind::PairOrTeam, new Draft(asksPeople: true, roundIds: [self::PAIRS]));
        $crawler = $this->browser->request('GET', self::GUEST);
        $fields = ['name' => 'Robin Reed', 'email' => 'own@example.com', 'country' => '', 'rounds' => [self::ROUND], 'cf-turnstile-response' => TurnstileHttpMock::PASSING_GUEST_TOKEN];

        // Said on the form, never "Check your e-mail"
        $crawler = $this->post(self::GUEST, $crawler->filter('[data-guest-registration-form]'), $fields + ['own' => [$size => ['asked' => '1', 'text' => str_repeat('x', 5000)]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains("[data-registration-mistakes=\"1\"] a[href=\"#own-$size\"]", 'Where from? The answer is too long.');
        self::assertCount(0, self::getMailerMessages());

        $this->post(self::GUEST, $crawler->filter('[data-guest-registration-form]'), $fields + ['own' => [$size => ['asked' => '1', 'text' => 'Brno']]]);
        self::assertResponseRedirects(self::GUEST, 303);
        self::assertSame(1, preg_match('~/en/registration/\w+~', $this->newestMail(), $link));
        self::assertStringNotContainsString('Brno', $this->newestMail());

        // Back to the form before the confirmation, in this browser and by the link: it holds what was typed
        $this->browser->submit($this->browser->followRedirect()->filter('button[value="other"]')->form());
        self::assertResponseRedirects(self::GUEST, 303);
        $this->browser->followRedirect();
        self::assertInputValueSame("own[$size][text]", 'Brno');
        $crawler = $this->browser->request('GET', $link[0]);
        self::assertSelectorNotExists('[data-testid="guest-change-answers"]');
        $this->post($link[0], $crawler->filter('form:has([data-guest-confirm])'), ['action' => 'again']);
        self::assertResponseRedirects(self::GUEST, 303);
        $this->browser->followRedirect();
        self::assertInputValueSame("own[$size][text]", 'Brno');
        $crawler = $this->browser->request('GET', $link[0]);
        $this->browser->submit($crawler->filter('[data-guest-confirm]')->form());
        self::assertResponseRedirects($link[0], 303);
        self::assertSame('Brno', $this->text('SELECT text FROM competition_registration_answer WHERE question_id = ?', $size));

        // Changed by the link
        $answers = '[data-testid="guest-change-answers"]';
        $crawler = $this->browser->request('GET', $link[0]);
        self::assertSame(0, $this->idsThatStandTwice($crawler));

        // Every part has a Save of its own, and each loads the page anew: it asks before it loses what is typed in another
        self::assertSame(['Add or change rounds', 'Your answers', 'Change my name or country'], $crawler->filter('form[data-saves-part]')->each(static function (Crawler $form): string {
            self::assertCount(1, $guard = $form->closest('[data-controller~="leave-question"]') ?? new Crawler());
            $fold = trim((string) $form->closest('details')?->filter('.fold-title')->text());
            self::assertStringContainsString('Your changes in “' . $fold . '” would be lost.', $guard->html());

            return $fold;
        }));
        self::assertCount(0, $crawler->filter('form[data-saves-part] [name="action"][value="cancel"]'), 'Ending the registration has words of its own');
        $crawler = $this->browser->submit($crawler->filter($answers . ' form')->form(), ["own[$size][text]" => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists($answers . "[open] #own-{$size}[aria-invalid=\"true\"]");
        self::assertSelectorTextSame("[data-registration-mistakes=\"1\"] a[href=\"#own-$size\"]", 'Where from? Please answer this question.');
        $this->browser->submit($crawler->filter($answers . ' form')->form(), ["own[$size][text]" => 'Olomouc']);
        self::assertResponseRedirects($link[0], 303);
        self::assertSame('Olomouc', $this->text('SELECT text FROM competition_registration_answer WHERE question_id = ?', $size));

        // A round added by the link brings its question along
        $crawler = $this->browser->request('GET', $link[0]);
        $rounds = $crawler->filter('[data-controller="round-choice"]');
        self::assertCount(1, $rounds->filter('[data-registration-question]'));
        $crawler = $this->post($link[0], $rounds, ['action' => 'rounds', 'rounds' => [self::ROUND, self::PAIRS], 'own' => [$pair => ['asked' => '1', 'people' => ['Kim', 'Sam']]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists("[data-registration-mistakes=\"1\"] a[href=\"#own-$pair\"]");
        self::assertSame(1, $this->rows('competition_registration_answer'));
        $this->post($link[0], $crawler->filter('[data-controller="round-choice"]'), ['action' => 'rounds', 'rounds' => [self::ROUND, self::PAIRS], 'own' => [$pair => ['asked' => '1', 'people' => ['Kim']]]]);
        self::assertResponseRedirects($link[0], 303);
        self::assertSame(2, $this->rows('competition_registration_answer'));

        // Something still open is what the page opens with
        $crawler = $this->browser->request('GET', $link[0]);
        self::assertSelectorNotExists($answers . '[open]');
        $this->post($link[0], $crawler->filter($answers . ' form'), ['action' => 'answers', 'own' => [$pair => ['asked' => '1']], 'had_own' => [$pair => ['text' => '', 'people' => ['Kim']]]]);
        self::assertResponseRedirects($link[0], 303);
        $this->browser->request('GET', $link[0]);
        self::assertSelectorExists($answers . "[open] [data-own-answers=\"open\"] #own-$pair");
    }

    /**
     * Put together by the organisers: who is in it, what is still free, and the name - nothing is open any more
     */
    public function testSomebodyInATeamSeesItAndChangesItsName(): void
    {
        $this->settings(byRound: true);
        $this->database()->executeStatement("UPDATE competition_round SET category = 'team', team_size = 3 WHERE id = ?", [self::PAIRS]);
        $question = $this->ask(Kind::PairOrTeam, new Draft(asksTeamName: true, asksPeople: true, roundIds: [self::PAIRS]));

        foreach ([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR] as $player) {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChooseRegistrationRounds(self::EVENT, $player, [self::PAIRS]));
        }

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorExists("[data-own-answers=\"open\"] #own-$question [data-controller=\"named-puzzlers\"]");
        self::assertSelectorTextSame("#own-$question [data-name-seen-later]", 'Once the organisers put you together, everybody can see the name.');
        self::assertSelectorTextSame("#own-$question .named-puzzlers-left", 'You can name 2 more.');
        $team = Uuid::uuid7()->toString();
        $this->database()->insert('competition_team', ['id' => $team, 'round_id' => self::PAIRS, 'name' => 'Edge <Pieces>']);
        $this->database()->executeStatement('UPDATE competition_participant_round SET team_id = ? WHERE round_id = ?', [$team, self::PAIRS]);

        $crawler = $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorNotExists('[data-own-answers="open"], [data-controller="named-puzzlers"]');
        self::assertSame([PlayerFixture::PLAYER_REGULAR_NAME, 'Teammate 2: not known yet'], $crawler->filter("#own-$question .own-question-mates li")->each(static fn (Crawler $line): string => $line->text()));
        self::assertSelectorTextContains("#own-$question", 'To add somebody, write to the organisers.');
        self::assertSelectorTextNotContains("#own-$question", 'optional');
        $this->browser->submit($crawler->filter(self::ANSWERS_FORM)->form(), ["own[$question][text]" => 'Corner & Club']);
        self::assertResponseRedirects(self::ANSWERS, 303);
        self::assertSame('Corner & Club', $this->text('SELECT name FROM competition_team WHERE id = ?', $team));

        // Renamed by the other one meanwhile: said once, the second save is on purpose
        $crawler = $this->browser->request('GET', self::ANSWERS);
        $this->database()->executeStatement("UPDATE competition_team SET name = 'Theirs <b>' WHERE id = ?", [$team]);
        $crawler = $this->browser->submit($crawler->filter(self::ANSWERS_FORM)->form(), ["own[$question][text]" => 'Mine']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains("#own-$question-error", 'Somebody else changed the name to “Theirs <b>” in the meantime. Save again to use yours.');
        self::assertSelectorTextContains("[data-registration-mistakes=\"1\"] a[href=\"#own-$question\"]", 'to “Theirs <b>” in');
        self::assertInputValueSame("own[$question][text]", 'Mine');
        $this->browser->submit($crawler->filter(self::ANSWERS_FORM)->form());
        self::assertResponseRedirects(self::ANSWERS, 303);
        self::assertSame('Mine', $this->text('SELECT name FROM competition_team WHERE id = ?', $team));

        // Emptied meanwhile: there is no name to say
        $crawler = $this->browser->request('GET', self::ANSWERS);
        $this->database()->executeStatement("UPDATE competition_team SET name = '' WHERE id = ?", [$team]);
        $this->browser->submit($crawler->filter(self::ANSWERS_FORM)->form(), ["own[$question][text]" => 'Again']);
        self::assertSelectorTextContains("#own-$question-error", 'Somebody else changed this name in the meantime. Save again to use yours.');
        $this->database()->executeStatement("UPDATE competition_team SET name = 'Mine' WHERE id = ?", [$team]);

        // Next to a result the name is only there to read
        $this->database()->executeStatement('UPDATE competition_team SET result_seconds = 3600 WHERE id = ?', [$team]);
        $this->browser->request('GET', self::ANSWERS);
        self::assertSelectorNotExists("[name=\"own[$question][text]\"]");
        self::assertSelectorTextContains("#own-$question [data-team-name]", 'Mine');
        self::assertSelectorTextContains("#own-$question [data-team-name-closed]", 'The organisers can still correct it.');
    }

    /**
     * Naming somebody never tells anything about them: not that they blocked the person, not that they are private. The words stay,
     * the page after it is the same one.
     */
    public function testWhoeverIsNamedTheAnswerIsTheSame(): void
    {
        $this->settings();
        $people = $this->ask(Kind::People, new Draft('Who with?', maxPeople: 1));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->browser->submit($this->browser->request('GET', self::JOIN)->filter(self::CONFIRM)->form());
        $block = fn (string $by, string $whom): int|string => $this->database()->executeStatement("INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (?, ?, ?, " . TestClock::SQL_NOW . ", 'self')", [Uuid::uuid7()->toString(), $by, $whom]);
        $block(PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE);
        $block(PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_WITH_FAVORITES);
        $pages = [];

        foreach (
            [
            'they may be found' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_REGULAR_NAME, true],
            'they blocked the person' => [PlayerFixture::PLAYER_ADMIN, 'Admin User', false],
            'the person blocked them' => [PlayerFixture::PLAYER_WITH_FAVORITES, 'Michael Johnson', false],
            'private, by a name nobody is shown' => [PlayerFixture::PLAYER_PRIVATE, 'Jane Smith', false],
            'private, by their code' => [PlayerFixture::PLAYER_PRIVATE, '#PLAYER2', true],
            'nobody' => [Uuid::uuid7()->toString(), 'Nobody', false],
            'no id at all' => ["' OR true --", 'Forged', false],
            ] as $case => [$playerId, $name, $isKept]
        ) {
            $form = $this->browser->request('GET', self::ANSWERS)->filter(self::ANSWERS_FORM);
            $this->post(self::ANSWERS, $form, ['own' => [$people => ['asked' => '1', 'people' => [3 => $name], 'players' => [3 => $playerId]]], 'had_own' => [$people => ['text' => '']]]);
            self::assertResponseRedirects(self::ANSWERS, 303, $case);
            self::assertSame($name, $this->text('SELECT named.name FROM competition_registration_named_puzzler named INNER JOIN competition_registration_answer answer ON answer.id = named.answer_id WHERE answer.question_id = ?', $people), $case);
            self::assertSame($isKept ? 1 : 0, $this->database()->fetchOne('SELECT COUNT(player_id) FROM competition_registration_named_puzzler'), $case);

            $page = $this->browser->request('GET', self::ANSWERS)->filter(self::ANSWERS_FORM)->html();
            self::assertStringNotContainsString($playerId, $page, $case);
            $pages[$case] = str_replace([htmlspecialchars($name), $name], 'NAME', (string) preg_replace('/name="_token" value="[^"]*"/', '', $page));
        }

        self::assertCount(1, array_unique($pages));
    }

    /**
     * @param list<string> $marks the values that are on
     * @param list<string> $names
     */
    private function assertTyped(Crawler $page, array $marks, array $names, string $people): void
    {
        self::assertSame($marks, $page->filter('[data-registration-question] [checked]')->each(static fn (Crawler $mark): string => (string) $mark->attr('value')));
        self::assertSame($names, array_values(array_filter($page->filter("#own-$people .own-question-person")->each(static fn (Crawler $name): string => (string) $name->attr('value')))));
    }

    private function idsThatStandTwice(Crawler $page): int
    {
        // What a <template> holds is not in the page
        $ids = $page->filter('main [id]')->reduce(static fn (Crawler $one): bool => $one->closest('template') === null)->each(static fn (Crawler $one): string => (string) $one->attr('id'));

        return count($ids) - count(array_unique($ids));
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(string $url, Crawler $form, array $fields): Crawler
    {
        return $this->browser->request('POST', $url, $fields + ['_token' => $form->filter('input[name="_token"]')->attr('value')]);
    }

    private function ask(Kind $kind, Draft $draft): string
    {
        $id = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddRegistrationQuestion(self::EVENT, $id, $kind, $draft));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $id->toString();
    }

    /**
     * @return list<RegistrationQuestionOptionDraft>
     */
    private static function options(string ...$labels): array
    {
        return array_map(static fn (string $label): RegistrationQuestionOptionDraft => new RegistrationQuestionOptionDraft($label), array_values($labels));
    }

    /**
     * @return list<string>
     */
    private function optionIds(string $question): array
    {
        /** @var list<array{id: string}> $options */
        $options = json_decode($this->text('SELECT options FROM competition_registration_question WHERE id = ?', $question), true);

        return array_column($options, 'id');
    }

    private function settings(bool $byRound = false): void
    {
        if ($byRound) {
            $this->database()->executeStatement(
                "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, category) SELECT ?, competition_id, 'Pairs', 60, starts_at + INTERVAL '1 day', 'duo' FROM competition_round WHERE id = ?",
                [self::PAIRS, self::ROUND],
            );
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: null,
            paymentInstructions: null,
            roundChoice: new RoundChoiceSettings($byRound, places: []),
            withoutAccount: true,
        ));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function rows(string $table): int
    {
        $where = $table === 'competition_participant' ? " WHERE competition_id = '" . self::EVENT . "'" : '';
        $count = $this->database()->fetchOne("SELECT COUNT(*) FROM $table$where");
        self::assertIsInt($count);

        return $count;
    }

    private function text(string $sql, string $id): string
    {
        $text = $this->database()->fetchOne($sql, [$id]);
        self::assertIsString($text);

        return $text;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function newestMail(): string
    {
        $mails = self::getMailerMessages();
        $mail = end($mails);
        self::assertInstanceOf(TemplatedEmail::class, $mail);

        return (string) $mail->getHtmlBody();
    }
}
