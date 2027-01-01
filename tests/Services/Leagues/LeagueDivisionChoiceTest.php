<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Results\League\LeagueViewPerson;
use SpeedPuzzling\Web\Services\Leagues\LeagueOwnDivision;
use SpeedPuzzling\Web\Services\Leagues\LeaguePublicTablesBuilder;
use SpeedPuzzling\Web\Services\Leagues\LeagueRulesResolver;
use SpeedPuzzling\Web\Value\ShortNames;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Twig\Environment;

/**
 * The choice of a division on the league's page (templates/league/_divisions.html.twig, README "The choice of a division") with
 * 1, 2, 4, 5 and 12 divisions + the overall table, on made-up leagues; which one is the viewer's (LeagueOwnDivision); and the
 * script on the real markup (tests/league-choice-harness.mjs).
 */
final class LeagueDivisionChoiceTest extends KernelTestCase
{
    private const string ANA = '018d0000-0000-0000-0000-0000000000a1';
    private const array TWELVE = ['Elite', 'Advanced North', 'Advanced South', 'Middle North', 'Middle South', 'Middle West', 'Development North', 'Development South', 'Development West', 'Newcomers North', 'Newcomers South', 'Family and Friends'];

    /**
     * @param list<string> $names
     */
    #[DataProvider('choices')]
    public function testShortNamesAreTheSwitchAndAnythingElseIsOneButton(array $names, bool $switch, bool $overall): void
    {
        $page = self::render(self::league($names, overall: $overall));
        $all = $overall ? ['Overall', ...$names] : $names;

        self::assertCount($switch ? 1 : 0, $page->filter('.lg-choice > .seg-switch'));
        self::assertCount($switch ? 0 : 1, $page->filter('.lg-choice .action-list'));
        self::assertCount(0, $page->filter('[data-league-divisions], .lg-jump'), 'the names in lines are the embed\'s');
        self::assertCount(count($all), $page->filter('[data-league-choice]'));
        self::assertSame($overall ? 'overall' : '1', $page->filter('[data-league-choice][aria-current="page"]')->attr('data-league-choice'));
        self::assertStringEndsWith('?division=2', (string) $page->filter('[data-league-choice="2"]')->attr('href'), 'a link of its own, so it works without the script');

        if ($switch) {
            return;
        }

        self::assertSame('Divisions', $page->filter('.lg-choice .dropdown-menu')->attr('aria-label'));
        self::assertSame($all, $page->filter('.lg-choice .action-list-words')->each(static fn (Crawler $line): string => $line->text()));
        self::assertSame($all[0], $page->filter('[data-league-choice-name]')->text());
        // The overall table is no division: it is not counted, and says who is in it
        self::assertSame($overall ? 2 * count($names) . ' players' : 'Division 1 of ' . count($names), $page->filter('[data-league-choice-line]')->text());
        self::assertSame(['true', 'false'], $page->filter('[data-league-choice-step]')->each(static fn (Crawler $arrow): string => (string) $arrow->attr('aria-disabled')), 'nothing before the first');
        self::assertCount(count($all) > 6 ? 1 : 0, $page->filter('.action-list--columns'));
    }

    /**
     * @return iterable<string, array{list<string>, bool, bool}>
     */
    public static function choices(): iterable
    {
        yield 'two short ones' => [['Competitive', 'Relaxed'], true, false];
        yield 'two long ones' => [['Fortgeschrittene Damen', 'Einsteiger und Familien'], false, false];
        yield 'four short ones' => [['Gold', 'Silver', 'Bronze', 'Wood'], true, false];
        yield 'four, too long together' => [['Elite', 'Advanced', 'Development', 'Newcomers'], false, false];
        yield 'the overall table is one more' => [['Gold', 'Silver', 'Bronze', 'Wood'], false, true];
        yield 'five' => [['A', 'B', 'C', 'D', 'E'], false, false];
        yield 'twelve and the overall table' => [self::TWELVE, false, true];
    }

    public function testOneDivisionHasNothingToChoose(): void
    {
        $page = self::render(self::league(['Elite']));
        self::assertCount(0, $page->filter('.lg-choice, [data-league-tab-input]'));
        self::assertCount(1, $page->filter('[data-league-table]'));
    }

    public function testAWideLetterCountsAsTwo(): void
    {
        self::assertTrue(ShortNames::fitTheSwitch(['初級ディビジョン', '上級ディビジョン']));
        self::assertFalse(ShortNames::fitTheSwitch(['初級ディビジョン北', '上級ディビジョン南', '中級']));
        self::assertFalse(ShortNames::fitTheSwitch(['Elite']));
    }

