<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\Leagues\LeagueWords;
use SpeedPuzzling\Web\Tests\Controller\InternalApi\InternalApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Week or Round" (docs/features/leagues/moving-divisions.md Part 4): a league calls a date of its season a week (as
 * always) or a round. Every league text that says week has its round twin under `league_round.<key>` in every locale,
 * reached only through LeagueWords / `league_trans`; a round league's pages, fragment, embed, JSON and organiser pages
 * never say week.
 */
final class LeagueSeasonWordTest extends WebTestCase
{
    use InternalApiRequests;

    private const array LOCALES = ['en', 'cs', 'de', 'es', 'fr', 'ja'];

    /**
     * What each locale's week texts say for a week - a twin that still says it was not translated to the league's word.
     */
    private const array WEEK_STEMS = [
        'en' => '/\bweek/iu',
        'cs' => '/týd/iu',
        'de' => '/woche/iu',
        'es' => '/semana/iu',
        'fr' => '/semaine/iu',
        'ja' => '/週/u',
    ];

    /**
     * Texts that say week in some league block and need no twin: no single league is there to say its word (a new
     * league's rules, the choice itself), or the week is the calendar's (a night whose day is not known yet).
     */
    private const array WEEK_WITHOUT_TWIN = [
        'league_manage.new.rules_later',
        'league_manage.rules.season_word.help',
        'league_manage.rules.season_word.week',
        'league_manage.weeks.night_day_unknown_help',
    ];

    /**
     * Blocks never about one season's dates: the wizard makes week leagues, a ranking over time has no weeks.
     */
    private const array BLOCKS_WITHOUT_TWINS = ['league_wizard.', 'league_ranking.', LeagueWords::ROUND_ROOT . '.'];

    /**
     * Every twin has its source text and is there in every locale, with the same placeholders and plural intervals; no
     * twin still says week.
     */
    public function testEveryTwinIsThereInEveryLocaleWithTheSamePlaceholders(): void
    {
        self::bootKernel();
        $translator = self::translator();
        $twins = self::twins($translator);
        self::assertGreaterThan(150, count($twins));

        foreach (self::LOCALES as $locale) {
            $catalogue = $translator->getCatalogue($locale);

            foreach ($twins as $key) {
                $twin = LeagueWords::ROUND_ROOT . '.' . $key;
                self::assertTrue($catalogue->defines($key), sprintf('%s: the twin %s has no source text', $locale, $twin));
                self::assertTrue($catalogue->defines($twin), sprintf('%s: %s has no round twin', $locale, $key));
                $source = $catalogue->get($key);
                $round = $catalogue->get($twin);
                self::assertSame(self::placeholders($source), self::placeholders($round), sprintf('%s: %s has other placeholders than its source', $locale, $twin));
                self::assertSame(self::intervals($source), self::intervals($round), sprintf('%s: %s has other plural forms than its source', $locale, $twin));
                self::assertDoesNotMatchRegularExpression(self::WEEK_STEMS[$locale], (string) preg_replace('/%[a-z_]+%/i', '', $round), sprintf('%s: %s still says week', $locale, $twin));
            }
        }
    }

    /**
     * The other way round: a league text that says week in any locale (its placeholders aside) has its twin - a new
     * text saying week gets one, or a round league would say week.
     */
    public function testEveryLeagueTextSayingWeekHasItsTwin(): void
    {
        self::bootKernel();
        $translator = self::translator();
        $twins = self::twins($translator);
        $missing = [];

        foreach (self::LOCALES as $locale) {
            foreach ($translator->getCatalogue($locale)->all('messages') as $id => $text) {
                $id = (string) $id;

                if (!str_starts_with($id, 'league') || in_array($id, $twins, true) || in_array($id, self::WEEK_WITHOUT_TWIN, true)) {
                    continue;
                }

                foreach (self::BLOCKS_WITHOUT_TWINS as $block) {
                    if (str_starts_with($id, $block)) {
                        continue 2;
                    }
                }

                if (is_string($text) && preg_match(self::WEEK_STEMS[$locale], (string) preg_replace('/%[a-z_]+%/i', '', $text)) === 1) {
                    $missing[] = $locale . ': ' . $id;
                }
            }
        }

        self::assertSame([], $missing, 'League texts that say week without a round twin (league_round.<key>)');
    }

