<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * The league wizard's "Which puzzle each night?" read back (LeagueWizardPuzzleGroup): what the nights hold is shown as it
 * is, saving the page unchanged changes no row, and no save takes a puzzle away the page has not shown.
 */
final class LeagueWizardPuzzlesTest extends WebTestCase
{
    private const string FIRST_NIGHT = '2026-11-02';

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
    }

    public function testAPoolComesBackAsThePoolHoweverItsPuzzlesWereAdded(): void
    {
        $leagueId = $this->league('Lantern Pool League', places: 2, divisions: ['Competitive', 'Development']);
        $url = '/en/league-wizard/' . $leagueId . '/puzzles';

        // The first group's pool has two puzzles typed as new, the second one's comes from the catalogue
        $this->save($url, [
            ['mode' => 'pool', 'pool' => [
                ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
                ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'Harvest Night at the Mill', 'piecesCount' => '500'],
                ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_02],
                ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'Harvest Moon at the Mill', 'piecesCount' => '500'],
            ]],
            ['mode' => 'pool', 'pool' => [
                ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
                ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_03],
            ]],
        ]);
        $rows = $this->rows($leagueId);
        self::assertCount(6 * 4 + 6 * 2, $rows);

        $crawler = $this->browser->request('GET', $url);
        self::assertSame(['pool', 'pool'], $this->modes($crawler));
        self::assertCount(4, $crawler->filter('[data-league-wizard-puzzle-group="0"] [data-league-wizard-pool-now] input[checked]'));
        self::assertCount(2, $crawler->filter('[data-league-wizard-puzzle-group="1"] [data-league-wizard-pool-now] input[checked]'));
        self::assertStringContainsString('Harvest Moon at the Mill (500)', $crawler->filter('[data-league-wizard-puzzle-group="0"] [data-league-wizard-pool-now]')->text());
        self::assertSelectorNotExists('[data-league-wizard-nights-differ], input[value="keep"]');

        // Saved as it came: nothing changes
        $this->save($url, []);
        self::assertSame($rows, $this->rows($leagueId));

        // One more joins the first pool, every puzzle of it stays
        $this->save($url, [['mode' => 'pool', 'pool' => [['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_1000_02]]]]);
        self::assertSame([5, 5, 5, 5, 5, 5, 2, 2, 2, 2, 2, 2], $this->puzzlesPerNight($leagueId));
        self::assertSame(['pick 1'], $this->formats($leagueId));
        $ids = array_column($rows, 'id');
        self::assertSame($rows, array_values(array_filter($this->rows($leagueId), static fn (array $row): bool => in_array($row['id'], $ids, true))));
    }

    public function testAPuzzleIsTakenOutOfThePoolOnlyWhereItWasUnticked(): void
    {
        $leagueId = $this->league('Orchard Pool League');
        $url = '/en/league-wizard/' . $leagueId . '/puzzles';
        $this->save($url, [['mode' => 'pool', 'pool' => [
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_02],
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_03],
        ]]]);

        $crawler = $this->browser->request('GET', $url);
        $form = $crawler->filter('form[data-league-wizard-puzzles]')->form();
        $box = $crawler->filter('[data-league-wizard-pool-now] input[value="' . PuzzleFixture::PUZZLE_500_02 . '"]')->attr('name');
        self::assertIsString($box);
        $unticked = $form[$box];
        self::assertInstanceOf(ChoiceFormField::class, $unticked);
        $unticked->untick();

        // Another tab added one meanwhile: the page has not shown it, so it stays
        $this->addToNight($this->nights($leagueId)[0], PuzzleFixture::PUZZLE_1000_01);
        $this->browser->submit($form);
        self::assertResponseStatusCodeSame(303);

        foreach ($this->nights($leagueId) as $night) {
            self::assertEqualsCanonicalizing([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_1000_01], $this->puzzlesOf($night));
        }
    }

    public function testNightsThatDifferAreSaidToAndStayAsTheyAre(): void
    {
        $leagueId = $this->league('Meadow Pool League');
        $url = '/en/league-wizard/' . $leagueId . '/puzzles';
        $this->save($url, [['mode' => 'pool', 'pool' => [
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_02],
        ]]]);
        // One night was changed by hand on its own page
        $night = $this->nights($leagueId)[1];
        $this->addToNight($night, PuzzleFixture::PUZZLE_1000_01);
        $rows = $this->rows($leagueId);

        $crawler = $this->browser->request('GET', $url);
        self::assertSame(['keep'], $this->modes($crawler));
        self::assertSelectorTextContains('[data-league-wizard-nights-differ]', 'The nights have different puzzles now');
        self::assertCount(3, $crawler->filter('[data-show-values="keep"] [data-league-wizard-current-puzzles]'));
        $this->save($url, []);
        self::assertSame($rows, $this->rows($leagueId));

        // "One puzzle each week" chosen without picking any: an empty week stays as it is
        $this->save($url, [['mode' => 'weekly']]);
        self::assertSame($rows, $this->rows($leagueId));

        // The pool chosen again: everything the nights have is in it, the new one joins
        $this->save($url, [['mode' => 'pool', 'pool' => [['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_04]]]]);
        self::assertSame([4, 4, 4], $this->puzzlesPerNight($leagueId));
        self::assertSame(['pool'], $this->modes($this->browser->request('GET', $url)));
    }

    public function testAPuzzleForEachWeekSaysWhatEachWeekHas(): void
    {
        $leagueId = $this->league('Harbour Weekly League');
        $url = '/en/league-wizard/' . $leagueId . '/puzzles';
        $this->save($url, [['mode' => 'weekly', 'weekly' => [
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_02],
        ]]]);
        $rows = $this->rows($leagueId);

        $crawler = $this->browser->request('GET', $url);
        self::assertSame(['weekly'], $this->modes($crawler));
        self::assertCount(2, $crawler->filter('[data-show-values="weekly"] .wz-slot > [data-league-wizard-current-puzzles]'));
        $this->save($url, []);
        self::assertSame($rows, $this->rows($leagueId));

        // To a pool: the weeks' puzzles are listed and stay in it
        $this->save($url, [['mode' => 'pool', 'pool' => [['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_03]]]]);
        self::assertSame([3, 3, 3], $this->puzzlesPerNight($leagueId));
    }

    /**
     * What the step says about who sees the puzzles: all of them once the league is published - and a puzzle added as
     * secret on the Puzzles page of its night stays a surprise, in a pool too
     */
    public function testPlayersSeeThePuzzlesOncePublishedButNotASecretOneOfANight(): void
    {
        $leagueId = $this->league('Candle Pool League');
        $url = '/en/league-wizard/' . $leagueId . '/puzzles';
        self::assertStringContainsString('Players see them once the league is published.', $this->browser->request('GET', $url)->filter('body')->text());
        $this->save($url, [['mode' => 'pool', 'pool' => [
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'Open Window in June', 'piecesCount' => '500'],
            ['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'Closed Door in May', 'piecesCount' => '500'],
        ]]]);
        $night = $this->nights($leagueId)[1];
        $crawler = $this->browser->request('GET', '/en/add-puzzle-to-round/' . $night);
        self::assertResponseIsSuccessful();
        $values = $this->filled($crawler, 'form[name="round_puzzle_form"]', [
            'brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => 'Surprise in the Attic', 'piecesCount' => '500', 'hideUntilRoundStarts' => '1',
        ]);
        $this->browser->request('POST', '/en/add-puzzle-to-round/' . $night, $values);
        self::assertResponseRedirects();
        self::assertCount(3, $this->puzzlesOf($night));

        // Back on the step: still the pool, the secret one is not offered to the other nights and stays with its own
        $crawler = $this->browser->request('GET', $url);
        self::assertSame(['pool'], $this->modes($crawler));
        self::assertSelectorExists('[data-league-wizard-pool-secret]');
        self::assertStringNotContainsString('Surprise in the Attic', $crawler->filter('[data-league-wizard-pool-now]')->text());
        $this->save($url, [['mode' => 'pool', 'pool' => [['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_03]]]]);
        self::assertSame([3, 4, 3], $this->puzzlesPerNight($leagueId));

        $review = $this->browser->request('GET', '/en/league-wizard/' . $leagueId . '/review');
        $this->browser->submit($review->filter('form[data-league-wizard-publish]')->form());
        self::assertResponseStatusCodeSame(303);

        $league = $this->database->fetchAssociative('SELECT l.slug, cs.slug AS series FROM league l JOIN competition_series cs ON cs.id = l.series_id WHERE l.id = :id', ['id' => $leagueId]);
        self::assertIsArray($league);
        self::assertIsString($league['slug']);
        $event = $this->database->fetchOne('SELECT c.slug FROM competition c JOIN competition_round cr ON cr.competition_id = c.id WHERE cr.id = :id', ['id' => $night]);
        self::assertIsString($event);
        $this->browser->restart();
        $this->browser->followRedirects();
        $seen = '';
        // The link works right away, the league's own page once the team has looked at its home
        $this->database->executeStatement('UPDATE competition_series SET approved_at = :approvedAt WHERE id = (SELECT series_id FROM league WHERE id = :id)', ['id' => $leagueId, 'approvedAt' => '2026-10-14 12:00:00']);

        foreach (['/en/events/' . $event, '/en/leagues/' . $league['slug']] as $page) {
            $this->browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            $seen .= $this->browser->getResponse()->getContent();
        }

        self::assertStringContainsString('Open Window in June', $seen);
        self::assertStringNotContainsString('Surprise in the Attic', $seen);
    }

    /**
     * A catalogue puzzle one night hides on its own pages: chosen for all nights, the step says which night keeps it
     */
    public function testAPuzzleOneNightKeepsSecretIsNotPutOnTheOthers(): void
    {
        $leagueId = $this->league('Shutter Pool League');
        $url = '/en/league-wizard/' . $leagueId . '/puzzles';
        $night = $this->nights($leagueId)[1];
        $this->addToNight($night, PuzzleFixture::PUZZLE_500_03);
        $this->database->executeStatement("UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely', reveal_mode = 'manual' WHERE round_id = :id", ['id' => $night]);
        $rows = $this->rows($leagueId);

        $this->browser->request('POST', $url, $this->filled($this->browser->request('GET', $url), 'form[data-league-wizard-puzzles]', ['groups' => [
            ['mode' => 'pool', 'pool' => [['brand' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER, 'puzzle' => PuzzleFixture::PUZZLE_500_03]]],
        ]]));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('until it is revealed there. Reveal it there first', $this->browser->getCrawler()->filter('form[data-league-wizard-puzzles]')->text());
        self::assertSame($rows, $this->rows($leagueId));
    }

    /**
     * @param list<string> $divisions
     */
    private function league(string $name, int $places = 1, array $divisions = []): string
    {
        $crawler = $this->browser->request('GET', '/en/league-wizard');
        $values = $this->filled($crawler, 'form[data-league-wizard-basics]', ['name' => $name, 'category' => 'duo', 'home' => 'new']);
        $this->browser->request('POST', '/en/league-wizard', $values);
        self::assertResponseStatusCodeSame(303);
        $leagueId = $this->database->fetchOne('SELECT id::text FROM league WHERE name = :name', ['name' => $name]);
        self::assertIsString($leagueId);

        $url = '/en/league-wizard/' . $leagueId . '/places';
        $values = $this->filled($this->browser->request('GET', $url), 'form[data-league-wizard-places]', [
            'places' => array_slice([['name' => 'Harbour Hall', 'weekday' => '1', 'startTime' => '19:00'], ['name' => 'Garden Room', 'weekday' => '2', 'startTime' => '19:00']], 0, $places),
            'firstNight' => self::FIRST_NIGHT,
            'weeks' => '3',
            'minutesLimit' => '60',
            'hasDivisions' => $divisions === [] ? '0' : '1',
            'divisions' => $divisions,
        ]);
        $crawler = $this->browser->request('GET', $url . '?' . http_build_query($values));
        self::assertResponseIsSuccessful();
        $this->browser->submit($crawler->filter('form[data-league-wizard-create-nights]')->form());
        self::assertResponseRedirects('/en/league-wizard/' . $leagueId . '/scoring');

        return $leagueId;
    }

    /**
     * What the form sends with these answers given
     *
     * @param array<string, mixed> $answers
     *
     * @return array<string, mixed>
     */
    private function filled(Crawler $crawler, string $selector, array $answers): array
    {
        $form = $crawler->filter($selector)->form();

        /** @var array<string, mixed> $values */
        $values = array_replace_recursive($form->getPhpValues(), [(string) $form->getFormNode()->getAttribute('name') => $answers]);

        return $values;
    }

    /**
     * The step opened and sent with these answers in its groups
     *
     * @param list<array<string, mixed>> $groups
     */
    private function save(string $url, array $groups): void
    {
        $this->browser->request('POST', $url, $this->filled($this->browser->request('GET', $url), 'form[data-league-wizard-puzzles]', ['groups' => $groups]));
        self::assertResponseStatusCodeSame(303);
    }

    /**
     * @return list<null|string> the ticked answer of each group
     */
    private function modes(Crawler $crawler): array
    {
        self::assertResponseIsSuccessful();

        return $crawler->filter('[data-league-wizard-puzzle-group] input[name$="[mode]"][checked]')->each(static fn (Crawler $input): null|string => $input->attr('value'));
    }

    private function addToNight(string $roundId, string $puzzleId): void
    {
        $this->database->executeStatement('INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts, position) VALUES (gen_uuid_v7(), :round, :puzzle, false, 0)', ['round' => $roundId, 'puzzle' => $puzzleId]);
    }

    /**
     * @return list<string> by group and day
     */
    private function nights(string $leagueId): array
    {
        /** @var list<string> $nights */
        $nights = $this->database->fetchFirstColumn('SELECT lwr.round_id::text FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id LEFT JOIN league_division d ON d.id = lwr.league_division_id WHERE lw.league_id = :id ORDER BY d.position, cr.starts_at, cr.id', ['id' => $leagueId]);

        return $nights;
    }

    /**
     * @return list<string>
     */
    private function puzzlesOf(string $roundId): array
    {
        /** @var list<string> $puzzles */
        $puzzles = $this->database->fetchFirstColumn('SELECT puzzle_id::text FROM competition_round_puzzle WHERE round_id = :id', ['id' => $roundId]);

        return $puzzles;
    }

    /**
     * @return list<int>
     */
    private function puzzlesPerNight(string $leagueId): array
    {
        return array_map(fn (string $night): int => count($this->puzzlesOf($night)), $this->nights($leagueId));
    }

    /**
     * @return list<string>
     */
    private function formats(string $leagueId): array
    {
        /** @var list<string> $formats */
        $formats = $this->database->fetchFirstColumn("SELECT DISTINCT cr.puzzle_format || ' ' || COALESCE(cr.puzzles_to_solve, 0) FROM league_week_round lwr JOIN league_week lw ON lw.id = lwr.week_id JOIN competition_round cr ON cr.id = lwr.round_id WHERE lw.league_id = :id", ['id' => $leagueId]);

        return $formats;
    }

    /**
     * @return list<array<string, mixed>> every round puzzle of the league's nights as it is stored
     */
    private function rows(string $leagueId): array
    {
        return $this->database->fetchAllAssociative('SELECT crp.*, cr.puzzle_format, cr.puzzles_to_solve FROM competition_round_puzzle crp JOIN competition_round cr ON cr.id = crp.round_id JOIN league_week_round lwr ON lwr.round_id = cr.id JOIN league_week lw ON lw.id = lwr.week_id WHERE lw.league_id = :id ORDER BY crp.id', ['id' => $leagueId]);
    }
}