    public function testThePageOpensWithTheViewersOwnDivisionAlsoWhenTheOverallTableIsFirst(): void
    {
        $page = self::render(self::league(self::TWELVE, overall: true), self::ANA);

        self::assertSame('11', $page->filter('[data-league-tab-input][checked]')->attr('value'));
        self::assertSame('Your division · 11 of 12', $page->filter('[data-league-choice-line]')->text());
        self::assertSame('Newcomers South', $page->filter('[data-league-choice-name]')->text());
        self::assertSame(['You'], $page->filter('.lg-choice .action-list-end > span')->each(static fn (Crawler $label): string => $label->text()));
        // Where they stand is said above every table with their row
        self::assertSame(['league-division-overall', 'league-division-11'], $page->filter('[data-testid="times-my-place"]')->each(static fn (Crawler $line): string => (string) $line->closest('section')?->attr('id')));
        self::assertStringContainsString('#1 of 2 · 50 points', $page->filter('#league-division-11 [data-testid="times-my-place"]')->text());
        self::assertSame('league-table#jump', $page->filter('[data-testid="times-my-place"] a')->attr('data-action'));

        // The one asked for in the address wins, "yours" stays said
        $asked = self::render(self::league(self::TWELVE, overall: true), self::ANA, open: '3');
        self::assertSame('Advanced South', $asked->filter('[data-league-choice-name]')->text());
        self::assertSame('Division 3 of 12', $asked->filter('[data-league-choice-line]')->text());
        self::assertCount(1, $asked->filter('[data-league-choice="11"] .action-list-end > span'));

        // One the league does not have (any more): as usual
        self::assertSame('11', self::render(self::league(self::TWELVE), self::ANA, open: 'overall')->filter('[data-league-tab-input][checked]')->attr('value'));
    }

    public function testTheViewersDivisionIsTheOneTheyPlayedInLast(): void
    {
        $event = ['divisionsFrom' => 'event'];
        $league = static fn (): MadeUpLeague => (new MadeUpLeague($event + self::rules(), 8, 8))
            ->division('one', 'Liga 1')->division('two', 'Liga 2')->division('three', 'Liga 3')
            ->team('ana', 'Ana Hill', 'one', [self::person()])->team('ben', 'Ben Frost', 'one');

        // Five weeks in Liga 2, then down: the old division is history
        $moved = $league();

        foreach ([1, 2, 3, 4, 5] as $week) {
            $moved->result($week, 'two', 'ana', 3000);
        }

        self::assertSame('3', self::own($moved->result(6, 'three', 'ana', 3000)));
        // Two in the same week: the first in the organiser's order
        self::assertSame('2', self::own($moved->result(6, 'two', 'ana', 3000)));
        // Nothing played yet: where she is listed
        self::assertSame('1', self::own($league()));
        // Somebody else, and somebody without a link (a private player)
        self::assertNull(LeagueOwnDivision::key($league()->view(self::getContainer()->get(LeagueRulesResolver::class)), '018d0000-0000-0000-0000-0000000000ff'));
    }