    /**
     * A template never translates a text that has a round twin directly - only `league_trans` picks the league's word.
     */
    public function testNoTemplateTranslatesATwinnedTextDirectly(): void
    {
        self::bootKernel();
        $translator = self::translator();
        $twins = self::twins($translator);
        $direct = [];

        foreach ((new Finder())->files()->in(dirname(__DIR__, 3) . '/templates')->name('*.twig') as $file) {
            $source = $file->getContents();

            // 'league_public.key.x'|trans
            preg_match_all('/\'([a-z0-9_.]+)\'\s*\|\s*trans\b/', $source, $literals);

            foreach ($literals[1] as $key) {
                if (in_array($key, $twins, true)) {
                    $direct[] = $file->getRelativePathname() . ': ' . $key;
                }
            }

            // ('league_manage.rules.family.' ~ family)|trans, (cond ? 'a' : 'b')|trans
            preg_match_all('/\((?:[^()]|\([^()]*\))*\)\s*\|\s*trans\b/', $source, $groups);

            foreach ($groups[0] as $group) {
                preg_match_all('/\'([a-z0-9_.]+)\'(\s*~)?/', $group, $inside, PREG_SET_ORDER);

                foreach ($inside as $literal) {
                    $concatenated = ($literal[2] ?? '') !== '';

                    foreach ($twins as $key) {
                        if ($key === $literal[1] || ($concatenated && str_starts_with($key, $literal[1]))) {
                            $direct[] = $file->getRelativePathname() . ': ' . $literal[1] . ($concatenated ? '…' : '');

                            break;
                        }
                    }
                }
            }
        }

        self::assertSame([], $direct, 'Texts with a round twin translated with |trans instead of |league_trans');
    }

    /**
     * The Brookfield pairs league (two divisions, make-up night, awards) switched to rounds through the internal API: its
     * public page, table fragment, embed and JSON, and every organiser page, say round - never week - in English.
     */
    public function testARoundLeagueNeverSaysWeek(): void
    {
        $browser = self::createClient();
        $patched = self::callInternalApi($browser, 'PATCH', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS, ['rules' => [LeagueRules::SEASON_WORD => LeagueSeasonWord::Round->value]]);
        self::assertIsArray($patched['rules'] ?? null);
        self::assertSame(LeagueSeasonWord::Round->value, $patched['rules'][LeagueRules::SEASON_WORD] ?? null);

        $league = LeagueFixture::LEAGUE_PAIRS;
        $router = self::getContainer()->get(RouterInterface::class);
        $pages = [
            $router->generate('league_detail', ['slug' => LeagueFixture::LEAGUE_PAIRS_SLUG, '_locale' => 'en']),
            $router->generate('league_table', ['leagueId' => $league, '_locale' => 'en']),
            '/embed/league/' . $league . '/en',
        ];
        $saidWeek = [];

        foreach ($pages as $url) {
            $saidWeek = [...$saidWeek, ...$this->weekWordsOn($browser, $url)];
        }

        $browser->request('GET', '/api/leagues/' . $league);
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsArray($json);
        array_walk_recursive($json, static function (mixed $value, int|string $key) use (&$saidWeek): void {
            if (is_string($value) && preg_match('/\bweeks?\b/i', $value) === 1 && $key !== 'description') {
                $saidWeek[] = '/api/leagues: ' . $key . ' = ' . $value;
            }
        });

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $saidWeek = [...$saidWeek, ...$this->weekWordsOn($browser, $pages[0])];

        foreach (['league_manage', 'league_settings', 'league_divisions_groups', 'league_weeks', 'league_add_rounds', 'league_teams', 'league_puzzles', 'league_puzzle_plan', 'league_roster_import'] as $route) {
            $url = $router->generate($route, ['leagueId' => $league, '_locale' => 'en']) . ($route === 'league_add_rounds' ? '?competition=' . LeagueFixture::VENUE_A : '');
            $saidWeek = [...$saidWeek, ...$this->weekWordsOn($browser, $url)];
        }

        // The other locales: the public page and the organiser pages with the most league texts
        foreach (array_diff(self::LOCALES, ['en']) as $locale) {
            $urls = [
                $router->generate('league_detail', ['slug' => LeagueFixture::LEAGUE_PAIRS_SLUG, '_locale' => $locale]),
                ...array_map(static fn (string $route): string => $router->generate($route, ['leagueId' => $league, '_locale' => $locale]), ['league_manage', 'league_settings', 'league_weeks', 'league_teams']),
            ];

            foreach ($urls as $url) {
                $saidWeek = [...$saidWeek, ...$this->weekWordsOn($browser, $url, self::WEEK_STEMS[$locale])];
            }
        }

        self::assertSame([], $saidWeek);

        // The settings page offers the choice, the round chosen
        $settings = $browser->request('GET', $router->generate('league_settings', ['leagueId' => $league, '_locale' => 'en']));
        self::assertSame(LeagueSeasonWord::Round->value, $settings->filter('input[name$="[rules][seasonWord]"]:checked')->attr('value'));
    }

