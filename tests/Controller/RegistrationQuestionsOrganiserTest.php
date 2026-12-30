<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddRegistrationQuestion;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\PutRegistrationQuestionAside;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\TurnstileHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RegistrationQuestion;
use SpeedPuzzling\Web\Value\RegistrationQuestionDraft;
use SpeedPuzzling\Web\Value\RegistrationQuestionIdea;
use SpeedPuzzling\Web\Value\RegistrationQuestionKind;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The organiser's pages for the questions of their registration (registration.md "Own questions"). What people see of them is
 * RegistrationOwnQuestionsControllerTest's.
 */
final class RegistrationQuestionsOrganiserTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string ROUND = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string EVENT_PAGE = '/en/events/czech-nationals-2024';
    private const string SETTINGS = '/en/manage-event-registration/' . self::EVENT;
    private const string ADD = self::SETTINGS . '/questions/add';
    private const string LIST = self::SETTINGS . '#registration-own-questions';
    private const string JOIN = '/en/join-event/' . self::EVENT;
    private const string MINE = '/en/my-registration/' . self::EVENT;
    private const string GUEST = '/en/register-without-account/' . self::EVENT;
    private const string FORM = '[data-registration-question-form] form.mng-form';
    private const string FIELD = 'registration_question_form';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database()->executeStatement("UPDATE competition SET date_from = '2026-12-13', date_to = NULL WHERE id = ?", [self::EVENT]);
    }

    /**
     * The question comes when people are registered already, and has to be answered at once: they keep their spot and find it
     * open, with an account and by the personal link. Only whoever registers from now on cannot without it
     */
    public function testWhoRegisteredBeforeTheQuestionFindsItOpenAndIsNotLockedOut(): void
    {
        self::getContainer()->get('limiter.guest_registration_email')->create('before@example.com')->reset();
        $this->settings();
        $this->bus()->dispatch(new JoinCompetition(self::EVENT, PlayerFixture::PLAYER_REGULAR));
        $crawler = $this->browser->request('GET', self::GUEST);
        $this->browser->request('POST', self::GUEST, ['name' => 'Robin Reed', 'email' => 'before@example.com', 'country' => '', 'cf-turnstile-response' => TurnstileHttpMock::PASSING_GUEST_TOKEN, '_token' => $crawler->filter('[data-guest-registration-form] input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects(self::GUEST, 303);
        $mails = self::getMailerMessages();
        $mail = end($mails);
        self::assertInstanceOf(TemplatedEmail::class, $mail);
        self::assertSame(1, preg_match('~/en/registration/\w+~', (string) $mail->getHtmlBody(), $link));
        $this->browser->submit($this->browser->request('GET', $link[0])->filter('[data-guest-confirm]')->form());
        self::assertResponseRedirects($link[0], 303);

        // The organiser's own page, in their own words, with an address in the explanation
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::SETTINGS);
        self::assertSelectorNotExists('[data-own-question], [name$="[answersUntil]"]');
        $crawler = $this->browser->click($crawler->filter('[data-add-own-question]')->link());
        $crawler = $this->browser->click($crawler->filter('[data-question-own]')->link());
        self::assertResponseIsSuccessful();
        self::assertCount(7, $crawler->filter('[name="' . self::FIELD . '[kind]"]'));
        self::assertSelectorNotExists('[name="' . self::FIELD . '[onlyChosenRounds]"]', 'nobody chooses rounds here');
        $form = $crawler->filter(self::FORM)->form([self::FIELD . '[label]' => ' Name of your team  or partner ', self::FIELD . '[help]' => 'More at https://example.com/teams', self::FIELD . '[isRequired]' => '1']);
        $form->remove(self::FIELD . '[mayStayOpen]');
        $this->browser->submit($form);
        self::assertResponseRedirects(self::LIST, 303);
        $question = $this->question('Name of your team or partner');
        $crawler = $this->browser->followRedirect();
        self::assertSame(['A short text', 'Everybody', 'Has to be answered', 'Not answered yet 2'], $crawler->filter("[data-own-question=\"$question\"] .mng-facts li")->each(static fn (Crawler $fact): string => $fact->text()));

        // With an account: on the card and on their page. Their spot is as it was
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorTextContains('[data-my-registration="1"]', '1 still open');
        $crawler = $this->browser->request('GET', self::MINE);
        self::assertSelectorTextContains('[data-my-registration-status]', 'spot');
        self::assertSelectorExists("[data-own-answers=\"open\"] #own-$question");
        self::assertSelectorExists("[data-own-answers=\"open\"] #own-$question-help a[href=\"https://example.com/teams\"]");
        self::assertSelectorExists('[data-registration-leave]', 'and they can still leave');
        $this->browser->submit($crawler->filter('.rr-page form[data-saves-part]')->form(), ["own[$question][text]" => 'Edge Pieces']);
        self::assertResponseRedirects(self::MINE, 303);
        $this->browser->request('GET', self::EVENT_PAGE);
        self::assertSelectorExists('[data-my-registration="0"]');

        // By the personal link: the fold with the answers stands open
        $answers = '[data-testid="guest-change-answers"]';
        $crawler = $this->browser->request('GET', $link[0]);
        self::assertSelectorExists("$answers" . "[open] [data-own-answers=\"open\"] #own-$question");
        $this->browser->submit($crawler->filter($answers . ' form')->form(), ["own[$question][text]" => 'Corner & Co.']);
        self::assertResponseRedirects($link[0], 303);
        self::assertSame(['Corner & Co.', 'Edge Pieces'], $this->database()->fetchFirstColumn('SELECT text FROM competition_registration_answer WHERE question_id = ? ORDER BY text', [$question]));
        self::assertSame(2, $this->database()->fetchOne("SELECT COUNT(*) FROM competition_participant WHERE competition_id = ? AND deleted_at IS NULL AND registration_status = 'reserved'", [self::EVENT]));

        // Somebody new has to answer
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::JOIN);
        self::assertSelectorNotExists("[name=\"own[$question][unknown]\"]");
        $crawler = $this->browser->submit($crawler->filter('[data-registration-confirm] form')->form());
        self::assertResponseStatusCodeSame(422);
        $this->browser->submit($crawler->filter('[data-registration-confirm] form')->form(), ["own[$question][text]" => 'Straight Edges']);
        self::assertResponseRedirects();

        $this->browser->request('GET', self::SETTINGS);
        self::assertSelectorTextContains("[data-own-question=\"$question\"]", '3 answers');
        $this->browser->request('GET', self::SETTINGS . '/questions/' . $question);
        self::assertSelectorTextContains('[data-question-answered]', '3 people have already answered.');
    }

    /**
     * An idea fills in the form in the organiser's language and is nothing else; the preview is the form people meet
     */
    public function testReadyMadeQuestionsAndTheFormAsPeopleSeeIt(): void
    {
        $this->settings();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::SETTINGS . '/questions/new');
        self::assertResponseIsSuccessful();
        self::assertCount(count(RegistrationQuestionIdea::cases()), $crawler->filter('[data-question-idea]'));
        self::assertSelectorNotExists('[data-preview-own-questions]');
        $crawler = $this->browser->click($crawler->filter('[data-question-idea]')->first()->link());
        self::assertInputValueSame(self::FIELD . '[label]', 'Name of your team or partner');
        $this->browser->submit($crawler->filter(self::FORM)->form());
        self::assertResponseRedirects(self::LIST, 303);
        $question = $this->question('Name of your team or partner');

        $crawler = $this->browser->click($this->browser->followRedirect()->filter('[data-preview-own-questions]')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains("[data-question-preview] #own-$question-help", 'So we know who belongs together.');
        self::assertCount(0, $crawler->filter('[data-question-preview] form, form [data-question-preview]'), 'nothing to send');

        $this->browser->request('GET', str_replace('/en/', '/de/', self::ADD) . '?idea=comment');
        self::assertInputValueSame(self::FIELD . '[label]', 'Eine Nachricht an die Organisatoren');
        $this->browser->request('GET', self::ADD . '?idea=forged');
        self::assertInputValueSame(self::FIELD . '[label]', '');

        foreach (range(2, RegistrationQuestion::MAX_IN_USE) as $number) {
            $this->ask('Question ' . $number);
        }

        $this->browser->request('GET', self::SETTINGS . '/questions/new');
        self::assertSelectorNotExists('[data-question-idea], [data-question-own]');
        self::assertSelectorTextContains('.mng-narrow', 'at most 10 questions');
        $this->browser->request('GET', self::SETTINGS);
        self::assertSelectorNotExists('[data-add-own-question]');
    }

    /**
     * Nothing typed is lost, and what the page does not offer is refused
     */
    public function testARefusedQuestionKeepsWhatWasTyped(): void
    {
        $this->settings(byRound: true);
        $this->addRound('Second round');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::ADD);
        self::assertCount(2, $crawler->filter('[name="' . self::FIELD . '[onlyChosenRounds]"]'));
        $token = $crawler->filter('[name="' . self::FIELD . '[_token]"]')->attr('value');
        $typed = ['label' => 'Who do you sit with?', 'help' => 'Two names at most', 'kind' => 'long_text', 'onlyChosenRounds' => '1', 'isRequired' => '1', '_token' => $token];

        foreach (
            [
            'no round chosen' => [[], '#question-rounds .invalid-feedback'],
            'a round of another event' => [['roundIds' => [CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]], '#question-rounds .invalid-feedback'],
            'no words' => [['label' => '  ', 'roundIds' => [self::ROUND]], '#question-words .is-invalid'],
            'too many words' => [['label' => str_repeat('x', 121), 'roundIds' => [self::ROUND]], '#question-words .is-invalid'],
            'a kind the page does not offer' => [['kind' => 'pair_or_team', 'roundIds' => [self::ROUND]], '[data-organizer-refused]'],
            'a list of nothing' => [['kind' => 'one_of_list', 'roundIds' => [self::ROUND]], '#question-options .invalid-feedback'],
            'a number nobody can reach' => [['kind' => 'number', 'maxNumber' => '0', 'roundIds' => [self::ROUND]], '.own-question-limit .invalid-feedback'],
            ] as $case => [$change, $error]
        ) {
            $this->browser->request('POST', self::ADD, [self::FIELD => $change + $typed]);
            self::assertResponseStatusCodeSame(422, $case);
            self::assertSelectorExists($error, $case);
            self::assertSelectorTextSame('[name="' . self::FIELD . '[help]"]', 'Two names at most', $case);
            self::assertSelectorExists('[name="' . self::FIELD . '[isRequired]"][checked]', $case);
        }

        // Everything that is missing is said at once
        $this->browser->request('POST', self::ADD, [self::FIELD => ['label' => ''] + $typed]);
        self::assertSelectorExists('#question-words .is-invalid');
        self::assertSelectorTextContains('#question-rounds .invalid-feedback', 'Please choose at least one round.');
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM competition_registration_question'));

        $this->browser->request('POST', self::ADD, [self::FIELD => ['roundIds' => [self::ROUND], 'mayStayOpen' => '1'] + $typed]);
        self::assertResponseRedirects(self::LIST, 303);
        $question = $this->question('Who do you sit with?');
        $crawler = $this->browser->request('GET', self::SETTINGS . '/questions/' . $question);
        self::assertSelectorTextContains('[data-question-kind]', 'A longer text');
        self::assertSelectorExists('[name="' . self::FIELD . '[roundIds][]"][value="' . self::ROUND . '"][checked]');
        self::assertSelectorExists('[name="' . self::FIELD . '[mayStayOpen]"][checked]');

        // Everybody after all: the ticks of the rounds do not count any more
        $this->browser->submit($crawler->filter(self::FORM)->form(), [self::FIELD . '[label]' => 'Who would you like to sit with?', self::FIELD . '[onlyChosenRounds]' => '0']);
        self::assertResponseRedirects(self::LIST, 303);
        self::assertSame(['long_text', false], array_values((array) $this->database()->fetchAssociative('SELECT kind, only_chosen_rounds FROM competition_registration_question WHERE label = ?', ['Who would you like to sit with?'])));
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM competition_registration_question_round'));
    }

    /** With one round everybody is in it, so nobody is asked who is asked - until there is a second one, or a question that is about that round */
    public function testWhoIsAskedIsAQuestionOnlyWithSomethingToChoose(): void
    {
        $this->settings(byRound: true);
        $who = '[name="' . self::FIELD . '[onlyChosenRounds]"]';
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $before = $this->browser->request('GET', self::ADD);
        self::assertSelectorNotExists('#question-rounds');
        $this->browser->submit($before->filter(self::FORM)->form(), [self::FIELD . '[label]' => 'With one round']);
        self::assertResponseRedirects(self::LIST, 303);

        // A second round: chosen from now on, and a page from before it still means everybody
        $second = $this->addRound('Second round');
        $this->browser->submit($before->filter(self::FORM)->form(), [self::FIELD . '[label]' => 'From an old page']);
        self::assertResponseRedirects(self::LIST, 303);

        foreach (['With one round', 'From an old page'] as $label) {
            self::assertFalse($this->database()->fetchOne('SELECT only_chosen_rounds FROM competition_registration_question WHERE label = ?', [$label]));
            $crawler = $this->browser->request('GET', self::SETTINGS . '/questions/' . $this->question($label));
            self::assertSelectorExists($who . '[value="0"][checked]');
        }

        $token = $crawler->filter('[name="' . self::FIELD . '[_token]"]')->attr('value');
        $this->browser->request('POST', self::SETTINGS . '/questions/' . $this->question('From an old page'), [self::FIELD => ['label' => 'From an old page', 'onlyChosenRounds' => '1', 'roundIds' => [self::ROUND], '_token' => $token]]);
        self::assertResponseRedirects(self::LIST, 303);

        // One round again: what was chosen stays, and is there to be changed
        $this->database()->executeStatement('DELETE FROM competition_round WHERE id = ?', [$second]);
        $page = self::SETTINGS . '/questions/' . $this->question('From an old page');
        $crawler = $this->browser->request('GET', $page);
        self::assertSelectorExists($who . '[value="1"][checked]');
        $this->browser->submit($crawler->filter(self::FORM)->form());
        self::assertResponseRedirects(self::LIST, 303);
        self::assertSame(self::ROUND, $this->database()->fetchOne('SELECT round_id FROM competition_registration_question_round'));
        $this->browser->request('GET', self::SETTINGS . '/questions/' . $this->question('With one round'));
        self::assertSelectorNotExists('#question-rounds');
    }

    /**
     * A list of their own: written, chosen from, put in another order, and never renamed by mistake
     */
    public function testAListToChooseFrom(): void
    {
        $this->settings();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::ADD . '?idea=lunch');
        self::assertSelectorExists('[name="' . self::FIELD . '[kind]"][value="one_of_list"][checked]');
        self::assertSame(['No lunch', 'With meat', 'Vegetarian', 'Vegan'], $this->options($crawler));
        self::assertStringContainsString('[options][__name__][label]', $crawler->filter('[data-option-list-target="template"]')->html());
        $token = (string) $crawler->filter('[name="' . self::FIELD . '[_token]"]')->attr('value');

        // The lines count in the order they stand, whatever number they have
        $typed = ['label' => 'Lunch', 'help' => '', 'mayStayOpen' => '1', 'isRequired' => '1', '_token' => $token];
        $this->browser->request('POST', self::ADD, [self::FIELD => ['kind' => 'one_of_list', 'options' => [7 => ['label' => 'Soup'], 2 => ['label' => ' '], 3 => ['label' => 'Fish']]] + $typed]);
        self::assertResponseRedirects(self::LIST, 303);
        $lunch = $this->question('Lunch');
        $crawler = $this->browser->request('GET', $page = self::SETTINGS . '/questions/' . $lunch);
        self::assertSame(['Soup', 'Fish'], $this->options($crawler));
        self::assertSelectorNotExists('[data-option-chosen]');
        [$soup, $fish] = $crawler->filter('.own-options input[name$="[id]"]')->each(static fn (Crawler $id): string => (string) $id->attr('value'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', self::JOIN);
        self::assertCount(0, $crawler->filter("[name^=\"own[$lunch]\"][checked]"), 'nothing is ticked beforehand');
        $form = $crawler->filter('[data-registration-confirm] form')->form();
        $this->browser->request('POST', $form->getUri(), array_replace_recursive($form->getPhpValues(), ['own' => [$lunch => ['options' => [$fish]]]]));
        self::assertResponseRedirects();

        // Another name for what somebody chose: asked in its line, with none of the two chosen, beside whatever else is wrong
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', $page);
        self::assertSelectorTextSame('[data-option-chosen]', '1 person chose this');
        $renamed = ['options' => [['id' => $fish, 'label' => 'Fish & chips'], ['id' => $soup, 'label' => 'Soup']]] + $typed;
        $crawler = $this->browser->request('POST', $page, [self::FIELD => ['label' => ''] + $renamed]);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $crawler->filter('[data-option-renamed]'));
        self::assertSelectorTextContains('[data-option-renamed]', '1 person chose “Fish”. What does “Fish & chips” mean?');
        self::assertSelectorNotExists('[data-option-renamed] [checked]');
        self::assertSelectorNotExists('[data-option-chosen]', 'nobody chose the new name');
        self::assertSelectorExists('#' . $crawler->filter('.own-options input[name$="[0][label]"]')->attr('aria-describedby'));
        self::assertSelectorTextContains('[data-organizer-refused]', 'People chose an option that you renamed.');
        self::assertSame(['Please choose one.'], $crawler->filter('#question-options .is-invalid, #question-options .invalid-feedback')->each(static fn (Crawler $wrong): string => $wrong->text()), 'Said under its two marks, nowhere else');
        self::assertSelectorExists('#question-words .is-invalid[name="' . self::FIELD . '[label]"]');

        $crawler = $this->browser->request('POST', $page, [self::FIELD => $renamed]);
        self::assertResponseStatusCodeSame(422);
        $this->browser->submit($crawler->filter(self::FORM)->form(), [self::FIELD . '[options][0][rename]' => 'another']);
        self::assertResponseRedirects(self::LIST, 303);
        $crawler = $this->browser->followRedirect();
        self::assertSame(['Fish & chips 0', 'Soup 0', 'Fish (no longer offered) 1'], $crawler->filter("[data-own-question=\"$lunch\"] [data-numbers-going] li")->each(static fn (Crawler $line): string => $line->text()));
        $crawler = $this->browser->request('GET', $page);
        self::assertSame(['Fish & chips', 'Soup'], $this->options($crawler));
        self::assertSelectorTextContains('[data-options-aside]', 'Fish');
    }

    /** The one ready-made question asks in everybody's own language, so there is nothing to write */
    public function testTheReadyMadeShirtSize(): void
    {
        $this->settings();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::ADD . '?idea=shirt_size');
        self::assertSelectorTextSame('[data-registration-question-form] h1, [data-registration-question-form] h2', 'T-shirt size');
        self::assertSelectorNotExists('[name="' . self::FIELD . '[label]"], [name="' . self::FIELD . '[kind]"], [name="' . self::FIELD . '[maxNumber]"]');
        self::assertSelectorTextContains('[data-question-sizes]', 'S, M, L');
        $this->browser->submit($crawler->filter(self::FORM)->form());
        self::assertResponseRedirects(self::LIST, 303);
        self::assertSame(['one_of_list', 'shirt_size', null], array_values((array) $this->database()->fetchAssociative('SELECT kind, preset, label FROM competition_registration_question')));
        $this->browser->request('GET', str_replace('/en/join-event/', '/de/event-beitreten/', self::JOIN));
        self::assertSelectorTextContains('[data-registration-confirm]', 'T-Shirt-Größe');
    }

    /**
     * A question for every round of pairs or teams, never a second one for the same round; where there is none, one line of text
     */
    public function testPairOrTeam(): void
    {
        $this->settings(byRound: true);
        $page = self::SETTINGS . '/questions/pair-or-team';
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $ideas = fn (): array => $this->browser->request('GET', self::SETTINGS . '/questions/new')->filter('[data-question-pair-or-team], [data-question-idea]')->each(static fn (Crawler $idea): string => $idea->text());
        self::assertSame('Name of your team or partner', $ideas()[0], 'Everybody plays alone');
        $this->browser->request('GET', $page);
        self::assertResponseStatusCodeSame(404);

        foreach (['Pairs' => 'duo', 'Teams' => 'team'] as $name => $category) {
            $this->addRound($name, $category);
        }

        self::assertSame('Pair or team', $ideas()[0]);
        self::assertNotContains('Name of your team or partner', $ideas());

        $crawler = $this->browser->request('GET', $page);
        self::assertSame(['Pairs', 'Teams'], $crawler->filter('[name$="[roundIds][]"]')->each(static fn (Crawler $tick): string => $tick->closest('.field-choice')?->filter('label')->text() ?? ''));
        self::assertSelectorTextContains('#question-words', 'Everybody can name 1 other puzzler.');
        self::assertSelectorTextContains('#question-words', 'Everybody can name 3 other puzzlers.');

        // Nothing asked, in no round: both are said, and nothing is saved
        $form = $crawler->filter(self::FORM)->form();
        $this->browser->request('POST', $page, ['pair_or_team_question_form' => ['_token' => $crawler->filter('[name="pair_or_team_question_form[_token]"]')->attr('value')]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#question-words', 'Please choose at least one of the two.');
        self::assertSelectorTextContains('#question-words', 'Please choose at least one round.');

        $this->browser->submit($form);
        self::assertResponseRedirects(self::LIST, 303);
        $crawler = $this->browser->followRedirect();
        self::assertSame(['Your pair in “Pairs”', 'Your team in “Teams”'], $crawler->filter('[data-own-question] .mng-row-title')->each(static fn (Crawler $title): string => $title->text()));
        self::assertSelectorNotExists('[data-question-pair-or-team]');
        $this->browser->request('GET', $page);
        self::assertResponseStatusCodeSame(404, 'Every round is asked');

        // What it asks can be changed, its round stays
        $crawler = $this->browser->click($crawler->filter('[data-own-question] a')->last()->link());
        self::assertSelectorTextContains('[data-question-round]', 'Teams');
        $form = $crawler->filter(self::FORM)->form();
        $this->browser->submit($form, ['pair_or_team_question_form[asksTeamName]' => false]);
        self::assertResponseRedirects(self::LIST, 303);
        self::assertSame([['asks_people' => true, 'asks_team_name' => true], ['asks_people' => true, 'asks_team_name' => false]], $this->database()->fetchAllAssociative('SELECT asks_people, asks_team_name FROM competition_registration_question ORDER BY position'));
        self::assertSame(2, $this->database()->fetchOne('SELECT COUNT(*) FROM competition_registration_question_round'));

        // The other page has no place for it
        $question = $this->listed($this->browser->request('GET', self::SETTINGS))[0];
        $this->browser->request('GET', self::SETTINGS . '/questions/' . $question);
        self::assertResponseStatusCodeSame(404);

        // No longer asked: it is asked again from the list, never made a second time
        $this->bus()->dispatch(new PutRegistrationQuestionAside(self::EVENT, $question));
        $this->browser->request('GET', $page);
        self::assertResponseStatusCodeSame(404);
    }

    public function testNamesOfOtherPuzzlers(): void
    {
        $this->settings();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $form = $this->browser->request('GET', self::ADD)->filter(self::FORM)->form();
        self::assertSame(['They only write names, nobody is registered by it.'], $this->browser->getCrawler()->filter('#question-words .field-choice .form-text')->each(static fn (Crawler $help): string => $help->text()));
        $names = [self::FIELD . '[label]' => 'Who comes with you?', self::FIELD . '[kind]' => 'people'];
        $this->browser->submit($form, [...$names, self::FIELD . '[maxPeople]' => '11']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.own-question-people', 'Please write a number from 1 to 10.');
        $this->browser->submit($form, [...$names, self::FIELD . '[maxPeople]' => '4']);
        self::assertResponseRedirects(self::LIST, 303);

        $question = $this->question('Who comes with you?');
        $crawler = $this->browser->request('GET', self::SETTINGS . '/questions/' . $question);
        self::assertInputValueSame(self::FIELD . '[maxPeople]', '4');
        $this->browser->submit($crawler->filter(self::FORM)->form());
        self::assertResponseRedirects(self::LIST, 303);
        self::assertSame(4, $this->database()->fetchOne('SELECT max_people FROM competition_registration_question WHERE id = ?', [$question]));
    }

    public function testTheOrderAndWhatIsNoLongerAsked(): void
    {
        $this->settings();
        $first = $this->ask('First?');
        $second = $this->ask('Second?');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', self::SETTINGS);
        self::assertSame([$first, $second], $this->listed($crawler));
        self::assertCount(2, $crawler->filter('[form="own-question-order"][disabled]'), 'the first not up, the last not down');
        $token = ['_token' => $crawler->filter('#own-question-order input[name="_token"]')->attr('value')];

        $this->browser->request('POST', (string) $crawler->filter("[data-own-question=\"$second\"] [value=\"up\"]")->attr('formaction'), $token + ['direction' => 'up']);
        self::assertResponseRedirects(self::LIST, 303);
        self::assertSame([$second, $first], $this->listed($this->browser->followRedirect()));

        // Still asked: it is not deleted, whatever is sent
        $this->browser->request('POST', self::SETTINGS . "/questions/$first/delete", $token);
        self::assertResponseRedirects(self::LIST, 303);
        self::assertSame([$second, $first], $this->listed($this->browser->followRedirect()));

        $this->browser->submit($this->browser->request('GET', self::SETTINGS . '/questions/' . $first)->filter('[data-question-put-aside]')->selectButton('Do not ask this any more')->form());
        self::assertResponseRedirects(self::LIST, 303);
        $crawler = $this->browser->followRedirect();
        self::assertSame([$second], $this->listed($crawler));
        $this->browser->submit($crawler->filter("[data-own-question-aside=\"$first\"] [name=\"aside\"]")->form());
        self::assertSame([$second, $first], $this->listed($this->browser->followRedirect()));

        $this->browser->request('POST', self::SETTINGS . "/questions/$first/aside", $token + ['aside' => '1']);
        $crawler = $this->browser->followRedirect();
        $this->browser->submit($crawler->filter("[data-own-question-aside=\"$first\"] .mng-delete [type=\"submit\"]")->form());
        self::assertResponseRedirects(self::LIST, 303);
        $crawler = $this->browser->followRedirect();
        self::assertSame([$second], $this->listed($crawler));
        self::assertSelectorNotExists('[data-own-question-aside]');

        // A page of another site, another event's question, and somebody who does not run the event
        $this->browser->request('POST', self::SETTINGS . "/questions/$second/aside", ['aside' => '1']);
        self::assertResponseStatusCodeSame(403);
        $other = '/en/manage-event-registration/' . CompetitionFixture::COMPETITION_WJPC_2024 . '/questions/' . $second;
        $this->browser->request('GET', $other);
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('POST', $other . '/aside', $token + ['aside' => '1']);
        self::assertResponseStatusCodeSame(404);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', self::ADD);
        self::assertResponseStatusCodeSame(403);

        foreach (['move', 'aside', 'delete'] as $action) {
            $this->browser->request('POST', self::SETTINGS . "/questions/$second/$action", $token);
            self::assertResponseStatusCodeSame(403, $action);
        }

        self::assertSame(1, $this->database()->fetchOne('SELECT COUNT(*) FROM competition_registration_question WHERE put_aside_at IS NULL'));
    }

    /**
     * Saving the settings used to forget the day whatever was changed
     */
    public function testTheLastDayForChangesStaysUnlessItIsChanged(): void
    {
        $this->settings();
        $this->ask('First?');
        $this->database()->executeStatement("UPDATE competition SET registration_answers_until = '2026-12-01' WHERE id = ?", [self::EVENT]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $form = $this->browser->request('GET', self::SETTINGS)->filter('form.mng-form')->form();
        $name = 'competition_registration_form';
        self::assertInputValueSame($name . '[answersUntil]', '01.12.2026');

        $this->browser->submit($form, [$name . '[entryFeeText]' => '10 EUR']);
        self::assertResponseRedirects();
        self::assertSame('2026-12-01', $this->lastDay());

        // A page opened before the first question was there does not send it
        $older = $this->browser->request('GET', self::SETTINGS)->filter('form.mng-form')->form();
        $older->remove($name . '[answersUntil]');
        $this->browser->submit($older);
        self::assertResponseRedirects();
        self::assertSame('2026-12-01', $this->lastDay());

        $this->browser->submit($form, [$name . '[answersUntil]' => '05.12.2026']);
        self::assertSame('2026-12-05', $this->lastDay());
        $this->browser->submit($form, [$name . '[answersUntil]' => '']);
        self::assertNull($this->lastDay());
    }

    private function lastDay(): null|string
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $day = $this->database()->fetchOne('SELECT registration_answers_until::date::text FROM competition WHERE id = ?', [self::EVENT]);
        self::assertTrue($day === null || is_string($day));

        return $day;
    }

    /**
     * @return list<string> the ids of the questions asked, in their order
     */
    private function listed(Crawler $page): array
    {
        return $page->filter('[data-own-question]')->each(static fn (Crawler $row): string => (string) $row->attr('data-own-question'));
    }

    /**
     * @return list<string> the names in the lines of the list
     */
    private function options(Crawler $page): array
    {
        return $page->filter('.own-options input[name$="[label]"]')->each(static fn (Crawler $line): string => (string) $line->attr('value'));
    }

    private function addRound(string $name, string $category = 'solo'): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database()->executeStatement("INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, category, team_size) SELECT ?, competition_id, ?, 60, starts_at + INTERVAL '1 day', ?, ? FROM competition_round WHERE id = ?", [$id, $name, $category, $category === 'team' ? 4 : null, self::ROUND]);

        return $id;
    }

    private function question(string $label): string
    {
        $id = $this->database()->fetchOne('SELECT id FROM competition_registration_question WHERE label = ?', [$label]);
        self::assertIsString($id);

        return $id;
    }

    private function ask(string $label): string
    {
        $id = Uuid::uuid7();
        $this->bus()->dispatch(new AddRegistrationQuestion(self::EVENT, $id, RegistrationQuestionKind::ShortText, new RegistrationQuestionDraft($label)));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $id->toString();
    }

    private function settings(bool $byRound = false): void
    {
        $this->bus()->dispatch(new ChangeCompetitionRegistrationSettings(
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

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