    public function testTheScriptOnTheRealMarkup(): void
    {
        $node = (new ExecutableFinder())->find('node');

        if ($node === null || !is_dir(dirname(__DIR__, 3) . '/node_modules/jsdom')) {
            self::markTestSkipped('node and jsdom are needed to run the script.');
        }

        $process = new Process([$node, dirname(__DIR__, 2) . '/league-choice-harness.mjs']);
        $process->setInput(json_encode([
            'page' => self::html(self::league(self::TWELVE, overall: true), self::ANA),
            'fresh' => self::html(self::league(self::TWELVE, overall: true, faster: true), self::ANA),
            'switch' => self::html(self::league(['Competitive', 'Relaxed'])),
            'sides' => array_map(self::sides(...), [0, 1, 2]),
        ], JSON_THROW_ON_ERROR));
        $process->mustRun();

        self::assertSame([
            // An arrow, up to the last one, where it is off and does nothing
            'next' => ['?division=12', 'Division 12 of 12', 'Family and Friends', 'league-division-12', ['12'], ['false', 'true']],
            'nextAtTheEnd' => ['?division=12', 'Division 12 of 12', 'Family and Friends', 'league-division-12', ['12'], ['false', 'true']],
            'previous' => ['?division=11', 'Your division · 11 of 12', 'Newcomers South', 'league-division-11', ['11'], ['false', 'false']],
            'overall' => ['?division=overall', '24 players', 'Overall', 'league-division-overall', ['overall'], ['true', 'false']],
            'chosen' => ['?division=3', 'Division 3 of 12', 'Advanced South', 'league-division-3', ['3'], ['false', 'false']],
            'steps' => 1,
            'languages' => '?division=3',
            'newTab' => [false, '?division=3'],
            // A live update: the same table is no change after all that, a new one keeps the choice
            'sameIsNoChange' => false,
            'whileTheListIsOpen' => [false, 0, 1],
            'newIsAChange' => true,
            'afterTheSwap' => ['?division=3', 'Division 3 of 12', 'Advanced South', 'league-division-3', ['3'], ['false', 'false']],
            'switch' => ['?division=2', null, null, 'league-division-2', ['2'], []],
            // The last side has none after it: its arrow is off, so the button has the keyboard
            'sides' => [['?table=side-1', 'arrow 1'], ['?table=side-2', 'button'], ['?table=side-0', 'button']],
            // One date of the side that is open, then another side: the dates of the first one go
            'lost' => [
                ['A side with a long name 0', ['table=side-0', 'table=side-0&round=2'], ['true', 'false'], 2],
                ['A side with a long name 2', ['table=side-2'], ['false', 'true'], 0],
            ],
            'addressAfterLost' => '',
            'liveOverTheWords' => false,
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /**
     * The switcher of a league shown in parts (league/_parts.html.twig) with long names, one of three open.
     */
    private static function sides(int $opened): string
    {
        $address = static fn (int $side): string => '/en/leagues/made-up?table=side-' . $side;
        $list = self::getContainer()->get(Environment::class)->render('league/_choice_button.html.twig', [
            'label' => 'Tables of the league',
            'at' => $opened,
            'rows' => array_map(static fn (int $side): array => [
                'name' => 'A side with a long name ' . $side,
                'href' => $address($side),
                'line' => 'Tables of the league',
                'attributes' => ['data-league-part-link' => 'side-' . $side],
            ], [0, 1, 2]),
            'previous' => 'Previous table',
            'next' => 'Next table',
            'attributes' => ['step_back' => ['data-league-part-step' => '-1'], 'step_on' => ['data-league-part-step' => '1'], 'button' => ['data-league-part-button' => '']],
        ]);

        return sprintf('<div data-league-part="side-%d" data-league-part-page="%s" data-league-part-table="/table?table=side-%d">%s</div>', $opened, $address($opened), $opened, $list);
    }

    /**
     * Two players in every division, Ana in the eleventh (or the last one), every week counted.
     *
     * @param list<string> $names
     */
    private static function league(array $names, bool $overall = false, bool $faster = false): MadeUpLeague
    {
        $league = new MadeUpLeague(self::rules() + ($overall ? ['overall' => ['key' => 'all_results', 'params' => ['position' => 'first']]] : []), 1, 1);
        $hers = min(11, count($names));

        foreach ($names as $index => $name) {
            $number = $index + 1;
            $league->division('d' . $number, $name)
                ->team('a' . $number, $number === $hers ? 'Ana Hill' : 'Player A' . $number, 'd' . $number, $number === $hers ? [self::person()] : [])
                ->team('b' . $number, 'Player B' . $number, 'd' . $number)
                ->result(1, 'd' . $number, 'a' . $number, 3000)
                ->result(1, 'd' . $number, 'b' . $number, $faster ? 2900 : 3100);
        }

        return $league;
    }

    /**
     * @return array<string, mixed>
     */
    private static function rules(): array
    {
        return ['scoring' => ['key' => 'points_table', 'params' => ['table' => [50, 47, 45]]]];
    }

    private static function person(): LeagueViewPerson
    {
        return new LeagueViewPerson('Ana Hill', 'cz', 'ANAH', true, self::ANA);
    }

    private static function own(MadeUpLeague $league): null|string
    {
        return LeagueOwnDivision::key($league->view(self::getContainer()->get(LeagueRulesResolver::class)), self::ANA);
    }

    private static function render(MadeUpLeague $league, null|string $viewer = null, null|string $open = null): Crawler
    {
        return new Crawler(self::html($league, $viewer, $open));
    }

    private static function html(MadeUpLeague $league, null|string $viewer = null, null|string $open = null): string
    {
        $container = self::getContainer();
        $container->get('translator')->setLocale('en');
        $view = $league->view($container->get(LeagueRulesResolver::class));

        return $container->get(Environment::class)->render('league/_tables.html.twig', [
            'tables' => $container->get(LeaguePublicTablesBuilder::class)->build($view),
            'calm' => true,
            'viewer_player_id' => $viewer,
            'own_division' => $viewer === null ? null : LeagueOwnDivision::key($view, $viewer),
            'open_division' => $open,
        ]);
    }
}
