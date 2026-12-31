<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueSettingsController;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Services\Leagues\LeagueRuleFamilies;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\League\LeagueRuleParam;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The organiser's league pages (docs/features/leagues/README.md, plan v2 ORG): who may open them (LeagueEditVoter - the
 * home's editors and admins), creating a league, its settings with the generic rules form, publishing, deleting,
 * divisions and sides, weeks, "Add these nights to my league" and the entry links from the event menu, the series page
 * and the toolkit hub.
 */
final class ManageLeaguePagesTest extends WebTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string PAIRS = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS;
    private const string RIVERBEND = '/en/manage-league/' . LeagueFixture::LEAGUE_RIVERBEND;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pages(): iterable
    {
        yield 'overview' => [self::PAIRS];
        yield 'settings' => [self::PAIRS . '/settings'];
        yield 'divisions' => [self::PAIRS . '/divisions'];
        yield 'weeks' => [self::PAIRS . '/weeks'];
        yield 'teams' => [self::PAIRS . '/teams'];
        yield 'team' => [self::PAIRS . '/teams/' . LeagueFixture::ENTRANT_CORNER_CREW];
        yield 'add nights' => [self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_A];
        yield 'add to a league' => ['/en/add-to-league/' . LeagueFixture::VENUE_A];
    }

    #[DataProvider('pages')]
    public function testAnonymousVisitorsAreSentToSignIn(string $url): void
    {
        $this->browser->request('GET', $url);
        self::assertResponseRedirects();
        self::assertStringContainsString('login', (string) $this->browser->getResponse()->headers->get('Location'));
    }

    #[DataProvider('pages')]
    public function testAnotherPlayerIsRefused(string $url): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', $url);
        self::assertResponseStatusCodeSame(403);
    }

    #[DataProvider('pages')]
    public function testTheHomesEditorAndAnAdminOpenThePage(string $url): void
    {
        foreach ([self::ORGANISER, PlayerFixture::PLAYER_ADMIN] as $playerId) {
            TestingLogin::asPlayer($this->browser, $playerId);
            $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful($playerId . ' ' . $url);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writes(): iterable
    {
        yield 'publish' => [self::RIVERBEND . '/publish'];
        yield 'delete' => [self::RIVERBEND . '/delete'];
        yield 'settings' => [self::RIVERBEND . '/settings'];
        yield 'divisions' => [self::RIVERBEND . '/divisions'];
        yield 'weeks' => [self::RIVERBEND . '/weeks'];
        yield 'teams' => [self::RIVERBEND . '/teams'];
        yield 'remove team' => [self::RIVERBEND . '/teams/remove'];
        yield 'restore team' => [self::RIVERBEND . '/teams/restore'];
        yield 'merge teams' => [self::RIVERBEND . '/teams/merge'];
        yield 'not this team' => [self::RIVERBEND . '/teams/not-this-team'];
        yield 'link again' => [self::RIVERBEND . '/teams/link'];
        yield 'entry' => [self::RIVERBEND . '/teams/entry'];
        yield 'from entries' => [self::RIVERBEND . '/teams/from-entries'];
    }

    #[DataProvider('writes')]
    public function testAnotherPlayerCannotWrite(string $url): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('POST', $url, ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnonymousVisitorsCannotCreateListOrWrite(): void
    {
        foreach (['/en/new-league', '/en/my-leagues'] as $url) {
            $this->browser->request('GET', $url);
            self::assertResponseRedirects();
            self::assertStringContainsString('login', (string) $this->browser->getResponse()->headers->get('Location'));
        }

        $this->browser->request('POST', self::RIVERBEND . '/publish', ['_token' => 'x', 'publish' => '1']);
        self::assertResponseRedirects();
        self::assertFalse($this->database->fetchOne('SELECT published_at IS NOT NULL FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testAnAdminPublishesALeagueOfAnyHome(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', self::RIVERBEND);
        $this->browser->submit($page->filter('[data-league-publish-button]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertTrue($this->database->fetchOne('SELECT published_at IS NOT NULL FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testAnEditorOfOneHomeOnlyManagesThatHomesLeagues(): void
    {
        // PLAYER_WITH_FAVORITES edits the Riverbend organization, not the Brookfield series
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('GET', self::RIVERBEND);
        self::assertResponseIsSuccessful();
        $this->browser->request('GET', self::PAIRS);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnUnknownLeagueIsRefused(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/manage-league/018d0060-0000-0000-0000-00000000ffff');
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheOrganiserCreatesALeagueForASeries(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', '/en/new-league?series=' . LeagueFixture::SERIES_BROOKFIELD);
        self::assertResponseIsSuccessful();

        $form = $page->filter('[data-league-new-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $form[$name . '[name]'] = 'Maplewood Winter Solo League';
        $form[$name . '[category]'] = RoundCategory::Solo->value;
        $form[$name . '[home]'] = 'series:' . LeagueFixture::SERIES_BROOKFIELD;
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(303);
        $row = $this->database->fetchAssociative("SELECT id::text AS id, series_id::text AS series_id, published_at IS NOT NULL AS published FROM league WHERE name = 'Maplewood Winter Solo League'");
        self::assertIsArray($row);
        self::assertSame(LeagueFixture::SERIES_BROOKFIELD, $row['series_id']);
        self::assertFalse($row['published']);
        self::assertIsString($row['id']);
        self::assertSame('/en/manage-league/' . $row['id'], $this->browser->getResponse()->headers->get('Location'));

        // Nothing in it yet: once its form is open, nothing else stands in the box. The styles hide the rest by these two names
        foreach (['weeks', 'teams'] as $part) {
            $ways = $this->browser->request('GET', '/en/manage-league/' . $row['id'] . '/' . $part)->filter('.mng-empty-actions');
            self::assertCount(1, $ways->filter('.mng-add'), $part);
            self::assertCount(0, $ways->children()->reduce(static fn (Crawler $way): bool => !$way->matches('.mng-add, .mng-empty-other')), $part);
            self::assertCount(1, $ways->filter('.mng-empty-other'), $part);
        }
    }

    public function testAnEmptyNameIsRefusedWith422(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', '/en/new-league?series=' . LeagueFixture::SERIES_BROOKFIELD);
        $form = $page->filter('[data-league-new-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $form[$name . '[name]'] = '   ';
        $form[$name . '[home]'] = '';
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-controller~="organizer-landing"] [data-organizer-refused]', 'This is not saved yet');
        self::assertSelectorTextContains('[data-league-new]', 'Choose where the league belongs.');
        self::assertSelectorTextContains('[data-league-new]', 'Give the league a name.');
        self::assertSelectorTextContains('[data-league-new]', 'Choose who plays.');
        self::assertStringNotContainsString('should not be blank', (string) $this->browser->getResponse()->getContent());
    }

    public function testAPlayerWithoutAHomeIsToldToCreateAnOrganization(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', '/en/new-league');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-league-new-no-home]');
    }

    /**
     * Who played (README "Who played"): the overview's table marks a result played with one of the pair missing (a person
     * with a minus) or a substitute (*) in the slot right of the digits, and its key says what they mean.
     */
    public function testTheOverviewMarksWhoPlayedAndExplainsTheMarks(): void
    {
        $teams = $this->database->fetchFirstColumn('SELECT id FROM competition_team WHERE round_id = :round AND result_seconds IS NOT NULL ORDER BY id LIMIT 2', ['round' => LeagueFixture::round('b', 'competitive', 1)]);
        self::assertCount(2, $teams);
        $this->database->executeStatement("UPDATE competition_team SET result_line_up = 'one_missing' WHERE id = :id", ['id' => $teams[0]]);
        $this->database->executeStatement("UPDATE competition_team SET result_line_up = 'substitute' WHERE id = :id", ['id' => $teams[1]]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $this->browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        $table = $page->filter('table.mng-table--marks')->first();
        self::assertGreaterThan(0, $table->filter('td.is-week .mng-cell-marks [data-league-one-missing] i.bi-person-dash')->count());
        $lines = $page->filter('[data-league-legend] [data-league-legend-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-league-legend-line'));
        self::assertContains('one_missing', $lines);
        self::assertContains('substitute', $lines);
        self::assertStringContainsString('one of the pair was missing', $page->filter('[data-league-legend-line="one_missing"]')->first()->text());
    }

    public function testPublishingAndHiding(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::RIVERBEND);
        self::assertSelectorExists('[data-league-publish-explainer]');

        $this->browser->submit($page->filter('[data-league-publish-button]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertTrue($this->database->fetchOne('SELECT published_at IS NOT NULL FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));

        $page = $this->browser->request('GET', self::RIVERBEND);
        $this->browser->submit($page->filter('[data-league-publish-button]')->form());
        self::assertResponseStatusCodeSame(303);
        self::assertFalse($this->database->fetchOne('SELECT published_at IS NOT NULL FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testPublishingNamesTheEventsThatStayHidden(): void
    {
        $this->database->executeStatement('UPDATE league SET published_at = NULL WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $question = (string) $this->browser->request('GET', self::PAIRS)->filter('[data-league-publish-button]')->closest('[data-mng-confirm-text]')?->attr('data-mng-confirm-text');
        self::assertStringContainsString('team names, week dates and the table', $question);
        self::assertStringNotContainsString('stays hidden', $question);

        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => LeagueFixture::VENUE_B]);
        $question = (string) $this->browser->request('GET', self::PAIRS)->filter('[data-league-publish-button]')->closest('[data-mng-confirm-text]')?->attr('data-mng-confirm-text');
        self::assertStringContainsString('“' . LeagueFixture::VENUE_B_NAME . '” stays hidden until you publish it.', $question);
    }

    public function testPublishingNeverNamesADraftOfSomebodyElse(): void
    {
        // A Brookfield draft night in the Riverbend league: its organiser edits both, the Riverbend maintainer only the league
        $weekId = Uuid::uuid7()->toString();
        $this->database->insert('league_week', ['id' => $weekId, 'position' => 1, 'league_id' => LeagueFixture::LEAGUE_RIVERBEND]);
        $this->database->insert('league_week_round', ['id' => Uuid::uuid7()->toString(), 'week_id' => $weekId, 'round_id' => LeagueFixture::round('b', 'relaxed', 1)]);
        $this->database->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => LeagueFixture::VENUE_B]);

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $this->browser->request('GET', self::RIVERBEND . '/settings');
        self::assertStringContainsString(LeagueFixture::VENUE_B_NAME . '” stays hidden', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        foreach (['', '/settings', '/teams', '/divisions'] as $page) {
            $this->browser->request('GET', self::RIVERBEND . $page);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-league-publish-button]');
            self::assertStringNotContainsString(LeagueFixture::VENUE_B_NAME, (string) $this->browser->getResponse()->getContent(), $page);
        }
    }

    public function testTheDeleteQuestionCountsWhatGoes(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $text = $this->browser->request('GET', self::PAIRS . '/settings')->filter('[data-league-delete] summary')->attr('data-mng-confirm-text');
        $weeks = $this->number('SELECT COUNT(*) FROM league_week WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $teams = $this->number('SELECT COUNT(*) FROM league_entrant WHERE league_id = :id AND removed_at IS NULL', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        // A pairs league counts pairs (as its public page does)
        self::assertStringStartsWith(sprintf('Deleted with it: %d weeks, %d pairs', $weeks, $teams), (string) $text);
    }

    public function testDeletingALeague(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::RIVERBEND . '/settings');
        $this->browser->submit($page->filter('[data-league-delete-confirm]')->form());

        self::assertResponseRedirects('/en/my-leagues', 303);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testAMaintainerOfTheHomeCannotDeleteTheLeague(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('GET', self::RIVERBEND . '/settings');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-league-danger-zone]');
        self::assertSelectorNotExists('[data-league-delete-confirm]');
        self::assertSelectorTextContains('[data-league-delete-owner-only]', OrganizationFixture::ORGANIZATION_RIVERBEND_NAME);

        $this->browser->request('POST', self::RIVERBEND . '/delete', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testAnAdminDeletesALeague(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', self::RIVERBEND . '/settings');
        self::assertSelectorNotExists('[data-league-delete-owner-only]');
        $this->browser->submit($page->filter('[data-league-delete-confirm]')->form());

        self::assertResponseRedirects('/en/my-leagues', 303);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testAWrongTokenDeletesNothing(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $this->browser->request('POST', self::RIVERBEND . '/delete', ['_token' => 'wrong']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    /**
     * The league's logo lives on its series (docs/features/leagues/README.md "Logo"); a league in an organization has
     * none of its own - a locked row says its organization's shows
     */
    public function testTheSettingsChangeTheLogoOfTheLeaguesSeries(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $page = $this->browser->request('GET', self::RIVERBEND . '/settings');
        self::assertCount(0, $page->filter('[data-league-settings-logo] input[type=file]'));
        self::assertSelectorExists('[data-league-settings-logo]');
        // Its organization's page is one tap away for its team
        self::assertCount(1, $page->filter('[data-league-settings-logo] a[href$="/edit-organization/' . OrganizationFixture::ORGANIZATION_RIVERBEND . '"]'));

        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertCount(1, $page->filter('[data-league-settings-logo] input[type=file]'));

        $form = $page->filter('[data-league-settings-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $path = sys_get_temp_dir() . '/' . uniqid('league-logo-', true) . '.png';
        $image = imagecreatetruecolor(120, 120);
        assert($image !== false);
        imagepng($image, $path);
        $field = $form[$name . '[logo]'];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($path);
        $this->browser->submit($form);
        @unlink($path);

        self::assertResponseStatusCodeSame(303);
        $logo = $this->database->fetchOne('SELECT logo FROM competition_series WHERE id = :id', ['id' => LeagueFixture::SERIES_BROOKFIELD]);
        self::assertIsString($logo);
        self::assertStringStartsWith('competitions/' . LeagueFixture::SERIES_BROOKFIELD . '-', $logo);
    }

    public function testTheSettingsGiveTheLeaguesLogoBackToItsOrganization(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $this->database->executeStatement("UPDATE organization SET logo = 'organizations/riverbend-logo.png' WHERE id = :id", ['id' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        $this->database->executeStatement("UPDATE competition_series SET logo = 'competitions/brookfield-logo.png', organization_id = :organization WHERE id = :id", ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => LeagueFixture::SERIES_BROOKFIELD]);

        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertSelectorTextContains('[data-league-settings-logo] [data-logo-use-inherited]', 'Use the logo of ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME . ' instead');
        // The row names the series whose logo it is, with a thumbnail; ticked, saving removes it
        $seriesName = $this->database->fetchOne('SELECT name FROM competition_series WHERE id = :id', ['id' => LeagueFixture::SERIES_BROOKFIELD]);
        self::assertIsString($seriesName);
        self::assertSelectorTextContains('[data-league-settings-logo] .mng-setting-value', 'Logo of ' . $seriesName);
        self::assertSelectorExists('[data-league-settings-logo] .mng-setting-value [data-setting-logo]');
        self::assertSelectorTextContains('[data-league-settings-logo] [data-logo-remove-help]', 'Saving removes the logo of ' . $seriesName);

        $form = $page->filter('[data-league-settings-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $remove = $form[$name . '[removeLogo]'];
        self::assertInstanceOf(ChoiceFormField::class, $remove);
        $remove->tick();
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertNull($this->database->fetchOne('SELECT logo FROM competition_series WHERE id = :id', ['id' => LeagueFixture::SERIES_BROOKFIELD]));
    }

    public function testTheSettingsSaveTheRulesOfEveryFamily(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertResponseIsSuccessful();

        // Every registered strategy of every family is offered (J20)
        $families = self::getContainer()->get(LeagueRuleFamilies::class);
        foreach ([...LeagueRuleFamilies::SINGLE, ...LeagueRuleFamilies::LISTS] as $family) {
            foreach ($families->strategies($family) as $strategy) {
                $selector = LeagueRuleFamilies::isList($family)
                    ? sprintf('input[name$="[rules][%s][%s][on]"]', $family, $strategy->key())
                    : sprintf('input[name$="[rules][%s][key]"][value="%s"]', $family, $strategy->key());
                self::assertCount(1, $page->filter($selector), $selector);
            }
        }

        $form = $page->filter('[data-league-settings-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $form[$name . '[name]'] = 'Brookfield Thaw Pairs League';
        $form[$name . '[rules][penaltySecondsPerPiece]'] = '7';
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(303);
        $row = $this->database->fetchAssociative('SELECT name, rules FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsArray($row);
        self::assertSame('Brookfield Thaw Pairs League', $row['name']);
        self::assertIsString($row['rules']);
        $rules = json_decode($row['rules'], true);
        self::assertIsArray($rules);
        self::assertSame(7, $rules['penaltySecondsPerPiece'] ?? null);
    }

    public function testTheRulesAreToldInWordsBeforeTheyAreSaved(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $form = $this->browser->request('GET', self::PAIRS . '/settings')->filter('[data-league-settings-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $before = $this->database->fetchOne('SELECT rules FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $form[$name . '[rules][penaltySecondsPerPiece]'] = '7';

        $this->browser->request('POST', $form->getUri(), $form->getPhpValues(), server: ['HTTP_' . strtoupper(str_replace('-', '_', ManageLeagueSettingsController::RULES_IN_WORDS_HEADER)) => '1']);

        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        self::assertNotEmpty($answer['lines'] ?? null);
        self::assertSame($before, $this->database->fetchOne('SELECT rules FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
    }

    public function testAParamOutOfBoundsIsMarkedOnItsField(): void
    {
        $families = self::getContainer()->get(LeagueRuleFamilies::class);
        // The first strategy of a single family with a bounded whole-number param - found, not named (J20)
        $target = null;
        foreach (LeagueRuleFamilies::SINGLE as $family) {
            foreach ($families->strategies($family) as $strategy) {
                foreach ($strategy->paramsSchema() as $param) {
                    if ($target === null && $param->type === LeagueRuleParam::INT) {
                        $target = [$family, $strategy->key(), $param];
                    }
                }
            }
        }
        self::assertNotNull($target);
        [$family, $key, $param] = $target;

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        $form = $page->filter('[data-league-settings-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $form[sprintf('%s[rules][%s][key]', $name, $family)] = $key;
        $form[sprintf('%s[rules][%s][params][%s][%s]', $name, $family, $key, $param->name)] = (string) ($param->max + 1);
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-league-settings]', sprintf('from %d to %d', $param->min, $param->max));
    }

    public function testARefusedRareRuleOpensMoreOptionsAndKeepsWhatWasTyped(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertCount(1, $page->filter('#rules-more:not([open])'));

        $form = $page->filter('[data-league-settings-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $form[$name . '[rules][penaltySecondsPerPiece]'] = '99999';
        $page = $this->browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        $more = $page->filter('#rules-more[open]');
        self::assertCount(1, $more);
        self::assertSame('99999', $more->filter('[name$="[penaltySecondsPerPiece]"]')->attr('value'));
    }

    public function testStoredRulesNoStrategyTakesAreShownAsWarningsAndThePageStillOpens(): void
    {
        $this->database->executeStatement(
            <<<SQL
UPDATE league SET rules = jsonb_set(jsonb_set(jsonb_set(rules, '{scoring}', '{"key": "no_such_mode", "params": {}}'), '{v}', '99'), '{count}', jsonb_set(rules->'count', '{params,zz_no_such_param}', '1')) WHERE id = :id
SQL,
            ['id' => LeagueFixture::LEAGUE_PAIRS],
        );

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-league-warning="unknown_rule"]');
        self::assertSelectorExists('[data-league-warning="rules_newer_version"]');
        self::assertSelectorExists('[data-league-warning="rule_param_dropped"]');

        $this->browser->request('GET', self::PAIRS);
        self::assertResponseIsSuccessful();
    }

    public function testSavingDivisions(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::RIVERBEND . '/divisions');
        $form = $page->filter('[data-league-list-save="divisions"]')->form();
        $form['items[0][name]'] = 'Open';
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('Open', $this->database->fetchOne('SELECT name FROM league_division WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testTheFirstDivisionSaysWhereTheNightsWentAndHowToPutThemBack(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $this->database->executeStatement('UPDATE league_week_round SET league_division_id = NULL');
        $this->database->executeStatement('UPDATE league_entrant SET division_id = NULL WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $this->database->executeStatement('DELETE FROM league_division WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $nights = $this->number('SELECT COUNT(DISTINCT r.round_id) FROM league_week_round r INNER JOIN league_week w ON w.id = r.week_id WHERE w.league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertGreaterThan(1, $nights);

        $form = $this->browser->request('GET', self::PAIRS . '/divisions')->filter('[data-league-list-save="divisions"]')->form();
        $form['items[0][name]'] = 'Competitive';
        $page = $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        $this->browser->submit($page->filter('[data-league-divisions-confirm]')->form());

        // Two venues = two events: the weeks page offers each
        $told = $this->browser->followRedirect()->filter('[data-league-told]');
        self::assertStringContainsString('Competitive is added.', $told->text());
        self::assertStringContainsString($nights . ' nights are out of their weeks now', $told->text());
        self::assertSame(self::PAIRS . '/weeks', $told->filter('a')->attr('href'));

        $overview = $this->browser->request('GET', self::PAIRS)->filter('[data-league-nights-in-no-week]');
        self::assertStringContainsString('of your events are in no week', $overview->text());
        self::assertSame(self::PAIRS . '/weeks', $overview->filter('a')->attr('href'));

        // ... which says the same at its top, with a way to each event's nights
        $notice = $this->browser->request('GET', self::PAIRS . '/weeks')->filter('[data-league-nights-in-no-week]');
        self::assertStringContainsString($nights . ' nights of your events are in no week', $notice->text());
        self::assertEqualsCanonicalizing(
            array_map(static fn (string $event): string => self::PAIRS . '/add-nights?competition=' . $event, [LeagueFixture::VENUE_A, LeagueFixture::VENUE_B]),
            $notice->filter('a')->extract(['href']),
        );
        self::assertMatchesRegularExpression('/Put back \d+ nights of ' . LeagueFixture::VENUE_A_NAME . '/', $notice->text());

        // The other event's nights are in another league's week: the ones left are of one event, so straight to them
        $weekId = Uuid::uuid7()->toString();
        $this->database->insert('league_week', ['id' => $weekId, 'position' => 1, 'league_id' => LeagueFixture::LEAGUE_QUIET_PINES]);
        $this->database->executeStatement('INSERT INTO league_week_round (id, week_id, round_id) SELECT gen_uuid_v7(), :week, id FROM competition_round WHERE competition_id = :event', ['week' => $weekId, 'event' => LeagueFixture::VENUE_B]);
        $overview = $this->browser->request('GET', self::PAIRS)->filter('[data-league-nights-in-no-week]');
        self::assertSame(self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_A, $overview->filter('a')->attr('href'));
        $notice = $this->browser->request('GET', self::PAIRS . '/weeks')->filter('[data-league-nights-in-no-week]');
        self::assertSame([self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_A], $notice->filter('a')->extract(['href']));

        // One night back in a week: the page is about its weeks again
        $this->database->executeStatement(
            'INSERT INTO league_week_round (id, week_id, round_id, league_division_id) SELECT gen_uuid_v7(), (SELECT id FROM league_week WHERE league_id = :league ORDER BY position LIMIT 1), :round, (SELECT id FROM league_division WHERE league_id = :league LIMIT 1)',
            ['league' => LeagueFixture::LEAGUE_PAIRS, 'round' => LeagueFixture::round('a', 'competitive', 1)],
        );
        self::assertCount(0, $this->browser->request('GET', self::PAIRS . '/weeks')->filter('[data-league-nights-in-no-week]'));
    }

    public function testTwoDivisionsOfOneNameAreNamedAsDivisions(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $form = $this->browser->request('GET', self::PAIRS . '/divisions')->filter('[data-league-list-save="divisions"]')->form();
        $form['items[1][name]'] = LeagueFixture::DIVISION_COMPETITIVE_NAME;
        $page = $this->browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Two divisions have the same name.', $page->filter('main')->text());
    }

    public function testSavingSides(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/divisions');
        $form = $page->filter('[data-league-list-save="sides"]')->form();
        $form['items[1][name]'] = 'Southside';
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('Southside', $this->database->fetchOne('SELECT name FROM league_group WHERE id = :id', ['id' => LeagueFixture::LEAGUE_GROUP_SOUTH]));
    }

    public function testClearingDivisionsInUseAsksFirstThenNamesThePeopleItUnlinked(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/divisions');
        $form = $page->filter('[data-league-list-save="divisions"]')->form();
        $form['items[0][name]'] = '';
        $form['items[1][name]'] = '';
        $page = $this->browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('[data-league-divisions-in-use]');

        // The question keeps what was asked for; its answer is the button that says yes
        $this->browser->submit($page->filter('[data-league-divisions-confirm]')->form());

        self::assertResponseStatusCodeSame(303);
        $this->browser->followRedirect();
        // Sam plays for Sky Pieces (Competitive, substitute) and Tea and Tiles (Relaxed) - one link goes
        self::assertSelectorTextContains('[data-flash="warning"]', 'Sam Stand-in');
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league_division WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
    }

    public function testTeamsWithoutADivisionAreNamedOnEveryPage(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS);
        self::assertCount(0, $page->filter('[data-league-warning="no_division"]'));

        // The question before a division goes says it already - with another division left
        $page = $this->browser->request('GET', self::PAIRS . '/divisions');
        $form = $page->filter('[data-league-list-save="divisions"]')->form();
        $form['items[1][name]'] = '';
        $page = $this->browser->submit($form);
        self::assertStringContainsString('3 teams stay in the league, without a division. They are in no table until you give them a division.', $page->filter('[data-league-divisions-in-use]')->text());
        $this->browser->submit($page->filter('[data-league-divisions-confirm]')->form());
        self::assertResponseStatusCodeSame(303);

        $said = '3 teams have no division - they are in no table.';
        $problem = $this->browser->request('GET', self::PAIRS)->filter('[data-league-warning="no_division"]');
        self::assertStringContainsString($said, $problem->text());
        self::assertStringEndsWith('/teams#no-division', (string) $problem->filter('a')->attr('href'));

        $page = $this->browser->request('GET', self::PAIRS . '/teams');
        self::assertStringContainsString($said, $page->filter('[data-league-no-division]')->text());
        self::assertStringContainsString('3', $page->filter('button#no-division')->text());
        self::assertCount(3, $page->filter('[data-organizer-filter-tags~="no-division"] .label-pill--you'));

        // Visitors are told the teams they can find in a table
        $page = $this->browser->request('GET', '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG);
        self::assertStringContainsString('5 pairs', $page->filter('[data-league-fact="teams"]')->text());
    }

    public function testTheWayBackFromCreatingANightKeepsWhatWasChosen(): void
    {
        $week = $this->database->fetchOne('SELECT id FROM league_week WHERE league_id = :id ORDER BY position LIMIT 1', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsString($week);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks?add=' . $week . '&add_place=Back+room&add_divisions[]=not-one');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-league-week-add][open]'));
        self::assertSame('Back room', $page->filter(sprintf('#add-%s [data-league-week-add-place]', $week))->attr('value'));
    }

    public function testTheWeeksPageSavesWhatItShowsUnchanged(): void
    {
        $before = $this->weekRounds(LeagueFixture::LEAGUE_PAIRS);
        $startsBefore = $this->database->fetchAllKeyValue('SELECT id::text, starts_at FROM competition_round ORDER BY id');
        self::assertNotSame([], $before);

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        $this->browser->submit($page->filter('[data-league-weeks-save]')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertSame($before, $this->weekRounds(LeagueFixture::LEAGUE_PAIRS));
        // Every night's date and time rode along unchanged: no round was written
        self::assertSame($startsBefore, $this->database->fetchAllKeyValue('SELECT id::text, starts_at FROM competition_round ORDER BY id'));
    }

    public function testANightsDateAndStartTimeAreChangedOnTheWeeksPage(): void
    {
        $roundId = LeagueFixture::round('a', 'competitive', 1);
        $night = sprintf('[data-league-week-round="%s"]', $roundId);
        $weekBefore = $this->weekOf($roundId);
        $startBefore = $this->database->fetchOne('SELECT starts_at FROM competition_round WHERE id = :id', ['id' => $roundId]);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        $form = $page->filter('[data-league-weeks-save]')->form();
        $dayField = (string) $page->filter($night . ' [data-league-week-round-day]')->attr('name');
        $timeField = (string) $page->filter($night . ' [data-league-week-round-time]')->attr('name');
        // Shown as the round has it, in its own zone
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $page->filter($night . ' [data-league-week-round-day]')->attr('value'));

        // An emptied date is asked again, not silently kept
        $form[$dayField] = '';
        $form[$timeField] = '19:00';
        $emptied = $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        // Said at the field, the field marked
        self::assertSame('Pick the date from the calendar.', $emptied->filter($night . ' [data-league-week-round-error]')->text());
        self::assertStringContainsString('is-invalid', (string) $emptied->filter($night . ' [data-league-week-round-day]')->attr('class'));
        self::assertSame($startBefore, $this->database->fetchOne('SELECT starts_at FROM competition_round WHERE id = :id', ['id' => $roundId]));

        // A time that cannot be read: nothing saved, said on the night, what was typed stays
        $form = $emptied->filter('[data-league-weeks-save]')->form();
        $form[$dayField] = '2027-01-14';
        $form[$timeField] = '25:99';
        $refused = $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Type the start time like 18:00 or 6 pm.', $refused->filter($night . ' [data-league-week-round-error]')->text());
        self::assertSame('25:99', $refused->filter($night . ' [data-league-week-round-time]')->attr('value'));
        self::assertStringContainsString('is-invalid', (string) $refused->filter($night . ' [data-league-week-round-time]')->attr('class'));
        // The help says what the field reads, as the refusal does
        self::assertStringContainsString('For example 18:00 or 6 pm', $refused->filter($night . ' [data-start-time-hint-help]')->text());
        self::assertSame('2027-01-14', $refused->filter($night . ' [data-league-week-round-day]')->attr('value'));
        // A date outside the night's week and its event's days is said before saving (the page shown again says it too)
        self::assertCount(0, $refused->filter($night . ' [data-league-night-outside="week"][hidden]'));
        self::assertStringContainsString('the night still counts for Week 1', $refused->filter($night . ' [data-league-night-outside="week"]')->text());
        self::assertCount(0, $refused->filter($night . ' [data-league-night-outside="event"][hidden]'));
        self::assertCount(1, $page->filter($night . ' [data-league-night-outside="week"][hidden]'));
        // The rest of its evening moves along unless unticked: the relaxed division's night at the same place that day
        $relaxed = LeagueFixture::round('a', 'relaxed', 1);
        $relaxedBefore = $this->database->fetchOne("SELECT to_char((starts_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Chicago', 'HH24:MI') FROM competition_round WHERE id = :id", ['id' => $relaxed]);
        self::assertNotNull($refused->filter(sprintf('%s [data-league-week-round-also-move="%s"] input', $night, $relaxed))->attr('checked'));
        self::assertSame($startBefore, $this->database->fetchOne('SELECT starts_at FROM competition_round WHERE id = :id', ['id' => $roundId]));

        // "6:30 pm" on another day: the round's start moves, the night stays in its week
        $form = $refused->filter('[data-league-weeks-save]')->form();
        $form[$timeField] = '6:30 pm';
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        self::assertTrue($this->database->fetchOne('SELECT start_time_known FROM competition_round WHERE id = :id', ['id' => $roundId]));
        self::assertSame($weekBefore, $this->weekOf($roundId));
        $after = $this->browser->followRedirect();
        self::assertSame('2027-01-14', $after->filter($night . ' [data-league-week-round-day]')->attr('value'));
        self::assertSame('18:30', $after->filter($night . ' [data-league-week-round-time]')->attr('value'));
        // Each night named by its place and division
        self::assertStringContainsString(' Competitive is now on Thu, 14 Jan 2027, 18:30 (Chicago Time). ', $after->text());
        self::assertStringContainsString(' Relaxed is now on Thu, 14 Jan 2027, ', $after->text());
        self::assertSame(['2027-01-14', $relaxedBefore], $this->database->fetchNumeric("SELECT to_char((starts_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Chicago', 'YYYY-MM-DD'), to_char((starts_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Chicago', 'HH24:MI') FROM competition_round WHERE id = :id", ['id' => $relaxed]));

        // An emptied time: only the day is known (noon there) - the night is later in its week now, so another field.
        // With a secret puzzle on the night that would show it earlier: the night keeps its start and the page says so
        $timeField = (string) $after->filter($night . ' [data-league-week-round-time]')->attr('name');
        $this->copyRoundPuzzle(LeagueFixture::round('a', 'competitive', 2), $roundId);
        $this->database->executeStatement("UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely' WHERE round_id = :id", ['id' => $roundId]);
        $form = $after->filter('[data-league-weeks-save]')->form();
        $form[$timeField] = '';
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        self::assertStringContainsString('keeps its date: the new one would show its secret puzzle earlier', $this->browser->followRedirect()->text());
        self::assertTrue($this->database->fetchOne('SELECT start_time_known FROM competition_round WHERE id = :id', ['id' => $roundId]));

        $this->database->executeStatement('UPDATE competition_round_puzzle SET hide_until_round_starts = false WHERE round_id = :id', ['id' => $roundId]);
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        self::assertFalse($this->database->fetchOne('SELECT start_time_known FROM competition_round WHERE id = :id', ['id' => $roundId]));
    }

    public function testWeeksChangedMeanwhileAnswer409(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        $form = $page->filter('[data-league-weeks-save]')->form();
        $form['version'] = 'stale';
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(409);
    }

    public function testRemovingANightFromAWeek(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        $remove = $page->filter(sprintf('[data-league-week-round="%s"] [data-league-week-round-remove]', LeagueFixture::ROUND_A_MAKE_UP_3));
        // The question names the night before it goes
        self::assertStringContainsString(LeagueFixture::VENUE_A_NAME, (string) $remove->attr('data-mng-confirm'));
        $this->browser->submit($remove->form());

        self::assertResponseStatusCodeSame(303);
        self::assertNotContains(LeagueFixture::ROUND_A_MAKE_UP_3, array_column($this->weekRounds(LeagueFixture::LEAGUE_PAIRS), 'round_id'));
    }

    public function testANightMovedOutOfAWeekRemovedInTheSameSaveStaysInTheLeague(): void
    {
        [$values, $removed, $kept] = $this->twoWeeks();
        $keptId = $values['weeks'][$kept]['id'];
        $moved = $values['weeks'][$removed]['rounds'][0]['roundId'];
        $gone = $values['weeks'][$removed]['rounds'][1]['roundId'];
        $values['weeks'][$removed]['rounds'][0]['week'] = (string) $kept;
        $values['weeks'][$removed]['remove'] = '1';
        $this->browser->request('POST', self::PAIRS . '/weeks', $values);
        self::assertResponseStatusCodeSame(303);

        $roundIds = array_column($this->weekRounds(LeagueFixture::LEAGUE_PAIRS), 'round_id');
        self::assertContains($moved, $roundIds);
        self::assertNotContains($gone, $roundIds);
        self::assertSame($keptId, $this->weekOf($moved));

        // Both things are told
        $page = $this->browser->followRedirect();
        // The unnamed weeks after it have moved up - the date says which one it is
        self::assertMatchesRegularExpression('/Week 1 is removed from the league\. [^.]+ is now in Week 1, from \w{3} [^.]+\./', $page->text());
    }

    public function testANightMovedIntoAWeekRemovedInTheSameSaveStaysInItsOwnWeek(): void
    {
        [$values, $removed, $kept] = $this->twoWeeks();
        $keptId = $values['weeks'][$kept]['id'];
        $roundId = $values['weeks'][$kept]['rounds'][0]['roundId'];
        $values['weeks'][$kept]['rounds'][0]['week'] = (string) $removed;
        $values['weeks'][$removed]['remove'] = '1';
        $this->browser->request('POST', self::PAIRS . '/weeks', $values);
        self::assertResponseStatusCodeSame(303);

        self::assertSame($keptId, $this->weekOf($roundId));
    }

    public function testANightSharedByDivisionsIsOneRowAndMovesWhole(): void
    {
        $roundId = LeagueFixture::round('a', 'competitive', 2);
        $night = sprintf('[data-league-week-round="%s"]', $roundId);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        $form = $page->filter('[data-league-weeks-save]')->form();
        $values = $form->getPhpValues();
        $name = (string) $page->filter($night . ' input[type="checkbox"]')->attr('name');
        self::assertSame(1, preg_match('/^weeks\[(\d+)]\[rounds]\[(\d+)]/', $name, $at));
        $values = array_replace_recursive($values, ['weeks' => [$at[1] => ['rounds' => [$at[2] => [
            'divisionIds' => [LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, LeagueFixture::LEAGUE_DIVISION_RELAXED],
            'week' => '3',
        ]]]]]);
        $this->browser->request('POST', self::PAIRS . '/weeks', $values);
        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);

        $rows = array_values(array_filter($this->weekRounds(LeagueFixture::LEAGUE_PAIRS), static fn (array $row): bool => $row['round_id'] === $roundId));
        self::assertSame([LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, LeagueFixture::LEAGUE_DIVISION_RELAXED], array_column($rows, 'division_id'));
        self::assertSame([LeagueFixture::week(4)], array_values(array_unique(array_column($rows, 'week_id'))));

        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        self::assertCount(1, $page->filter($night));
        self::assertCount(1, $page->filter(sprintf('[data-league-week="%s"] %s', LeagueFixture::week(4), $night)));
        self::assertCount(2, $page->filter($night . ' input[name$="[divisionIds][]"][checked]'));
    }

    public function testANightOfSomebodyElsesEventTellsNothingOfItsResults(): void
    {
        // A night of the Brookfield series in the Riverbend league, read by who manages Riverbend only
        $roundId = LeagueFixture::round('a', 'competitive', 1);
        $weekId = Uuid::uuid7()->toString();
        $this->database->executeStatement("UPDATE league SET category = 'duo' WHERE id = :id", ['id' => LeagueFixture::LEAGUE_RIVERBEND]);
        $this->database->insert('league_week', ['id' => $weekId, 'league_id' => LeagueFixture::LEAGUE_RIVERBEND, 'position' => 1, 'counts' => 'true']);
        $this->database->insert('league_week_round', ['id' => Uuid::uuid7()->toString(), 'week_id' => $weekId, 'round_id' => $roundId, 'make_up' => 'false']);
        $this->database->insert('organization_maintainer', ['organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'player_id' => PlayerFixture::PLAYER_REGULAR]);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $page = $this->browser->request('GET', self::RIVERBEND . '/weeks');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter(sprintf('[data-league-week-round="%s"]', $roundId)));
        self::assertCount(0, $page->filter('[data-league-night-state], [data-league-enter-times], [data-league-results-desk]'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', self::RIVERBEND . '/weeks');
        self::assertCount(1, $page->filter('[data-league-night-state="published"]'));
    }

    public function testAddingANewNightOfAnEventToTheLeague(): void
    {
        $roundId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: LeagueFixture::VENUE_A,
            name: 'Week 6 · Competitive',
            minutesLimit: 90,
            startsAt: TestClock::now()->modify('+2 days 19:00'),
            timezone: 'UTC',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Duo,
        ));

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_A);
        self::assertResponseIsSuccessful();
        // Only the night the league does not hold yet
        self::assertCount(1, $page->filter('[data-league-add-night]'));
        self::assertCount(1, $page->filter(sprintf('[data-league-add-night="%s"]', $roundId->toString())));

        $this->browser->submit($page->filter('[data-league-add-nights-save]')->form());
        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        self::assertContains($roundId->toString(), array_column($this->weekRounds(LeagueFixture::LEAGUE_PAIRS), 'round_id'));
    }

    public function testAddingANightAsTheMakeUpOfAChosenWeek(): void
    {
        $roundId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: LeagueFixture::VENUE_B,
            name: 'Week 3 make-up · Competitive',
            minutesLimit: 90,
            startsAt: TestClock::now()->modify('-1 day 19:00'),
            timezone: 'UTC',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Duo,
        ));

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_B);
        $form = $page->filter('[data-league-add-nights-save]')->form();
        $name = 'nights[' . $roundId->toString() . ']';
        $form[$name . '[weekId]'] = LeagueFixture::week(3);
        $form[$name . '[divisionId]'] = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
        $this->tick($form, $name . '[makeUp]');
        $this->browser->submit($form);

        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        $added = array_values(array_filter($this->weekRounds(LeagueFixture::LEAGUE_PAIRS), static fn (array $row): bool => $row['round_id'] === $roundId->toString()));
        self::assertCount(1, $added);
        self::assertSame(LeagueFixture::week(3), $added[0]['week_id']);
        self::assertTrue($added[0]['make_up']);
    }

    public function testAnEventWithoutAHomeIsToldToGetOneFirst(): void
    {
        $competitionId = $this->database->fetchOne('SELECT id::text FROM competition WHERE series_id IS NULL AND organization_id IS NULL ORDER BY id LIMIT 1');
        self::assertIsString($competitionId);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $page = $this->browser->request('GET', '/en/new-league?competition=' . $competitionId);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-league-new-save]'));
        self::assertSelectorExists('a[href^="/en/edit-event/' . $competitionId . '"]');
    }

    public function testANightGetsTheDivisionItsNameSpeaksOfAndIsNotAddedWithoutOne(): void
    {
        $relaxed = $this->newNight('Week 9 · relaxed');
        $unnamed = $this->newNight('Spring evening');
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_A);
        $form = $page->filter('[data-league-add-nights-save]')->form();
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_RELAXED, $form->getValues()['nights[' . $relaxed . '][divisionId]'] ?? null);
        self::assertSame('', $form->getValues()['nights[' . $unnamed . '][divisionId]'] ?? null);

        $form['nights[' . $relaxed . '][weekId]'] = LeagueFixture::week(2);
        $before = $this->weekRounds(LeagueFixture::LEAGUE_PAIRS);
        $page = $this->browser->submit($form);

        // It says which night misses it, and nothing that was chosen is lost
        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->weekRounds(LeagueFixture::LEAGUE_PAIRS));
        $error = $page->filter('[data-league-add-nights-error]')->text();
        self::assertStringContainsString('Spring evening', $error);
        self::assertStringNotContainsString('Week 9', $error);
        self::assertCount(1, $page->filter('select.is-invalid'));
        $form = $page->filter('[data-league-add-nights-save]')->form();
        self::assertSame(LeagueFixture::week(2), $form->getValues()['nights[' . $relaxed . '][weekId]'] ?? null);

        $form['nights[' . $unnamed . '][divisionId]'] = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        self::assertCount(count($before) + 2, $this->weekRounds(LeagueFixture::LEAGUE_PAIRS));
    }

    public function testChooseForMeMakesANightWithAnEarlierWeeksPuzzleItsMakeUp(): void
    {
        $roundId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: LeagueFixture::VENUE_A,
            name: 'Week 2 make-up · Competitive',
            minutesLimit: 90,
            startsAt: TestClock::now()->modify('-11 days 19:00'),
            timezone: 'UTC',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Duo,
        ));
        // Week 2's puzzle (Competitive at both venues)
        $this->copyRoundPuzzle(LeagueFixture::round('a', 'competitive', 2), $roundId->toString());

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_A);
        $form = $page->filter('[data-league-add-nights-save]')->form();
        $form['nights[' . $roundId->toString() . '][divisionId]'] = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
        // weekId stays "Choose for me"
        $this->browser->submit($form);

        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        $added = array_values(array_filter($this->weekRounds(LeagueFixture::LEAGUE_PAIRS), static fn (array $row): bool => $row['round_id'] === $roundId->toString()));
        self::assertCount(1, $added);
        self::assertSame(LeagueFixture::week(2), $added[0]['week_id']);
        self::assertTrue($added[0]['make_up']);

        // Said in the message, with the way to it
        $told = $this->browser->followRedirect()->filter('[data-league-told]');
        self::assertStringContainsString('1 of them as a make-up of Week 2.', $told->text());
        self::assertStringEndsWith('/weeks#night-' . $roundId->toString(), (string) $told->filter('a')->attr('href'));
        self::assertCount(1, $this->browser->getCrawler()->filter('#night-' . $roundId->toString()));
    }

    public function testAnEventOutsideTheHomeIsAddedByWhoEditsBoth(): void
    {
        // The Riverbend league (organization home) takes a Brookfield night - its organiser edits both
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', '/en/add-to-league/' . LeagueFixture::VENUE_A);
        self::assertCount(0, $page->filter(sprintf('[data-league-add-event-league="%s"]', LeagueFixture::LEAGUE_RIVERBEND)), 'A solo league takes no pairs night');

        $this->database->executeStatement("UPDATE league SET category = 'duo' WHERE id = :id", ['id' => LeagueFixture::LEAGUE_RIVERBEND]);
        $page = $this->browser->request('GET', '/en/add-to-league/' . LeagueFixture::VENUE_A);
        self::assertCount(1, $page->filter(sprintf('[data-league-add-event-league="%s"]', LeagueFixture::LEAGUE_RIVERBEND)));
        $page = $this->browser->request('GET', self::RIVERBEND . '/add-nights?competition=' . LeagueFixture::VENUE_A);
        self::assertResponseIsSuccessful();
        $form = $page->filter('[data-league-add-nights-save]')->form();
        $roundIds = $page->filter('[data-league-add-night]')->each(static fn (Crawler $row): string => (string) $row->attr('data-league-add-night'));
        foreach (array_slice($roundIds, 1) as $roundId) {
            $this->untick($form, 'nights[' . $roundId . '][add]');
        }
        $this->browser->submit($form);

        self::assertResponseRedirects(self::RIVERBEND . '/weeks', 303);
        self::assertCount(1, $this->weekRounds(LeagueFixture::LEAGUE_RIVERBEND));
    }

    public function testAMaintainerOfOneEventOnlyDoesNotManageTheLeague(): void
    {
        // COMPETITION_EDIT on one edition does not open LEAGUE_EDIT on its series' league
        $this->database->insert('competition_maintainer', ['competition_id' => LeagueFixture::VENUE_A, 'player_id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $page = $this->browser->request('GET', '/en/add-to-league/' . LeagueFixture::VENUE_A);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-league-add-event-league]'));

        $this->browser->request('GET', self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_A);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('GET', self::PAIRS);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnOrganizationMaintainerManagesItsLeagues(): void
    {
        $this->database->insert('organization_maintainer', ['organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'player_id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', self::RIVERBEND . '/settings');
        self::assertResponseIsSuccessful();
        $this->browser->request('GET', self::PAIRS);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * "Managed by": the people of the team the league belongs to, on its overview and its settings - with the way to that
     * team only for who may change it.
     */
    public function testALeagueSaysWhoManagesIt(): void
    {
        $this->database->executeStatement('INSERT INTO competition_series_maintainer (competition_series_id, player_id) VALUES (:series, :player)', ['series' => LeagueFixture::SERIES_BROOKFIELD, 'player' => PlayerFixture::PLAYER_REGULAR]);
        $codes = static fn (Crawler $page, string $kind): array => $page->filter('[data-league-managed-by="' . $kind . '"] [data-league-managed-by-person]')->each(static fn (Crawler $person): string => (string) $person->attr('data-league-managed-by-person'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', self::PAIRS . '/settings');
        $organiser = $this->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => self::ORGANISER]);
        $regular = $this->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertSame([$organiser, $regular], $codes($crawler, 'series'));
        self::assertCount(0, $crawler->filter('[data-league-managed-by="organization"]'));
        $change = $crawler->filter('[data-league-managed-by-change]');
        self::assertStringStartsWith('/en/edit-series/' . LeagueFixture::SERIES_BROOKFIELD . '?return=', (string) $change->attr('href'));
        self::assertStringEndsWith('#series-team', (string) $change->attr('href'));
        self::assertSame('Change organisers: ' . LeagueFixture::SERIES_BROOKFIELD_NAME, $change->text());

        // The way back, by the button and after the save
        $form = $this->browser->click($change->link());
        self::assertSame(self::PAIRS . '/settings#managed-by', $form->filter('a.web-back')->attr('href'));
        $this->browser->submit($form->filter('form.mng-form')->form());
        self::assertResponseRedirects(self::PAIRS . '/settings#managed-by');

        $line = $this->browser->request('GET', self::PAIRS)->filter('[data-league-managed-by-line]');
        self::assertStringStartsWith('Managed by ', $line->text());
        self::assertStringNotContainsString('more', $line->text());

        // In an organization: its team, an organization's people managing the leagues of its series too
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $riverbend = $codes($this->browser->request('GET', self::RIVERBEND . '/settings'), 'organization');
        self::assertSame($organiser, $riverbend[0]);
        self::assertCount(2, $riverbend);
        $this->database->executeStatement('UPDATE competition_series SET organization_id = :organization WHERE id = :series', ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'series' => LeagueFixture::SERIES_BROOKFIELD]);
        $crawler = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertSame([$organiser, $regular], $codes($crawler, 'series'));
        self::assertSame($riverbend, $codes($crawler, 'organization'));

        // On the series' team only: nothing leads to an organization they cannot change
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertCount(1, $crawler->filter('[data-league-managed-by-change]'));
        self::assertCount(0, $crawler->filter('[data-league-managed-by="organization"] [data-league-managed-by-change]'));
    }

    /**
     * An event's divisions are found from its league: every event of its nights with how many it has - an event the
     * viewer does not edit is not named.
     */
    public function testTheDivisionsPageLeadsToTheDivisionsOfItsEvents(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $links = static fn (Crawler $page): array => $page->filter('[data-league-event-own-divisions]')->each(static fn (Crawler $link): string => (string) $link->attr('data-league-event-own-divisions'));
        $crawler = $this->browser->request('GET', self::PAIRS . '/divisions');
        self::assertEqualsCanonicalizing([LeagueFixture::VENUE_A, LeagueFixture::VENUE_B], $links($crawler));
        self::assertStringContainsString('None - not needed for the league', $crawler->filter('[data-league-events-divisions]')->text());

        // A league that takes its divisions from the events needs them
        $rules = $this->database->fetchOne('SELECT rules FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsString($rules);
        $this->database->executeStatement("UPDATE league SET rules = (rules::jsonb || '{\"divisionsFrom\": \"event\"}'::jsonb)::json WHERE id = :id", ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $needed = $this->browser->request('GET', self::PAIRS . '/divisions')->filter('[data-league-events-divisions]')->text();
        self::assertStringContainsString('each event needs its divisions', $needed);
        self::assertStringNotContainsString('not needed', $needed);
        $this->database->executeStatement('UPDATE league SET rules = :rules WHERE id = :id', ['rules' => $rules, 'id' => LeagueFixture::LEAGUE_PAIRS]);

        $this->browser->click($crawler->filter('[data-league-event-own-divisions]')->first()->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-competition-divisions]');

        $this->database->executeStatement('UPDATE competition SET series_id = NULL, added_by_player_id = :other WHERE id = :venue', ['other' => PlayerFixture::PLAYER_REGULAR, 'venue' => LeagueFixture::VENUE_B]);
        $crawler = $this->browser->request('GET', self::PAIRS . '/divisions');
        self::assertSame([LeagueFixture::VENUE_A], $links($crawler));
        self::assertStringNotContainsString(LeagueFixture::VENUE_B_NAME, $crawler->filter('[data-league-events-divisions]')->text());
    }

    public function testARefereeManagesNoLeague(): void
    {
        $this->database->insert('competition_referee', ['id' => Uuid::uuid7()->toString(), 'added_at' => TestClock::now()->format('Y-m-d H:i:s'), 'competition_id' => LeagueFixture::VENUE_A, 'player_id' => PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $this->browser->request('GET', '/en/add-to-league/' . LeagueFixture::VENUE_A);
        self::assertResponseStatusCodeSame(403);
        $this->browser->request('GET', self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_A);
        self::assertResponseStatusCodeSame(403);
    }

    public function testARefusedWeeksSaveKeepsWhatWasTyped(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        $form = $page->filter('[data-league-weeks-save]')->form();
        $form['weeks[0][name]'] = 'Opening week';
        // A night that does not exist
        $form->disableValidation();
        $form['weeks[0][add][roundId]'] = '018d0060-0000-0000-0000-00000000fffe';
        $values = $form->getPhpValues();
        $page = $this->browser->request('POST', self::PAIRS . '/weeks', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Opening week', $page->filter('input[name="weeks[0][name]"]')->attr('value'));
    }

    public function testARefusedSaveTellsNothingOfAnotherOrganisersNight(): void
    {
        // PLAYER_WITH_FAVORITES edits the Riverbend league, not the Brookfield events
        $this->database->executeStatement("UPDATE league SET category = 'duo' WHERE id = :id", ['id' => LeagueFixture::LEAGUE_RIVERBEND]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $values = $this->browser->request('GET', self::RIVERBEND . '/weeks')->filter('[data-league-weeks-save]')->form()->getPhpValues();
        $values['weeks'] = [['id' => '', 'create' => '1', 'name' => 'First', 'startsOn' => '', 'counts' => '1', 'rounds' => [['roundId' => LeagueFixture::round('a', 'competitive', 1), 'divisionId' => '', 'place' => '']]]];

        $page = $this->browser->request('POST', self::RIVERBEND . '/weeks', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $page->filter('[data-league-week-round]'));
        self::assertCount(0, $page->filter('[data-league-week-round] .mng-day'));
        self::assertStringNotContainsString(LeagueFixture::VENUE_A_NAME, (string) $this->browser->getResponse()->getContent());
    }

    public function testANightWithoutADivisionIsShownOpenWithItsError(): void
    {
        $roundId = LeagueFixture::round('a', 'competitive', 2);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        self::assertCount(0, $page->filter('[data-league-week-round] details[open]'));

        foreach ($page->filter(sprintf('[data-league-week-round="%s"] input[name$="[divisionIds][]"][checked]', $roundId)) as $box) {
            self::assertInstanceOf(\DOMElement::class, $box);
            $box->removeAttribute('checked');
        }

        $page = $this->browser->submit($page->filter('[data-league-weeks-save]')->form());

        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $page->filter('[data-league-week-round] details[open]'));
        self::assertCount(1, $page->filter(sprintf('[data-league-week-round="%s"] details[open] [data-league-week-round-error]', $roundId)));
        self::assertSelectorExists('[data-organizer-edit-form-refused-value="true"]');
    }

    public function testAddingWithoutANightIsRefusedInItsPanelAndKeepsTheRest(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        $form = $page->filter('[data-league-weeks-save]')->form();
        $form['weeks[1][add][place]'] = 'Corner Café';
        $values = $form->getPhpValues();
        self::assertIsArray($values['weeks']);
        self::assertIsArray($values['weeks'][1]);
        self::assertIsArray($values['weeks'][1]['add']);
        $values['weeks'][1]['add']['go'] = '1';
        $page = $this->browser->request('POST', self::PAIRS . '/weeks', $values);

        self::assertResponseStatusCodeSame(422);
        $panel = $page->filter('[data-league-week-add][open]');
        self::assertCount(1, $panel);
        self::assertCount(1, $panel->filter('[data-league-week-add-error]'));
        self::assertSame('Corner Café', $panel->filter('[data-league-week-add-place]')->attr('value'));
        self::assertSame($panel->attr('id'), $page->filter('[data-league-manage]')->attr('data-organizer-landing-target-value'));
    }

    public function testANightIsOfferedOnceWithTheWeekItIsIn(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');

        $options = $page->filter('select[name="weeks[1][add][roundId]"] option')->each(static fn (Crawler $option): string => $option->text());
        self::assertNotEmpty($options);
        self::assertStringContainsString('already in Week 1', implode(' ', $options));
        self::assertStringContainsString('already in', $options[count($options) - 1]);
        // A new night is created in the league's category, and the way leads back to this panel
        $create = (string) $page->filter('[data-league-week-add] [data-league-make-up-add-night]')->first()->attr('href');
        self::assertStringContainsString('category=duo', $create);
        self::assertStringContainsString('return=', $create);
        $form = $this->browser->request('GET', $create);
        self::assertSelectorExists('select[name$="[category]"] option[value="duo"][selected], input[name$="[category]"][value="duo"][checked]');
        self::assertCount(1, $form->filter('a.web-back[href*="/weeks"]'));
    }

    public function testAPublishedLeagueUnderAHiddenHomeSaysItIsNotPublicYet(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_QUIET_PINES);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-league-publish-state="home-hidden"]');
    }

    public function testAnAdminIsToldTheListHoldsEveryLeague(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/my-leagues');
        self::assertSelectorExists('[data-league-list-admin]');

        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $this->browser->request('GET', '/en/my-leagues');
        self::assertSelectorNotExists('[data-league-list-admin]');
    }

    public function testAnEventOfAnotherOrganiserCannotBeAdded(): void
    {
        // PLAYER_WITH_FAVORITES edits the Riverbend league, not the Brookfield events
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->browser->request('GET', self::RIVERBEND . '/add-nights?competition=' . LeagueFixture::VENUE_A);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheAddToALeaguePageListsTheLeagueHoldingTheEventFirst(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', '/en/add-to-league/' . LeagueFixture::VENUE_A);
        self::assertResponseIsSuccessful();
        self::assertSame(LeagueFixture::LEAGUE_PAIRS, $page->filter('[data-league-add-event-league]')->first()->attr('data-league-add-event-league'));
    }

    public function testMyLeaguesListsTheLeaguesOfMyHomes(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $this->browser->request('GET', '/en/my-leagues');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', LeagueFixture::LEAGUE_PAIRS_NAME);

        $this->browser->request('GET', '/en/my-leagues?organization=' . OrganizationFixture::ORGANIZATION_RIVERBEND);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('main', LeagueFixture::LEAGUE_PAIRS_NAME);
    }

    public function testTheEntryLinks(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        $series = $this->browser->request('GET', '/en/manage-series/' . LeagueFixture::SERIES_BROOKFIELD);
        self::assertResponseIsSuccessful();
        self::assertSame('/en/my-leagues?series=' . LeagueFixture::SERIES_BROOKFIELD, $series->filter('[data-series-leagues-link]')->attr('href'));

        $hub = $this->browser->request('GET', '/en/manage-event-toolkit/' . LeagueFixture::VENUE_A);
        self::assertResponseIsSuccessful();
        self::assertSame('/en/add-to-league/' . LeagueFixture::VENUE_A, $hub->filter('[data-toolkit-leagues-link]')->attr('href'));

        $menu = $this->browser->request('GET', '/en/event-actions/competition/' . LeagueFixture::VENUE_A, server: ['HTTP_TURBO_FRAME' => 'event-manage-menu']);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $menu->filter(sprintf('a[href^="/en/add-to-league/%s"]', LeagueFixture::VENUE_A)));
    }

    /**
     * What the weeks page posts, the index of its first week (to remove) and of the second (to keep)
     *
     * @return array{array{weeks: array<int, array{id: string, remove?: string, rounds: array<int, array{roundId: string, week: string}>}>}, int, int}
     */
    private function twoWeeks(): array
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $page = $this->browser->request('GET', self::PAIRS . '/weeks');
        /** @var array{weeks: array<int, array{id: string, rounds: array<int, array{roundId: string, week: string}>}>} $values */
        $values = $page->filter('[data-league-weeks-save]')->form()->getPhpValues();
        $weeks = array_keys(array_filter($values['weeks'], static fn (array $week): bool => $week['id'] !== ''));

        return [$values, $weeks[0], $weeks[1]];
    }

    private function newNight(string $name): string
    {
        $roundId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: LeagueFixture::VENUE_A,
            name: $name,
            minutesLimit: 90,
            startsAt: TestClock::now()->modify('-1 day 19:00'),
            timezone: 'UTC',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Duo,
        ));

        return $roundId->toString();
    }

    private function weekOf(string $roundId): string
    {
        $weekId = $this->database->fetchOne('SELECT week_id::text FROM league_week_round WHERE round_id = :id', ['id' => $roundId]);
        self::assertIsString($weekId);

        return $weekId;
    }

    /**
     * @return list<array{week_id: string, round_id: string, division_id: null|string, make_up: bool}>
     */
    private function weekRounds(string $leagueId): array
    {
        /** @var list<array{week_id: string, round_id: string, division_id: null|string, make_up: bool}> */
        return $this->database->fetchAllAssociative(<<<SQL
SELECT lwr.week_id::text AS week_id, lwr.round_id::text AS round_id, lwr.league_division_id::text AS division_id, lwr.make_up
FROM league_week_round lwr
INNER JOIN league_week lw ON lw.id = lwr.week_id
WHERE lw.league_id = :id
ORDER BY lwr.week_id, lwr.round_id, lwr.league_division_id
SQL, ['id' => $leagueId]);
    }

    private function untick(Form $form, string $name): void
    {
        $field = $form->get($name);
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->untick();
    }

    private function copyRoundPuzzle(string $fromRoundId, string $toRoundId): void
    {
        /** @var list<string> $columns */
        $columns = $this->database->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name = 'competition_round_puzzle' ORDER BY ordinal_position");
        $select = array_map(static fn (string $column): string => match ($column) {
            'id' => ':id',
            'round_id' => ':roundId',
            default => $column,
        }, $columns);
        $this->database->executeStatement(
            sprintf('INSERT INTO competition_round_puzzle (%s) SELECT %s FROM competition_round_puzzle WHERE round_id = :fromRoundId LIMIT 1', implode(', ', $columns), implode(', ', $select)),
            ['id' => Uuid::uuid7()->toString(), 'roundId' => $toRoundId, 'fromRoundId' => $fromRoundId],
        );
    }

    private function tick(Form $form, string $name): void
    {
        $field = $form->get($name);
        self::assertInstanceOf(ChoiceFormField::class, $field);
        $field->tick();
    }

    /**
     * @param array<string, mixed> $params
     */
    private function number(string $sql, array $params = []): int
    {
        $value = $this->database->fetchOne($sql, $params);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}