    /**
     * Saved on the settings page: Week back again - stored as nothing (a week league's rules as always).
     */
    public function testTheSettingsPageSwitchesBackToWeek(): void
    {
        $browser = self::createClient();
        self::callInternalApi($browser, 'PATCH', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS, ['rules' => [LeagueRules::SEASON_WORD => LeagueSeasonWord::Round->value]]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $page = $browser->request('GET', self::getContainer()->get(RouterInterface::class)->generate('league_settings', ['leagueId' => LeagueFixture::LEAGUE_PAIRS, '_locale' => 'en']));
        $form = $page->filter('[data-league-settings-save]')->form();
        $form[$form->getFormNode()->getAttribute('name') . '[rules][seasonWord]'] = LeagueSeasonWord::Week->value;
        $browser->submit($form);

        self::assertResponseStatusCodeSame(303);
        $saved = $browser->followRedirect();
        self::assertSame('Week', trim($saved->filter('[data-league-season-word] .mng-setting-value')->text()));
        $read = self::callInternalApi($browser, 'GET', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertIsArray($read['rules'] ?? null);
        self::assertArrayNotHasKey(LeagueRules::SEASON_WORD, $read['rules']);

        $refused = self::callInternalApi($browser, 'PATCH', '/internal-api/leagues/' . LeagueFixture::LEAGUE_PAIRS, ['rules' => [LeagueRules::SEASON_WORD => 'month']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_rule', $refused['code'] ?? null);
        self::assertSame(LeagueRules::SEASON_WORD, $refused['field'] ?? null);
    }

    /**
     * @return list<string> what a page shows (text, titles, labels, placeholders, confirmations) that says week
     */
    private function weekWordsOn(KernelBrowser $browser, string $url, string $week = '/\\bweeks?\\b/iu'): array
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $main = $crawler->filter('main');
        $root = $main->count() > 0 ? $main : $crawler->filter('body');
        $found = [];

        // The choice itself names both words
        foreach ($root->filter('script, style, noscript, [data-league-season-word]') as $node) {
            $node->parentNode?->removeChild($node);
        }

        $texts = [$root->text('', true), $crawler->filter('head > title')->text('')];

        foreach (['title', 'aria-label', 'placeholder', 'alt', 'value'] as $attribute) {
            $root->filter('[' . $attribute . ']')->each(static function (Crawler $node) use (&$texts, $attribute): void {
                if ($attribute !== 'value' || in_array($node->nodeName(), ['button', 'option'], true) || $node->attr('type') === 'submit') {
                    $texts[] = (string) $node->attr($attribute);
                }
            });
        }

        $root->filter('*')->each(static function (Crawler $node) use (&$texts): void {
            $element = $node->getNode(0);

            if ($element instanceof \DOMElement) {
                foreach ($element->attributes as $attribute) {
                    // Sentences a script shows (confirmations, texts handed to a controller) - never ids
                    if (str_starts_with($attribute->name, 'data-') && (str_contains($attribute->name, 'confirm') || str_contains($attribute->value, ' '))) {
                        $texts[] = $attribute->value;
                    }
                }
            }
        });

        foreach ($texts as $text) {
            // What organisers typed (the description, the events' own round names) is theirs
            $text = str_replace($this->typedByOrganisers(), '', $text);

            if (preg_match_all($week, $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [$match, $offset]) {
                    $found[] = $url . ': ' . trim(substr($text, max(0, $offset - 40), strlen($match) + 80));
                }
            }
        }

        return $found;
    }

    /**
     * @return list<string>
     */
    private function typedByOrganisers(): array
    {
        /** @var list<string> $typed */
        $typed = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            "SELECT t FROM (SELECT name FROM competition_round WHERE name ~* '\\mweek' UNION SELECT description FROM league WHERE description IS NOT NULL) typed(t) ORDER BY length(t) DESC",
        );

        return $typed;
    }

    private static function translator(): TranslatorInterface&TranslatorBagInterface
    {
        return self::getContainer()->get(TranslatorInterface::class);
    }

    /**
     * @return list<string> the keys that have a round twin
     */
    private static function twins(TranslatorInterface&TranslatorBagInterface $translator): array
    {
        $prefix = LeagueWords::ROUND_ROOT . '.';
        $keys = [];

        foreach (array_keys($translator->getCatalogue('en')->all('messages')) as $id) {
            if (str_starts_with($id, $prefix)) {
                $keys[] = substr($id, strlen($prefix));
            }
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private static function placeholders(string $message): array
    {
        preg_match_all('/%[a-z_]+%/i', $message, $matches);
        $found = array_values(array_unique($matches[0]));
        sort($found);

        return $found;
    }

    /**
     * @return list<string>
     */
    private static function intervals(string $message): array
    {
        if (!str_contains($message, '|')) {
            return [];
        }

        return array_map(static fn (string $part): string => preg_match('/^\s*([{\[\]][^}\]\[]*[}\]\[])/', $part, $m) === 1 ? $m[1] : '', explode('|', $message));
    }
}
