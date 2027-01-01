<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPairOrTeamQuestions;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\ChangeCompetitionRegistrationSettings;
use SpeedPuzzling\Web\Message\ChooseRegistrationRounds;
use SpeedPuzzling\Web\Message\ManageRoundRegistration;
use SpeedPuzzling\Web\Query\GetRegistrationQuestions;
use SpeedPuzzling\Web\Services\CompetitionParticipantExporter;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ColumnMapping;
use SpeedPuzzling\Web\Value\RoundChoiceSettings;
use SpeedPuzzling\Web\Value\RoundPlaces;
use SpeedPuzzling\Web\Value\RoundRegistrationAction;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\TeamToRegister;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * One person registers the whole pair or team, on the organiser's pages (docs/features/competitions-management/registration.md):
 * the setting of a round, its page and the overview, and the check-in. The rules are WholeTeamRegistrationTest's.
 */
final class WholeTeamOrganiserControllerTest extends WebTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024;
    private const string SOLO = CompetitionRoundFixture::ROUND_CZECH_FINAL;
    private const string TEAMS = '018d0005-0000-0000-0000-0000000000c2';
    private const string PAIRS = '018d0005-0000-0000-0000-0000000000c3';
    private const string NO_SIZE = '018d0005-0000-0000-0000-0000000000c4';
    private const string SETTINGS = '/en/manage-event-registration/' . self::EVENT;
    private const string CAPTAIN = PlayerFixture::PLAYER_REGULAR;
    private const string ALONE = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string WAITING = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LATE = PlayerFixture::PLAYER_ADMIN;

    use InteractsWithLiveComponents;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database()->executeStatement("UPDATE competition SET date_from = '2026-12-13', date_to = NULL WHERE id = ?", [self::EVENT]);

        foreach ([[self::TEAMS, 'Teams', 'team', 4], [self::PAIRS, 'Pairs', 'duo', null], [self::NO_SIZE, 'Big Teams', 'team', null]] as [$id, $name, $category, $size]) {
            $this->database()->executeStatement(
                "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, category, team_size) SELECT ?, competition_id, ?, 60, starts_at + INTERVAL '1 day', ?, ? FROM competition_round WHERE id = ?",
                [$id, $name, $category, $size, self::SOLO],
            );
        }
    }

    public function testTheSettingWorksTheNumberOutAlsoWithoutJavaScript(): void
    {
        $this->settings(new RoundPlaces(self::TEAMS, 42, false), new RoundPlaces(self::PAIRS, null, false));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', self::SETTINGS);

        self::assertSelectorTextContains('#round-places-help', 'Where one person registers the whole pair or team');
        self::assertSelectorTextContains($this->row(self::TEAMS), 'One person registers the whole team');
        self::assertSelectorTextContains($this->row(self::PAIRS), 'One person registers both');
        self::assertSelectorNotExists($this->row(self::SOLO) . ' .rr-setting-team');
        // A team nobody said the size of: where to say it
        self::assertSelectorExists($this->row(self::NO_SIZE) . ' input[name="round_whole_teams[]"]:disabled');
        self::assertSelectorExists($this->row(self::NO_SIZE) . ' a[href*="edit-round"], ' . $this->row(self::NO_SIZE) . ' a[href*="' . self::NO_SIZE . '"]');
        self::assertSelectorNotExists('[name="round_unit[' . self::NO_SIZE . ']"]');

        // The tick alone: the number still counts people, and becomes 10 teams. An empty one stays without a limit
        $this->save($page, [self::TEAMS, self::PAIRS]);
        self::assertSame([[true, 10], [true, null]], [$this->saved(self::TEAMS), $this->saved(self::PAIRS)]);

        $page = $this->browser->request('GET', self::SETTINGS);
        self::assertSelectorTextContains($this->row(self::TEAMS) . ' .rr-setting-places', 'teams');
        self::assertInputValueSame('round_unit[' . self::TEAMS . ']', 'teams');
        $this->save($page, []);
        self::assertSame([[false, 40], [false, null]], [$this->saved(self::TEAMS), $this->saved(self::PAIRS)]);

        // With JavaScript the number is worked out on the page already
        $this->save($page, [self::TEAMS], ['round_places' => [self::TEAMS => '12'], 'round_unit' => [self::TEAMS => 'teams']]);
        self::assertSame([true, 12], $this->saved(self::TEAMS));
    }

    public function testTheScriptSaysTheNewNumberAtOnce(): void
    {
        $this->settings(new RoundPlaces(self::SOLO, 20, false), new RoundPlaces(self::NO_SIZE, null, true));
        $this->database()->executeStatement("UPDATE competition_round SET starts_at = starts_at + INTERVAL '1 hour' WHERE id = ?", [self::PAIRS]);
        $this->database()->executeStatement("UPDATE competition_round SET starts_at = starts_at + INTERVAL '2 hours' WHERE id = ?", [self::NO_SIZE]);
        $this->database()->executeStatement("UPDATE competition_round SET category = 'solo' WHERE id = ?", [self::NO_SIZE]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', self::SETTINGS);

        $node = new ExecutableFinder()->find('node') ?? self::markTestSkipped('Needs Node.');
        $process = new Process([$node, 'tests/round-places-harness.mjs'], dirname(__DIR__, 2), input: (string) $this->browser->getResponse()->getContent());
        $process->mustRun();
        /** @var array<string, array{rounds: list<list<null|string>>, same: null|string}> $steps */
        $steps = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        // The rounds in their order: solo, teams of four, pairs, another solo one. A number and its word stay on one line
        self::assertSame(['', 'spots', 'people', ''], $steps['start']['rounds'][1]);
        self::assertSame('Set for all 4 rounds', $steps['start']['same']);
        self::assertSame(['10', 'teams', 'teams', "42\u{a0}people are now 10\u{a0}teams. Change it if you like."], $steps['teams']['rounds'][1]);
        self::assertSame('Set for 3 rounds', $steps['teams']['same']);
        self::assertSame(['42', 'spots', 'people', "10\u{a0}teams are now 42\u{a0}people."], $steps['back']['rounds'][1], 'What was typed first is back');
        self::assertSame(['48', 'spots', 'people', "12\u{a0}teams are now 48\u{a0}people."], $steps['changed']['rounds'][1]);
        self::assertSame(['', 'teams', 'teams', ''], $steps['empty']['rounds'][1], 'No limit stays no limit');

        // A number of people never goes into a round counted in teams
        self::assertSame(['40', '7', '40', '40'], array_column($steps['same']['rounds'], 0));
        self::assertSame(['20', 'pairs', 'teams', "40\u{a0}people are now 20\u{a0}pairs. Change it if you like."], $steps['noSame']['rounds'][2]);
        self::assertSame('Set for 2 rounds', $steps['noSame']['same']);
        self::assertSame(['spots', 'people', ''], array_slice($steps['restored']['rounds'][1], 1));
    }

    public function testWithATeamRegisteredTheSettingIsLockedAndSaysSo(): void
    {
        $this->settings(new RoundPlaces(self::TEAMS, 10, false, wholeTeams: true));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $open = $this->browser->request('GET', self::SETTINGS);
        $this->register(self::CAPTAIN, 'Night Owls', ['Kim', 'Lee']);

        // Registered while the page was open: refused in words, nothing changed
        $this->send($open, []);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#registration-rounds', 'Whole pairs or teams are registered in Teams.');
        self::assertSame([true, 10], $this->saved(self::TEAMS));

        $page = $this->browser->request('GET', self::SETTINGS);
        self::assertSelectorTextContains($this->row(self::TEAMS), '1 team');
        self::assertSelectorTextContains($this->row(self::TEAMS), 'Somebody is registered or waits here, so this stays as it is.');
        self::assertSelectorExists($this->row(self::TEAMS) . ' input[name="round_whole_teams[]"]:disabled:checked');
        self::assertSelectorExists('#registration-rounds [data-whole-teams-registered]');

        // A locked tick is not sent: saving the rest leaves it, and the number of teams may change any time
        $this->save($page, [], ['round_places' => [self::TEAMS => '12']]);
        self::assertSame([true, 12], $this->saved(self::TEAMS));
    }

    public function testAnOnlineEventIsNotAsked(): void
    {
        $this->settings(new RoundPlaces(self::TEAMS, 10, false));
        $this->database()->executeStatement('UPDATE competition SET is_online = true WHERE id = ?', [self::EVENT]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', self::SETTINGS);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.rr-setting-team, .rr-setting--roomy, [name^="round_unit"]');
        self::assertStringNotContainsString('One person registers', $page->filter('#registration-rounds')->text());
    }

    public function testTheRoundsPageSaysTheTeamsAndNotTheirPeople(): void
    {
        $this->twoTeamsAndOneAlone();
        $captain = $this->nameOf(self::CAPTAIN);
        $waiting = $this->nameOf(self::WAITING);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', $this->url('registrations_by_round', ['roundId' => self::TEAMS]));

        self::assertResponseIsSuccessful();
        $placed = $page->filter('[data-round-placed] [data-round-team]');
        self::assertCount(2, $placed);
        // By the name shown
        self::assertStringContainsString('Night Owls', $placed->eq(1)->text());
        self::assertStringContainsString($captain . ', Kim', $placed->eq(1)->text());
        self::assertStringContainsString($captain . ' looks after it', $placed->eq(1)->text());
        self::assertStringContainsString("2\u{a0}places\u{a0}free", $placed->eq(1)->text(null, false));
        self::assertStringContainsString('Without a team, counts as one team', $placed->eq(0)->text());
        self::assertCount(1, $placed->filter('a[href*="/team/"]'), 'Only who has no team is put into one');
        self::assertCount(2, $placed->filter('form'), 'One "Mark paid" for each team');
        self::assertStringContainsString('1. Team of ' . $waiting, $page->filter('[data-round-waitlist]')->text());
        self::assertStringContainsString('Lee', $page->filter('[data-round-waitlist]')->text());
        self::assertStringNotContainsString($waiting . ' looks after it', $page->filter('[data-round-waitlist]')->text());

        // A team paid is paid once
        $this->dispatch(new ManageRoundRegistration(self::EVENT, $this->rowOf(self::CAPTAIN), RoundRegistrationAction::MarkPaid, self::TEAMS));
        $this->browser->request('GET', $this->url('registrations_by_round'));
        self::assertSelectorTextContains('body', '1 team paid');
        self::assertSelectorTextContains('body', '2 of 2 teams');
    }

    public function testSomebodyIsPutIntoATeamWithAFreePlaceOrIntoANewOne(): void
    {
        $this->twoTeamsAndOneAlone();
        $alone = $this->rowOf(self::ALONE);
        $window = $this->url('put_into_whole_team', ['roundId' => self::TEAMS, 'participantId' => $alone]);
        TestingLogin::asPlayer($this->browser, self::CAPTAIN);
        $this->browser->request('GET', $window);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', $window);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Night Owls', $page->filter('[data-put-into-team]')->text());
        self::assertSelectorTextContains('[data-put-into-team]', 'New team');
        $token = $page->filter('[data-put-into-team] [name="_token"]')->attr('value');

        // A team of another round, or one that is full meanwhile: nothing happens, in words
        $this->browser->request('POST', $window, ['_token' => $token, 'team' => '018d0005-0000-0000-0000-0000000000ff']);
        self::assertResponseRedirects();
        self::assertNull($this->teamOf($alone));

        $this->browser->submit($page->filter('[data-put-into-team]')->form());
        self::assertResponseRedirects();
        self::assertSame($this->teamOf($this->rowOf(self::CAPTAIN)), $this->teamOf($alone));

        // In a team by now: nobody is put into two, and no window opens
        $this->browser->request('GET', $window);
        self::assertResponseRedirects();
        // Somebody else's event, a round without the setting
        $this->browser->request('GET', str_replace(self::TEAMS, self::PAIRS, $window));
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', str_replace(self::EVENT, CompetitionFixture::COMPETITION_WJPC_2024, $window));
        self::assertResponseStatusCodeSame(404);
    }

    public function testOfSeveralTeamsNoneIsChosenBeforehand(): void
    {
        $this->settings(new RoundPlaces(self::TEAMS, 4, false, wholeTeams: true));
        $this->register(self::CAPTAIN, 'Night Owls', ['Kim']);
        $this->register(self::WAITING, 'Early Birds', ['Lee']);
        $alone = $this->putAlone();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', $this->url('put_into_whole_team', ['roundId' => self::TEAMS, 'participantId' => $alone]));

        self::assertSelectorCount(3, '[data-put-into-team] [type="radio"][required]:not(:checked)');
        $this->browser->submit($page->filter('[data-put-into-team]')->form());
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextSame('#put-into-error', 'Choose a team.');
        self::assertNull($this->teamOf($alone));

        $this->browser->submitForm('Put into a team', ['team' => $this->teamOf($this->rowOf(self::WAITING))]);
        self::assertSame($this->teamOf($this->rowOf(self::WAITING)), $this->teamOf($alone));
    }

    public function testWithNoFreePlaceThereIsOnlyANewTeam(): void
    {
        $this->settings(new RoundPlaces(self::TEAMS, 3, false, wholeTeams: true));
        $this->register(self::CAPTAIN, 'Night Owls', ['Kim', 'Lee', 'Sam']);
        $alone = $this->putAlone();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', $this->url('put_into_whole_team', ['roundId' => self::TEAMS, 'participantId' => $alone]));

        self::assertSelectorTextContains('[data-put-into-team]', 'No team has a free place, so this starts a new one.');
        self::assertSelectorNotExists('[data-put-into-team] [type="radio"]');
        $this->browser->submit($page->filter('[data-put-into-team]')->form());
        self::assertNotNull($this->teamOf($alone));
        self::assertNotSame($this->teamOf($this->rowOf(self::CAPTAIN)), $this->teamOf($alone));
    }

    public function testTheCheckInHasOneLineForATeamAndItsPayment(): void
    {
        $this->twoTeamsAndOneAlone();
        $team = $this->teamOf($this->rowOf(self::CAPTAIN));
        self::assertIsString($team);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $component = $this->createLiveComponent('CompetitionCheckIn', ['competitionId' => self::EVENT, 'roundId' => self::TEAMS], $this->browser);
        $component->setRouteLocale('en');
        $look = static fn (): Crawler => new Crawler($component->render()->toString());
        $line = '#check-in-team-' . $team;

        $page = $look();
        self::assertStringContainsString('Not paid', $page->filter($line)->text());
        self::assertStringContainsString('Everybody is here', $page->filter($line)->text());
        self::assertCount(2, $page->filter('[data-live-action-param="markPaid"]'), 'One for the team, one for who has none');
        self::assertCount(2, $page->filter('[data-check-in-free-place]'));
        self::assertCount(1, $page->filter('[data-live-action-param="writeFor"]'), 'One free place at a time');

        // Somebody is searched for: their team stands above them, and no free place is searched for
        $component->set('searchQuery', 'Kim');
        $page = $look();
        self::assertCount(1, $page->filter($line));
        self::assertCount(0, $page->filter('[data-check-in-free-place]'));
        // ... also whoever waits with a team, by the name of a teammate
        $component->set('searchQuery', 'Lee');
        self::assertStringContainsString('Lee', $look()->filter('#check-in-elsewhere')->text());
        $component->set('searchQuery', '');

        // A name for a free place
        $component->call('writeFor', ['teamId' => $team]);
        self::assertCount(1, $look()->filter('#check-in-name'));
        $component->set('writtenName', str_repeat('x', 300));
        $component->call('writeDown');
        self::assertCount(1, $look()->filter('#check-in-name-error'));
        $component->set('writtenName', 'Sam');
        $component->call('writeDown');
        self::assertCount(1, $look()->filter('[data-check-in-free-place]'));
        self::assertStringContainsString('Sam', $look()->filter('.checkin-list')->text());

        $component->call('markPaid', ['participantId' => $this->rowOf(self::CAPTAIN)]);
        self::assertStringNotContainsString('Not paid', $look()->filter($line)->text());
        $component->call('checkInTeam', ['teamId' => $team]);
        self::assertSame(3, $this->database()->fetchOne('SELECT COUNT(*)::int FROM competition_round_registration WHERE round_id = ? AND checked_in_at IS NOT NULL', [self::TEAMS]));
        $page = $look();
        self::assertStringNotContainsString('Everybody is here', $page->filter($line)->text());
        $component->set('onlyMissing', true);
        self::assertCount(0, $look()->filter('[data-check-in-free-place]'));
    }

    public function testTheSheetAsksWhatTheServerThenDoes(): void
    {
        $this->twoTeamsAndOneAlone();
        $captain = $this->rowOf(self::CAPTAIN);
        $alone = $this->rowOf(self::ALONE);
        $waiting = $this->rowOf(self::WAITING);
        $team = $this->teamOf($captain);
        self::assertIsString($team);
        // Two with an account in the team, and the first of them waits with a team of their own
        $this->sheet(SheetChange::place($alone, self::TEAMS, SheetChange::IN, SheetChange::OUT));
        $this->sheet(SheetChange::place($waiting, self::TEAMS, SheetChange::OUT, SheetChange::teamPlace($team)));
        $this->sheet(SheetChange::place($alone, self::TEAMS, SheetChange::OUT, SheetChange::teamPlace($team)));
        $this->database()->executeStatement('UPDATE competition_round SET registration_capacity = 1 WHERE id = ?', [self::TEAMS]);
        $this->dispatch(new ManageRoundRegistration(self::EVENT, $captain, RoundRegistrationAction::MarkPaid, self::TEAMS));
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, self::LATE, [self::TEAMS], teams: [self::TEAMS => new TeamToRegister(null, ['Robin'])]));
        $late = $this->rowOf(self::LATE);
        $out = static fn (string $person): array => ['op' => 'place', 'participant' => $person, 'round' => self::TEAMS, 'from' => 'team:' . $team, 'to' => 'out'];
        [$names, $aloneName, $lateName] = [$this->nameOf(self::CAPTAIN), $this->nameOf(self::ALONE), $this->nameOf(self::LATE)];
        /** @var list<string> $members */
        $members = $this->database()->fetchFirstColumn('SELECT participant_id FROM competition_participant_round WHERE team_id = ?', [$team]);

        $said = $this->sheetSays([
            'captain' => [$out($captain)],
            'teammate' => [$out($alone)],
            'waits' => [['op' => 'place', 'participant' => $late, 'round' => self::TEAMS, 'from' => 'out', 'to' => 'in']],
            'dissolved' => [['op' => 'deleteTeam', 'team' => $team]],
            'everybody' => array_map($out, $members),
            'removed' => array_map(static fn (string $person): array => ['op' => 'remove', 'participant' => $person], $members),
            'several' => [$out($captain), ['op' => 'place', 'participant' => $late, 'round' => self::TEAMS, 'from' => 'out', 'to' => 'in']],
        ]);
        $asked = $said['questions'];

        self::assertNull($asked['teammate'], 'Their place stays the team\'s');
        self::assertSame(sprintf('Take %s out of Teams?', $names), $asked['captain']['title'] ?? null);
        self::assertSame([sprintf('%s looks after Night Owls. %s will look after it from now on. The team keeps its 4 places and its payment.', $names, $aloneName)], $asked['captain']['text']);
        self::assertSame($alone, $asked['captain']['next']);
        self::assertSame(sprintf('%s waits with a team', $lateName), $asked['waits']['title'] ?? null);
        self::assertSame([
            sprintf('%s registered a team with Robin. It is number 1 on the waitlist.', $lateName),
            'The round is full: it would be 2 of 1 teams.',
        ], $asked['waits']['text']);
        self::assertSame([
            ['team', 'Give the whole team its places', null],
            ['person', 'Only ' . str_replace(' ', "\u{a0}", $lateName), sprintf('Only %1$s: the others are not put on the list, and the team stops waiting. Take %1$s out of the round again and it waits as before.', $lateName)],
        ], $asked['waits']['answers']);
        self::assertSame(['End the registration of Night Owls?', [sprintf('The team has paid. The payment stays noted for %s, for another round.', $names)]], [$asked['dissolved']['title'] ?? null, $asked['dissolved']['text'] ?? null]);
        self::assertSame([sprintf('Nobody is left in Night Owls, so the team ends and its places are free. The team has paid. The payment stays noted for %s, for another round.', $names)], $asked['everybody']['text'] ?? null);
        self::assertSame(['Nobody is left in Night Owls, so the team ends and its places are free. The team has paid. If you put them back on the list, the team and its payment are back too.'], $asked['removed']['text'] ?? null);
        self::assertSame('This changes 2 registered pairs or teams', $asked['several']['title'] ?? null);
        self::assertCount(2, $asked['several']['text']);

        // One paid team of one, full, with nobody missing; the round without the setting says nothing of its own
        $round = $said['rounds'][self::TEAMS];
        self::assertNotNull($round);
        self::assertSame(['paid' => 1, 'taken' => 1, 'capacity' => 1, 'free' => 0], array_intersect_key($round['counts'], ['taken' => 1, 'paid' => 1, 'free' => 1, 'capacity' => 1]));
        self::assertSame(['text' => $names, 'sentence' => $names . ' looks after it', 'free' => '', 'paid' => 'Paid'], $round['teams'][0]);
        self::assertNull($said['rounds'][self::SOLO]);

        // The server does what was said
        $this->sheet(SheetChange::place($captain, self::TEAMS, SheetChange::teamPlace($team), SheetChange::OUT));
        self::assertSame($asked['captain']['next'], $this->database()->fetchOne('SELECT captain_id FROM competition_team_registration WHERE team_id = ?', [$team]));

        // Without a name it is "the team", never its own people's names
        $this->sheet(SheetChange::renameTeam($team, 'Night Owls', null));
        $text = $this->sheetSays(['captain' => [$out($alone)]])['questions']['captain']['text'] ?? [];
        self::assertStringStartsWith($aloneName . ' looks after the team. ', $text[0] ?? '');
    }

    public function testANameChangedByTheCaptainIsAmongWhatChanged(): void
    {
        $this->settings(new RoundPlaces(self::TEAMS, 3, false, wholeTeams: true));
        $this->register(self::CAPTAIN, 'Night Owls', ['Kim']);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertSame([], $this->sheetSays([])['changed'], 'They never looked');
        $this->database()->executeStatement("INSERT INTO competition_registration_look (id, competition_id, player_id, shown_since, looked_at) VALUES (gen_uuid_v7(), ?, ?, '2026-10-01', '2026-10-01')", [self::EVENT, PlayerFixture::PLAYER_ADMIN]);
        $this->database()->executeStatement("UPDATE competition_team_registration SET renamed_at = '2026-10-13' WHERE round_id = ?", [self::TEAMS]);
        $this->database()->executeStatement("UPDATE competition_team_place SET renamed_at = '2026-10-14'");

        self::assertSame([['Kim', true], ['Night Owls', true]], $this->sheetSays([])['changed']);
    }

    public function testThePairOrTeamQuestionLeavesSuchARoundOut(): void
    {
        $this->settings(new RoundPlaces(self::TEAMS, 3, false), new RoundPlaces(self::PAIRS, 3, false));
        $questions = self::getContainer()->get(GetRegistrationQuestions::class);
        $this->dispatch(new AddPairOrTeamQuestions(self::EVENT, [self::TEAMS], asksPeople: true, asksTeamName: false));
        self::assertCount(1, $questions->ofCompetition(self::EVENT));
        $this->settings(new RoundPlaces(self::TEAMS, 3, false, wholeTeams: true), new RoundPlaces(self::PAIRS, 3, false, wholeTeams: true));

        $asked = array_values($questions->ofCompetition(self::EVENT))[0];
        self::assertSame([[], true], [$asked->question->roundIds, $asked->isReplacedByWholeTeams]);
        self::assertSame([self::NO_SIZE], array_keys($questions->pairAndTeamRoundsNotAsked(self::EVENT)));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', self::SETTINGS);
        self::assertSelectorTextContains('[data-own-question]', 'Not asked: in that round one person registers the whole pair or team');
    }

    public function testTheExportSaysWhoLooksAfterATeam(): void
    {
        $this->twoTeamsAndOneAlone();
        $this->dispatch(new ManageRoundRegistration(self::EVENT, $this->rowOf(self::CAPTAIN), RoundRegistrationAction::MarkPaid, self::TEAMS));
        $file = tempnam(sys_get_temp_dir(), 'whole_team_');
        self::assertIsString($file);
        file_put_contents($file, self::getContainer()->get(CompetitionParticipantExporter::class)->export(self::EVENT));
        /** @var list<list<null|string>> $rows */
        $rows = IOFactory::load($file)->getActiveSheet()->toArray();
        unlink($file);
        $column = array_search('registered team: Teams', $rows[0], true);
        $status = array_search('registration_status', $rows[0], true);
        self::assertIsInt($column);
        self::assertIsInt($status);
        self::assertNotContains('registered team: Pairs', $rows[0]);
        $said = array_column($rows, null, 0);

        self::assertSame('looks after it, 2 of 4 places free', $said[$this->nameOf(self::CAPTAIN)][$column]);
        self::assertSame(['paid', null], [$said['Kim'][$status], $said['Kim'][$column]], 'One payment pays for everybody');
        self::assertSame('waits with Lee', $said[$this->nameOf(self::WAITING)][$column]);
        self::assertTrue(ColumnMapping::isAnswer('registered team: Teams'), 'Known to the import, never read back');
    }

    /** Night Owls (a captain and Kim), somebody put in without a team, and a team that waits with Lee: two places, both taken */
    private function twoTeamsAndOneAlone(): void
    {
        $this->settings(new RoundPlaces(self::TEAMS, 2, false, wholeTeams: true));
        $this->register(self::CAPTAIN, 'Night Owls', ['Kim']);
        $this->putAlone();
        $this->register(self::WAITING, null, ['Lee']);
    }

    private function putAlone(): string
    {
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, self::ALONE, [self::SOLO]));
        $alone = $this->rowOf(self::ALONE);
        $this->sheet(SheetChange::place($alone, self::TEAMS, SheetChange::OUT, SheetChange::IN));

        return $alone;
    }

    private function sheet(SheetChange $change): void
    {
        $this->dispatch(new ApplyParticipantSheetChanges(self::EVENT, PlayerFixture::PLAYER_ADMIN, Uuid::uuid7()->toString(), [new SheetChangeGroup('g1', [$change])]));
    }

    /**
     * @param array<string, list<array<string, string>>> $asked what the organiser does, by name
     *
     * @return array{questions: array<string, null|array{title: string, text: list<string>, answers: list<array{string, string, null|string}>, next: null|string}>, rounds: array<string, null|array{counts: array<string, mixed>, free: int, teams: list<array<string, string>>}>, changed: list<array{string, bool}>}
     */
    private function sheetSays(array $asked): array
    {
        $node = new ExecutableFinder()->find('node') ?? self::markTestSkipped('Needs Node.');
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $texts = $this->browser->request('GET', $this->url('participants_sheet'))->filter('[data-participants-sheet-texts-round-value]')->attr('data-participants-sheet-texts-round-value');
        $this->browser->request('GET', $this->url('participants_sheet_state'));
        self::assertResponseIsSuccessful();
        $process = new Process([$node, 'tests/participants-sheet-whole-teams-harness.mjs'], dirname(__DIR__, 2), input: json_encode([
            'state' => json_decode((string) $this->browser->getResponse()->getContent(), flags: JSON_THROW_ON_ERROR),
            'texts' => json_decode($texts ?? '', flags: JSON_THROW_ON_ERROR),
            'asked' => (object) $asked,
        ], JSON_THROW_ON_ERROR));
        $process->mustRun();
        /** @var array{questions: array<string, null|array{title: string, text: list<string>, answers: list<array{string, string, null|string}>, next: null|string}>, rounds: array<string, null|array{counts: array<string, mixed>, free: int, teams: list<array<string, string>>}>, changed: list<array{string, bool}>} $said */
        $said = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $said;
    }

    /**
     * @param array<string, string> $parameters
     */
    private function url(string $route, array $parameters = []): string
    {
        return self::getContainer()->get(UrlGeneratorInterface::class)->generate($route, ['_locale' => 'en', 'competitionId' => self::EVENT, ...$parameters]);
    }

    private function rowOf(string $playerId): string
    {
        $id = $this->database()->fetchOne('SELECT id FROM competition_participant WHERE competition_id = ? AND player_id = ? AND deleted_at IS NULL', [self::EVENT, $playerId]);
        self::assertIsString($id);

        return $id;
    }

    private function nameOf(string $playerId): string
    {
        $name = $this->database()->fetchOne('SELECT name FROM competition_participant WHERE id = ?', [$this->rowOf($playerId)]);
        self::assertIsString($name);

        return $name;
    }

    private function teamOf(string $participantId): null|string
    {
        $team = $this->database()->fetchOne('SELECT team_id FROM competition_participant_round WHERE round_id = ? AND participant_id = ?', [self::TEAMS, $participantId]);

        return is_string($team) ? $team : null;
    }

    private function row(string $roundId): string
    {
        return '#round-places-' . $roundId;
    }

    /**
     * @param list<string> $wholeTeams the rounds ticked
     * @param array<string, array<string, string>> $typed
     */
    private function save(Crawler $page, array $wholeTeams, array $typed = []): void
    {
        $this->send($page, $wholeTeams, $typed);
        self::assertResponseRedirects();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * @param list<string> $wholeTeams
     * @param array<string, array<string, string>> $typed
     */
    private function send(Crawler $page, array $wholeTeams, array $typed = []): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $values = array_replace_recursive($page->filter('form.mng-switched')->form()->getPhpValues(), $typed);
        $values['round_whole_teams'] = $wholeTeams;
        $this->browser->request('POST', self::SETTINGS, $values);
    }

    /** @return mixed [one person registers the whole team, number of places] */
    private function saved(string $roundId): mixed
    {
        return $this->database()->fetchNumeric('SELECT registers_whole_teams, registration_capacity FROM competition_round WHERE id = ?', [$roundId]);
    }

    private function settings(RoundPlaces ...$places): void
    {
        $this->dispatch(new ChangeCompetitionRegistrationSettings(
            competitionId: self::EVENT,
            registrationManaged: true,
            capacity: null,
            registrationOpensAt: null,
            registrationClosesAt: null,
            timezone: 'Europe/Prague',
            entryFeeText: '10 €',
            paymentInstructions: null,
            roundChoice: new RoundChoiceSettings(true, places: array_values($places)),
        ));
    }

    /**
     * @param list<string> $people
     */
    private function register(string $playerId, null|string $name, array $people, string $round = self::TEAMS): void
    {
        $this->dispatch(new ChooseRegistrationRounds(self::EVENT, $playerId, [$round], teams: [$round => new TeamToRegister($name, $people)]));
    }

    private function dispatch(object $message): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
        $entityManager->clear();
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
