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
use Symfony\Component\DomCrawler\Field\FormField;

/**
 * Points per division (docs/features/leagues/moving-divisions.md Part 2) on the pages: the settings' "Each division has
 * its own" with the points editor's markup over plain fields (saved without JavaScript, a refusal on the division's
 * field), "How scoring works" with the points table on the public page and in the embed, and the rules in the internal
 * API and API v1. The Brookfield pairs league has Competitive and Relaxed.
 */
final class LeaguePointsPerDivisionPagesTest extends WebTestCase
{
    use InternalApiRequests;

    private const string PAIRS = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS;
    private const string COMPETITIVE = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
    private const string RELAXED = LeagueFixture::LEAGUE_DIVISION_RELAXED;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheSettingsSaveEachDivisionsOwnPointsWithoutJavaScriptAndARefusalLandsOnItsDivision(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertResponseIsSuccessful();

        // The switch, the editor over the points list, a division's fields per division
        self::assertCount(3, $page->filter('[data-division-scoring-switch] input[type="radio"]'));
        self::assertCount(1, $page->filter('[data-rule-family="scoring"][data-controller="league-points"]'));
        self::assertCount(1, $page->filter('[data-league-points-target="block"][data-rule-params="points_table"]'));
        // The editor's "Later places" select says short words (a phone's column cannot hold the radios' sentences)
        self::assertSame(['zero' => '0', 'last' => 'Last again'], json_decode((string) $page->filter('[data-controller="league-points"]')->attr('data-league-points-short-value'), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('Competitive', $page->filter(sprintf('[data-points-division="%s"]', self::COMPETITIVE))->attr('data-points-label'));
        self::assertCount(1, $page->filter(sprintf('[data-points-division="%s"] [data-rule-param="table"] input', self::RELAXED)));
        // The division's name is shown as typed, its fields' labels, help and choices are translated (the editor's
        // "Later places" select reads the choices)
        $division = $page->filter(sprintf('[data-rule-params="points_table"] [data-points-division="%s"]', self::RELAXED));
        self::assertStringContainsString('Relaxed', $division->text());
        self::assertStringContainsString('Points for every week played', $division->text());
        self::assertStringContainsString('the last number again', $division->text());
        self::assertStringContainsString('Numbers separated by commas.', $division->text());
        self::assertDoesNotMatchRegularExpression('/\bleague(_manage|_round)?\.[a-z_]+\./', $division->text());

        $form = $page->filter('[data-league-settings-save]')->form();
        $name = $form->getFormNode()->getAttribute('name');
        $field = static fn (string $path): string => $name . '[rules][scoring]' . $path;
        $form[$field('[key]')] = 'points_table';
        $form[$field('[perDivision]')] = 'own';
        $form[$field(sprintf('[divisions][%s][points_table][table]', self::COMPETITIVE))] = "50\t47\t45\t43";
        $form[$field(sprintf('[divisions][%s][points_table][afterTable]', self::COMPETITIVE))] = 'last';
        $form[$field(sprintf('[divisions][%s][points_table][table]', self::RELAXED))] = '29, 27, 25';
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(303);
        $rules = $this->rules();
        self::assertSame('points_table', self::at($rules, 'scoring.key'));
        // jsonb keeps its own key order
        self::assertEquals([
            self::COMPETITIVE => ['table' => [50, 47, 45, 43], 'participationPoints' => 0, 'afterTable' => 'last'],
            // "0 points" is the default: stored only when "the last number again"
            self::RELAXED => ['table' => [29, 27, 25], 'participationPoints' => 0],
        ], $rules['divisionScoring'] ?? null);

        // Opened again: "own" chosen, each division's own values; the rules in words name the divisions
        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertSame('own', $page->filter('[data-division-scoring-switch] input:checked')->attr('value'));
        self::assertSame('50, 47, 45, 43', $page->filter(sprintf('[data-points-division="%s"] [data-rule-param="table"] input', self::COMPETITIVE))->attr('value'));
        $together = $page->filter('[data-league-rules-together]')->text();
        self::assertStringContainsString('Competitive: Points by place: 50, 47, 45, 43; every later place 43', $together);
        self::assertStringContainsString('Relaxed: Points by place: 29, 27, 25; highest total wins', $together);

        // A rising table of one division: refused on that division's field, nothing saved
        $form = $page->filter('[data-league-settings-save]')->form();
        $form[$field(sprintf('[divisions][%s][points_table][table]', self::RELAXED))] = '10, 20';
        // A field of a strategy not chosen, half typed, and one that can be read
        $form[$field('[params][points_table][table]')] = '30, x';
        $form[$name . '[rules][missedWeek][params][fixed_penalty][seconds]'] = '1800';
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        $refused = $this->browser->getCrawler();
        // The page after a refusal: nothing in the hidden fields of the strategies not chosen can hold the next save back -
        // every choice has its answer, no field has a rule the browser checks itself
        self::assertSame([], $refused->filter('[data-rule-params], [data-rule-item-params]')->filter('[required], [min], [max], [pattern], [type="number"]')->each(static fn (Crawler $hidden): string => (string) $hidden->attr('name')));
        $ticked = [];

        foreach ($refused->filter('[data-rule-params] input[type="radio"]')->each(static fn (Crawler $radio): array => [(string) $radio->attr('name'), $radio->attr('checked') !== null]) as [$group, $checked]) {
            $ticked[$group] = ($ticked[$group] ?? 0) + ($checked ? 1 : 0);
        }

        // afterTable (the league's, two divisions'), dropTiming, substituteNights, the overall table's position, the table of
        // everybody's (position twice, afterTable)
        self::assertCount(9, $ticked);
        self::assertSame([1], array_values(array_unique($ticked)), 'one answer each');
        $values = $refused->filter('[data-league-settings-save]')->form()->getValues();
        self::assertSame('1800', $values[$name . '[rules][missedWeek][params][fixed_penalty][seconds]'] ?? null, 'as typed');
        self::assertSame('25, 18, 15, 12, 10, 8, 6, 4, 2, 1', $values[$field('[params][points_table][table]')] ?? null);
        self::assertCount(1, $refused->filter(sprintf('[data-points-division="%s"] [data-rule-param="table"] .invalid-feedback', self::RELAXED)));
        self::assertCount(0, $refused->filter(sprintf('[data-points-division="%s"] [data-rule-param="table"] .invalid-feedback', self::COMPETITIVE)));
        self::assertSame([29, 27, 25], self::at($this->rules(), 'divisionScoring.' . self::RELAXED . '.table'));

        // An empty place in the middle and something that is no number: each field says what to do, in words
        $form = $refused->filter('[data-league-settings-save]')->form();
        $form[$field(sprintf('[divisions][%s][points_table][table]', self::RELAXED))] = '29, , 25';
        $form[$field(sprintf('[divisions][%s][points_table][table]', self::COMPETITIVE))] = '50, x';
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(422);
        $refused = $this->browser->getCrawler();
        self::assertSame('Place 2 has no points - fill it in, or remove the empty place.', $refused->filter(sprintf('[data-points-division="%s"] [data-rule-param="table"] .invalid-feedback', self::RELAXED))->text());
        self::assertMatchesRegularExpression('/^Enter whole numbers from \d+ to \d+ separated by commas, at most \d+\.$/', $refused->filter(sprintf('[data-points-division="%s"] [data-rule-param="table"] .invalid-feedback', self::COMPETITIVE))->text());

        // Another scoring mode: the table's points of each division go - a mode without params stores none while "own"
        // stays ticked (the switch is hidden for it); a mode with params stores none either while its division fields
        // show the league's values (nothing changed for a division)
        foreach (['total_time', 'points_field_size'] as $mode) {
            $form = $this->browser->request('GET', self::PAIRS . '/settings')->filter('[data-league-settings-save]')->form();

            if ($mode === 'points_field_size') {
                $form[$field('[key]')] = 'points_table';
                $form[$field('[perDivision]')] = 'own';
                $form[$field(sprintf('[divisions][%s][points_table][table]', self::RELAXED))] = '9, 8';
                $this->browser->submit($form);
                self::assertResponseStatusCodeSame(303);
                $form = $this->browser->request('GET', self::PAIRS . '/settings')->filter('[data-league-settings-save]')->form();
            }

            $switch = $form[$field('[perDivision]')];
            self::assertInstanceOf(FormField::class, $switch);
            self::assertSame('own', $switch->getValue(), $mode);
            $form[$field('[key]')] = $mode;
            $this->browser->submit($form);
            self::assertResponseStatusCodeSame(303, $mode);
            self::assertSame($mode, self::at($this->rules(), 'scoring.key'));
            // P3 review fix: another mode clears them (as the internal API does) - the new mode's division fields only
            // showed the league's starting values; a division field changed in the same save stays (the first save above)
            self::assertArrayNotHasKey('divisionScoring', $this->rules(), $mode);

            $page = $this->browser->request('GET', self::PAIRS . '/settings');
            self::assertCount(0, $page->filter('[data-league-warning="rule_param_dropped"]'), $mode);
        }

        // "Same points for every division" stores none
        $form = $this->browser->request('GET', self::PAIRS . '/settings')->filter('[data-league-settings-save]')->form();
        $form[$field('[key]')] = 'points_table';
        $form[$field('[perDivision]')] = 'own';
        $form[$field(sprintf('[divisions][%s][points_table][table]', self::RELAXED))] = '9, 8';
        $this->browser->submit($form);
        self::assertArrayHasKey('divisionScoring', $this->rules());

        $form = $this->browser->request('GET', self::PAIRS . '/settings')->filter('[data-league-settings-save]')->form();
        $form[$field('[perDivision]')] = 'same';
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertArrayNotHasKey('divisionScoring', $this->rules());
    }

    /**
     * "By the place in the whole round" (moving-divisions.md Part 7): chosen in the settings without JavaScript, said on
     * the public page and in the embed, told by the JSON and both APIs - and by none of them in a league that did not
     */
    public function testPointsByThePlaceInTheWholeRound(): void
    {
        $this->setRules(null);
        $public = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;
        $embed = '/embed/league/' . LeagueFixture::LEAGUE_PAIRS . '/en';
        $json = '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS;
        $said = 'The points go by the place in the whole round, all divisions together';
        $this->browser->request('GET', $json);
        self::assertStringNotContainsString('pointsFrom', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        $switch = $page->filter('[data-division-scoring-switch]');
        // Each answer says what it does; the league is running, so the page says what a change means (shown once another
        // answer than the saved one is ticked - CSS only)
        self::assertCount(3, $switch->filter('.mng-option-title + .mng-option-text'));
        self::assertSame('same', $switch->filter('[data-stored]')->attr('data-division-points'));
        self::assertStringContainsString('All points are calculated again', $switch->filter('[data-points-recalculated]')->text());

        $form = $page->filter('[data-league-settings-save]')->form();
        $field = $form->getFormNode()->getAttribute('name') . '[rules][scoring]';
        $form[$field . '[perDivision]'] = 'whole';
        $form[$field . '[params][points_table][table]'] = '10, 8, 6, 4, 2';
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('whole_round', $this->rules()['pointsFrom'] ?? null);
        self::assertArrayNotHasKey('divisionScoring', $this->rules());
        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertSame('whole', $page->filter('[data-division-scoring-switch] input:checked')->attr('value'));
        self::assertStringContainsString($said, $page->filter('[data-league-rules-together]')->text());

        foreach ([$public, $embed] as $url) {
            $page = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString($said, $page->filter('[data-league-how]')->first()->text(), $url);
            self::assertCount(0, $page->filter('[data-league-points-table]'), 'one list for everybody');
            // The short line above each division's table says it, too: first in a division, yet the points of a later place
            self::assertSame(
                ['Points 10 → 2 by the place in the whole round'],
                array_values(array_unique($page->filter('[data-league-rules]')->each(static fn (Crawler $rules): string => $rules->filter('li')->first()->text()))),
                $url,
            );
        }

        $this->browser->request('GET', $json);
        self::assertStringContainsString('"pointsFrom":"whole_round"', (string) $this->browser->getResponse()->getContent());

        // Internal API: the other answer takes it away and comes back the same way; both at once are refused
        $league = '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS;
        self::assertSame('whole_round', self::at(self::callInternalApi($this->browser, 'GET', $league), 'rules.pointsFrom'));
        $own = [self::RELAXED => ['table' => [3, 1]]];
        self::callInternalApi($this->browser, 'PATCH', $league, ['rules' => ['divisionScoring' => $own]]);
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('pointsFrom', $this->rules());
        self::callInternalApi($this->browser, 'PATCH', $league, ['rules' => ['pointsFrom' => 'whole_round']]);
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('divisionScoring', $this->rules());
        $refused = self::callInternalApi($this->browser, 'PATCH', $league, ['rules' => ['pointsFrom' => 'whole_round', 'divisionScoring' => $own]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('pointsFrom', $refused['field'] ?? null);

        OAuth2TestHelper::addBearerToken($this->browser, OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        $v1 = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($v1);
        self::assertSame('whole_round', self::at($v1, 'rules.points_from'));

        // Points for every pair beaten have no list to say it with: a part of their own
        self::callInternalApi($this->browser, 'PATCH', $league, ['rules' => ['scoring' => ['key' => 'points_field_size']]]);
        self::assertResponseIsSuccessful();
        self::assertSame('By the place in the whole round', $this->browser->request('GET', $public)->filter('[data-league-rules]')->first()->filter('li')->eq(1)->text());

        // Set back: nothing of it is stored or told
        self::callInternalApi($this->browser, 'PATCH', $league, ['rules' => ['pointsFrom' => 'division']]);
        self::assertArrayNotHasKey('pointsFrom', $this->rules());
        self::assertStringNotContainsString('whole round', $this->browser->request('GET', $public)->filter('[data-league-rules]')->text());
        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertStringNotContainsString('points_from', (string) $this->browser->getResponse()->getContent());
    }

    public function testHowScoringWorksShowsThePointsTableOnThePublicPageTheEmbedAndTheApis(): void
    {
        $this->setRules([
            self::COMPETITIVE => ['table' => [50, 47, 45], 'afterTable' => 'last'],
            self::RELAXED => ['table' => [29, 27, 25, 23], 'afterTable' => 'zero'],
        ]);

        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, '/embed/league/' . LeagueFixture::LEAGUE_PAIRS . '/en'] as $url) {
            $page = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $table = $page->filter('[data-league-how] [data-league-points-table]')->first();
            self::assertCount(1, $table, $url);
            // A row per division, the longest table's places, the later places
            $competitive = $table->filter(sprintf('.lg-points-across [data-league-points-row="%s"] td', self::COMPETITIVE));
            self::assertSame(['50', '47', '45', '45', '45'], $competitive->each(static fn ($cell): string => trim($cell->text())), $url);
            $relaxed = $table->filter(sprintf('.lg-points-across [data-league-points-row="%s"] td', self::RELAXED));
            self::assertSame(['29', '27', '25', '23', '0'], $relaxed->each(static fn ($cell): string => trim($cell->text())), $url);
            // Phones: places down, the same numbers
            self::assertCount(5, $table->filter('.lg-points-down tbody tr'), $url);
            // Each tab's chips say the range of its own table; the bullets do not repeat its numbers
            self::assertSame('Points 50 → 45', $page->filter('[data-league-rules]')->first()->filter('li')->first()->text(), $url);
            self::assertStringNotContainsString('Points by place: 50, 47, 45', $page->filter('[data-league-how]')->first()->text(), $url);
        }

        // Same points for every division: no table, as before
        $this->setRules(null);
        $page = $this->browser->request('GET', '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG);
        self::assertCount(0, $page->filter('[data-league-points-table]'));
        $this->setRules([self::RELAXED => ['table' => [3, 1], 'afterTable' => 'zero']]);

        // The internal API tells it (and takes it); another scoring mode without it clears it
        $rules = self::callInternalApi($this->browser, 'GET', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        self::assertEquals([self::RELAXED => ['table' => [3, 1], 'afterTable' => 'zero']], self::at($rules, 'rules.divisionScoring'));

        $unknown = self::callInternalApi($this->browser, 'PATCH', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS, ['rules' => ['divisionScoring' => [self::RELAXED => ['nope' => 1]]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['unknown_rule_param', 'divisionScoring', self::RELAXED], [$unknown['code'] ?? null, $unknown['family'] ?? null, $unknown['division'] ?? null]);

        $elsewhere = self::callInternalApi($this->browser, 'PATCH', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS, ['rules' => ['divisionScoring' => ['018d0060-0000-0000-0000-000000000999' => []]]]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('divisionScoring.018d0060-0000-0000-0000-000000000999', $elsewhere['field'] ?? null);

        $patched = self::callInternalApi($this->browser, 'PATCH', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS, ['rules' => ['divisionScoring' => [self::COMPETITIVE => ['table' => [8, 4]]]]]);
        self::assertResponseIsSuccessful();
        self::assertSame([8, 4], self::at($patched, 'rules.divisionScoring.' . self::COMPETITIVE . '.table'));
        $sent = self::at($patched, 'rules.divisionScoring');
        self::assertIsArray($sent);
        self::assertArrayNotHasKey(self::RELAXED, $sent, 'sent whole');

        // API v1: by the division's name, snake_case params, only when set
        OAuth2TestHelper::addBearerToken($this->browser, OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        $v1 = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($v1);
        self::assertEquals([['division' => 'Competitive', 'params' => ['table' => [8, 4], 'participation_points' => 0]]], self::at($v1, 'rules.division_scoring'));

        $cleared = self::callInternalApi($this->browser, 'PATCH', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS, ['rules' => ['scoring' => ['key' => 'points_field_size']]]);
        self::assertResponseIsSuccessful();
        $clearedRules = self::at($cleared, 'rules');
        self::assertIsArray($clearedRules);
        self::assertArrayNotHasKey('divisionScoring', $clearedRules);

        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        $v1 = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($v1);
        self::assertIsArray($v1['rules'] ?? null, (string) $this->browser->getResponse()->getContent());
        self::assertArrayNotHasKey('division_scoring', $v1['rules']);
    }

    /**
     * A league with divisions from the team answers its cells as before P1: no `divisionId` (internal API) and no
     * `division` (API v1) key at all - only a cell played in another division carries one.
     */
    /**
     * "Later places" (`afterTable`) is stored only when "the last number again": a points_table league whose organiser
     * saves the settings without touching it stores, and answers in API v1 and the internal API, what it did before.
     */
    public function testASettingsSaveOfAPlainPointsTableLeagueStoresNoLaterPlacesChoice(): void
    {
        $this->setRules(null);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $this->browser->request('GET', self::PAIRS . '/settings');
        self::assertResponseIsSuccessful();
        $this->browser->submit($page->filter('[data-league-settings-save]')->form());
        self::assertResponseStatusCodeSame(303);

        $rules = $this->rules();
        self::assertSame(['table' => [25, 18, 15], 'participationPoints' => 0], self::at($rules, 'scoring.params'));
        self::assertArrayNotHasKey('divisionScoring', $rules);

        $internal = self::callInternalApi($this->browser, 'GET', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        self::assertEquals(['table' => [25, 18, 15], 'participationPoints' => 0], self::at($internal, 'rules.scoring.params'));

        OAuth2TestHelper::addBearerToken($this->browser, OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        $v1 = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertEquals(['table' => [25, 18, 15], 'participation_points' => 0], self::at($v1, 'rules.scoring.params'));
    }

    public function testCellsOfALeagueWithoutDivisionsFromTheEventCarryNoDivisionKey(): void
    {
        $standings = self::callInternalApi($this->browser, 'GET', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS . '/standings');
        self::assertResponseIsSuccessful();
        $cells = 0;

        foreach (self::listOf(self::at($standings, 'tables')) as $table) {
            foreach (self::listOf(self::at($table, 'rows')) as $row) {
                foreach (self::listOf(self::at($row, 'cells')) as $cell) {
                    self::assertIsArray($cell);
                    self::assertArrayNotHasKey('divisionId', $cell);
                    $cells++;
                }
            }
        }

        self::assertGreaterThan(0, $cells);

        OAuth2TestHelper::addBearerToken($this->browser, OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        $v1 = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $cells = 0;

        foreach (self::listOf(self::at($v1, 'tables')) as $table) {
            foreach (self::listOf(self::at($table, 'rows')) as $row) {
                foreach (self::listOf(self::at($row, 'cells')) as $cell) {
                    self::assertIsArray($cell);
                    self::assertArrayNotHasKey('division', $cell);
                    self::assertArrayHasKey('value', $cell, 'other nulls stay');
                    $cells++;
                }
            }
        }

        self::assertGreaterThan(0, $cells);
    }

    /**
     * @return list<mixed>
     */
    private static function listOf(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values($value);
    }

    /**
     * @param null|array<string, array<string, mixed>> $divisionScoring
     */
    private function setRules(null|array $divisionScoring): void
    {
        $rules = $this->rules();
        // As every points_table league stored before "Later places" existed
        $rules['scoring'] = ['key' => 'points_table', 'params' => ['table' => [25, 18, 15], 'participationPoints' => 0]];
        unset($rules['divisionScoring']);

        if ($divisionScoring !== null) {
            $rules['divisionScoring'] = $divisionScoring;
        }

        $this->database->executeStatement('UPDATE league SET rules = :rules WHERE id = :id', ['rules' => json_encode($rules, JSON_THROW_ON_ERROR), 'id' => LeagueFixture::LEAGUE_PAIRS]);
    }

    private static function at(mixed $value, string $path): mixed
    {
        foreach (explode('.', $path) as $part) {
            self::assertIsArray($value, $path);
            $value = $value[$part] ?? null;
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $stored = $this->database->fetchOne('SELECT rules FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsString($stored);
        $rules = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($rules);

        /** @var array<string, mixed> $rules */
        return $rules;
    }
}
