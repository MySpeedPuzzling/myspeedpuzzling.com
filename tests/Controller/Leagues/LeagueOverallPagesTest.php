<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\Controller\InternalApi\InternalApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * The overall table (docs/features/leagues/moving-divisions.md Part 3) on the pages: one more tab before or after the
 * divisions' (CSS tabs, its own ids - the divisions' keep theirs), named by the organiser, each value's division mark
 * under it, the tab row scrolling sideways on phones; on the page, the fragment and the embed; in the public JSON,
 * API v1 and the internal API; in the settings form from 2 divisions. The Brookfield pairs league has Competitive
 * (5 teams) and Relaxed (3 teams).
 */
final class LeagueOverallPagesTest extends WebTestCase
{
    use InternalApiRequests;

    private const string PAGE = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;
    private const string SETTINGS = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . '/settings';

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheOverallTabOnThePageTheFragmentAndTheEmbed(): void
    {
        $this->setOverall(['name' => 'Club <b>ranking</b>', 'position' => 'last']);

        foreach ([self::PAGE => 'league-division-', '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS => 'league-division-', '/embed/league/' . LeagueFixture::LEAGUE_PAIRS . '/en' => 'league-embed-division-'] as $url => $prefix) {
            $page = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $board = $page->filter('[data-league-board]');
            self::assertStringContainsString('lg-board--overall', (string) $board->attr('class'), $url);

            // Tabs: the divisions' first with their ids by position, the overall last; the first is chosen
            self::assertSame([$prefix . 'tab-1', $prefix . 'tab-2', $prefix . 'tab-overall'], $board->filter('[data-league-tab-input]')->each(static fn (Crawler $input): string => (string) $input->attr('id')), $url);
            self::assertNotNull($board->filter('#' . $prefix . 'tab-1')->attr('checked'), $url);
            $embed = str_starts_with($url, '/embed');
            // Three names, one of them long: one button with the list on our pages, in lines in the embed
            $labels = $board->filter($embed ? '[data-league-tab] .text-break' : '.lg-choice .action-list-words')->each(static fn (Crawler $label): string => $label->text());
            self::assertSame(['Competitive', 'Relaxed', 'Club <b>ranking</b>'], $labels, $url . ': the name is text, escaped');
            self::assertStringNotContainsString('<b>ranking</b>', (string) $this->browser->getResponse()->getContent());

            // The panel: every team of both divisions, desktop grid and phone rows, the marks under the values
            $panels = $board->filter('[data-league-table]');
            self::assertCount(3, $panels, $url);
            $overall = $panels->last();
            self::assertSame($prefix . 'overall', $overall->attr('id'), $url);
            self::assertNotNull($overall->attr('data-league-overall'), $url);
            self::assertCount(8, $overall->filter('[data-league-grid] [data-league-row]'), $url);
            self::assertCount(8, $overall->filter('[data-league-phone-rows] [data-league-phone-row]'), $url);
            // Nobody moved: each pair's usual division once after its name, no mark under the grid's values
            self::assertSame(['Competitive', 'Relaxed'], array_values(array_unique($overall->filter('[data-league-grid] [data-league-usual-division] [aria-hidden]')->each(static fn (Crawler $mark): string => $mark->text()))), $url);
            self::assertCount(0, $overall->filter('[data-league-grid] [data-league-division-mark]'), $url);
            self::assertCount(1, $overall->filter('[data-league-legend-line="usual"]'), $url);
            self::assertCount(0, $overall->filter('[data-league-legend-line="overall_mark"]'), $url);
            self::assertSame($embed ? 'Tables' : 'Divisions', $embed ? $board->filter('[data-league-divisions-label]')->text() : $board->filter('.lg-choice .dropdown-menu')->attr('aria-label'), $url);
            // No puzzles, sides or awards of its own; the division tables show no overall mark key
            self::assertCount(0, $overall->filter('[data-league-puzzles], [data-league-sides], [data-league-award]'), $url);
            self::assertCount(0, $panels->first()->filter('[data-league-legend-line="overall_mark"]'), $url);
        }

        // "How scoring works" and the chips say what the table is
        $page = $this->browser->request('GET', self::PAGE);
        self::assertStringContainsString('Club <b>ranking</b>: one more table with every result from every division', $page->filter('[data-league-overall]')->text());

        // First + no marks: its tab first and chosen, no marks, the divisions' ids unchanged
        $this->setOverall(['position' => 'first', 'marks' => false]);
        $page = $this->browser->request('GET', self::PAGE);
        self::assertSame(['league-division-tab-overall', 'league-division-tab-1', 'league-division-tab-2'], $page->filter('[data-league-tab-input]')->each(static fn (Crawler $input): string => (string) $input->attr('id')));
        self::assertNotNull($page->filter('#league-division-tab-overall')->attr('checked'));
        self::assertNull($page->filter('#league-division-tab-1')->attr('checked'));
        self::assertSame('Overall 8', $page->filter('[data-league-choice="overall"] .seg-switch-word')->text());
        $overall = $page->filter('[data-league-overall]');
        self::assertSame('league-division-overall', $page->filter('[data-league-table]')->first()->attr('id'));
        self::assertCount(0, $overall->filter('[data-league-division-mark], [data-league-usual-division], [data-league-legend-line="overall_mark"]'));

        // In Czech the default name is Czech
        $page = $this->browser->request('GET', '/ligy/' . LeagueFixture::LEAGUE_PAIRS_SLUG);
        self::assertResponseIsSuccessful();
        self::assertSame('Celkově 8', $page->filter('[data-league-choice="overall"] .seg-switch-word')->text());
    }

    public function testTheOrganisersOverviewHasTheOverallTableToo(): void
    {
        $this->setOverall(['name' => 'Club ranking', 'position' => 'last']);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $page = $this->browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        self::assertSame(['Competitive', 'Relaxed', 'Club ranking'], $page->filter('.mng-switch button')->each(static fn (Crawler $button): string => $button->text()));
        $overall = $page->filter('[data-league-table="overall"]');
        self::assertGreaterThan(5, $overall->filter('[data-league-row]')->count(), 'the pairs of both divisions');
        // The league's own word for who plays, and a missed week is a dash as on the public page
        self::assertSame('Pair', $overall->filter('[data-league-overview-who]')->text());
        self::assertStringContainsString('–', $overall->filter('td[data-league-cell="missed"]')->first()->text());
        self::assertCount(0, $overall->filter('[data-league-side-table], [data-league-award]'));
    }

    public function testTheJsonTheApisAndTheInternalApiTellTheOverallTable(): void
    {
        $this->setOverall(['name' => 'Club ranking', 'n' => 3]);

        $this->browser->request('GET', '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        $json = $this->decode();
        self::assertSame(['name' => 'Club ranking', 'position' => 'first', 'marks' => true], array_intersect_key(self::array($json['overall'] ?? null), ['name' => 1, 'position' => 1, 'marks' => 1]));
        $overall = self::array($json['overall']);
        self::assertArrayNotHasKey('division', $overall);
        self::assertCount(8, self::array($overall['rows'] ?? null));
        // Its own best 3 (dropped at the season's end, as the league's count rule says - the calculator test holds the numbers)
        self::assertSame(3, self::array(self::array(self::array(self::array($json['league'] ?? null)['rules'] ?? null)['overall'] ?? null)['params'] ?? null)['n'] ?? null);
        $divisions = [];
        foreach (self::array($overall['rows']) as $row) {
            foreach (self::array(self::array($row)['cells'] ?? null) as $cell) {
                $divisions[] = self::array($cell)['division'] ?? null;
            }
        }
        self::assertContains('Competitive', $divisions);
        self::assertContains('Relaxed', $divisions);

        // Internal API: the rule (its params) and the table in the standings
        $league = self::callInternalApi($this->browser, 'GET', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertEquals(['key' => 'all_results', 'params' => ['name' => 'Club ranking', 'n' => 3]], self::array(self::array($league['rules'] ?? null)['overall'] ?? null), 'as stored');
        $standings = self::callInternalApi($this->browser, 'GET', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS . '/standings');
        self::assertCount(8, self::array(self::array($standings['overall'] ?? null)['rows'] ?? null));

        // A wrong name is refused at its field; none takes it away
        $refused = self::callInternalApi($this->browser, 'PATCH', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS, ['rules' => ['overall' => ['key' => 'all_results', 'params' => ['name' => str_repeat('x', 41)]]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('overall.name', $refused['field'] ?? null);

        // API v1: the rule and the table, snake_case like the rest
        OAuth2TestHelper::addBearerToken($this->browser, OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        $v1 = $this->decode();
        self::assertSame('all_results', self::array(self::array(self::array($v1['rules'] ?? null)['overall'] ?? null))['key'] ?? null);
        $v1Overall = self::array($v1['overall'] ?? null);
        self::assertSame(['Club ranking', 'first', true, 5, 'seconds'], [$v1Overall['name'] ?? null, $v1Overall['position'] ?? null, $v1Overall['marks'] ?? null, $v1Overall['weeks_counting'] ?? null, $v1Overall['format'] ?? null]);
        self::assertCount(8, self::array($v1Overall['rows'] ?? null));

        // None: the keys are not there at all
        $patched = self::callInternalApi($this->browser, 'PATCH', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS, ['rules' => ['overall' => ['key' => 'none']]]);
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('overall', self::array($patched['rules'] ?? null));
        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        $v1 = $this->decode();
        self::assertArrayNotHasKey('overall', $v1);
        self::assertArrayNotHasKey('overall', self::array($v1['rules'] ?? null));
        $this->browser->getCookieJar()->clear();
        $this->browser->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->browser->request('GET', '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertArrayNotHasKey('overall', $this->decode());
    }

    /**
     * The club's rules as they are sent: half of the rounds for the overall, fewer rounds first, then the best results, then
     * the median time.
     */
    public function testTheInternalApiTakesTheMinimumAndTheTieOrder(): void
    {
        $url = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS;
        $rules = [
            'overall' => ['key' => 'all_results', 'params' => ['n' => 4, 'minWeeks' => 3]],
            'tieBreaks' => [['key' => 'fewest_weeks'], ['key' => 'countback'], ['key' => 'median_time']],
        ];
        $before = self::array(self::callInternalApi($this->browser, 'PATCH', $url, ['rules' => ['overall' => ['key' => 'all_results', 'params' => ['name' => 'Club table', 'position' => 'last', 'marks' => false]]]])['rules'] ?? null);
        $stored = self::array(self::callInternalApi($this->browser, 'PATCH', $url, ['rules' => $rules])['rules'] ?? null);
        self::assertResponseIsSuccessful();
        // Every other family stays; `overall` is replaced whole - a name or position not sent again is gone
        self::assertNotSame([], array_diff_key($before, $rules));
        self::assertSame(array_diff_key($before, $rules), array_diff_key($stored, $rules));
        self::assertSame(['name' => '', 'n' => 4, 'minWeeks' => 3, 'position' => 'first', 'marks' => true], self::array($stored['overall'] ?? null)['params'] ?? null);
        OAuth2TestHelper::addBearerToken($this->browser, OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertSame(3, self::array(self::array(self::array(self::array($this->decode()['rules'] ?? null)['overall'] ?? null))['params'] ?? null)['min_weeks'] ?? null);
        self::assertSame(3, self::array(self::array($stored['overall'] ?? null)['params'] ?? null)['minWeeks'] ?? null);
        self::assertSame(['fewest_weeks', 'countback', 'median_time'], array_column(self::array($stored['tieBreaks'] ?? null), 'key'));

        $refused = self::callInternalApi($this->browser, 'PATCH', $url, ['rules' => ['overall' => ['key' => 'all_results', 'params' => ['minWeeks' => 0]]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('overall.minWeeks', json_encode($refused, JSON_THROW_ON_ERROR));

        // Emptied = gone from every answer
        $rules['overall']['params']['minWeeks'] = null;
        self::callInternalApi($this->browser, 'PATCH', $url, ['rules' => $rules]);
        self::assertResponseIsSuccessful();
        $this->browser->request('GET', '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertArrayNotHasKey('minWeeks', self::array(self::array(self::array(self::array($this->decode()['league'] ?? null)['rules'] ?? null)['overall'] ?? null)['params'] ?? null));
    }

    public function testTheSettingsOfferTheOverallTableFromTwoDivisions(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $this->browser->request('GET', self::SETTINGS);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-rule-family="overall"]'));
        self::assertCount(1, $page->filter('[data-rule-family="overall"] [data-rule-params="all_results"] input[type="text"][name$="[name]"]'));

        $form = $page->filter('[data-league-settings-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $form[$name . '[rules][overall][key]'] = 'all_results';
        $form[$name . '[rules][overall][params][all_results][name]'] = '  Club ranking ';
        $form[$name . '[rules][overall][params][all_results][n]'] = '3';
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertEquals(['key' => 'all_results', 'params' => ['name' => 'Club ranking', 'n' => 3, 'position' => 'first', 'marks' => true]], $this->rules()['overall'] ?? null);

        // Its own minimum with its help, stored once it is set; emptied it is not stored any more - and the club's tie-breaks
        $page = $this->browser->request('GET', self::SETTINGS);
        self::assertStringContainsString('For example half of them: 6 of 12.', $page->filter('[data-rule-param="minWeeks"]')->reduce(static fn (Crawler $row): bool => $row->closest('[data-rule-params="all_results"]') !== null)->text());
        $form = $page->filter('[data-league-settings-save]')->form();
        $form[$name . '[rules][overall][params][all_results][minWeeks]'] = '4';

        foreach (['fewest_weeks', 'countback', 'median_time'] as $position => $tieBreak) {
            $checkbox = $form[$name . '[rules][tieBreaks][' . $tieBreak . '][on]'];
            self::assertInstanceOf(ChoiceFormField::class, $checkbox);
            $checkbox->tick();
            $form[$name . '[rules][tieBreaks][' . $tieBreak . '][position]'] = (string) ($position + 1);
        }

        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(4, self::array(self::array($this->rules()['overall'] ?? null)['params'] ?? null)['minWeeks'] ?? null);
        self::assertSame(['fewest_weeks', 'countback', 'median_time'], array_column(self::array($this->rules()['tieBreaks'] ?? null), 'key'));
        $page = $this->browser->request('GET', self::SETTINGS);
        self::assertStringContainsString('For a place in it: at least 4 weeks played', $page->filter('[data-league-rules-together]')->text());
        $form = $page->filter('[data-league-settings-save]')->form();
        $form[$name . '[rules][overall][params][all_results][minWeeks]'] = '';
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertArrayNotHasKey('minWeeks', self::array(self::array($this->rules()['overall'] ?? null)['params'] ?? null));

        // Too long: refused at its field, nothing saved
        $form = $this->browser->request('GET', self::SETTINGS)->filter('[data-league-settings-save]')->form();
        $form[$name . '[rules][overall][params][all_results][name]'] = str_repeat('x', 41);
        $page = $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('at most 40 characters', $page->filter('[data-rule-family="overall"]')->text());
        self::assertSame('Club ranking', self::array(self::array($this->rules()['overall'] ?? null)['params'] ?? null)['name'] ?? null);

        // Fewer than 2 divisions: not offered, the stored choice kept; the overview warns, nothing public
        $this->setOverall(['name' => 'Club ranking'], LeagueFixture::LEAGUE_QUIET_PINES);
        $settings = '/en/manage-league/' . LeagueFixture::LEAGUE_QUIET_PINES . '/settings';
        $page = $this->browser->request('GET', $settings);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-rule-family="overall"]'));
        $this->browser->submit($page->filter('[data-league-settings-save]')->form());
        self::assertSame('all_results', self::array($this->rules(LeagueFixture::LEAGUE_QUIET_PINES)['overall'] ?? null)['key'] ?? null);
        $manage = $this->browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_QUIET_PINES);
        self::assertStringContainsString('The overall table needs at least 2 divisions', $manage->text());
    }

    /**
     * @param array<string, mixed> $params
     */
    private function setOverall(array $params, string $leagueId = LeagueFixture::LEAGUE_PAIRS): void
    {
        $rules = $this->rules($leagueId);
        $rules['overall'] = ['key' => 'all_results', 'params' => $params];
        $this->database->executeStatement('UPDATE league SET rules = :rules WHERE id = :id', ['rules' => json_encode($rules, JSON_THROW_ON_ERROR), 'id' => $leagueId]);
    }

    /**
     * @return array<mixed>
     */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @return array<mixed>
     */
    private function decode(): array
    {
        return self::array(json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(string $leagueId = LeagueFixture::LEAGUE_PAIRS): array
    {
        $stored = $this->database->fetchOne('SELECT rules FROM league WHERE id = :id', ['id' => $leagueId]);
        self::assertIsString($stored);
        $rules = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($rules);

        /** @var array<string, mixed> $rules */
        return $rules;
    }
}
