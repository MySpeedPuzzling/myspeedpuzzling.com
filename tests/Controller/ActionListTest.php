<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The lists behind ⋯ (DESIGN.md "The List Rule"): every line has its icon, what deletes or removes stands last after a divider,
 * the list knows what it belongs to.
 */
final class ActionListTest extends WebTestCase
{
    public function testEveryListOfThePuzzleAndPlayerPagesKeepsTheRule(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $puzzlePage = '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;
        $pages = [
            '/en/puzzle?period=all' => true,
            $puzzlePage => true,
            '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE => true,
            '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR => false,
        ];

        foreach ($pages as $page => $removes) {
            $lists = $browser->request('GET', $page)->filter('.action-list');
            self::assertResponseIsSuccessful($page);
            self::assertGreaterThan(0, $lists->count(), $page);
            $lists->each(static fn (Crawler $list) => self::assertKeepsTheRule($list, $page));
            self::assertSame($removes, $lists->filter('.action-list-danger')->count() > 0, $page);
        }

        // A moderator's own lines too
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $lists = $browser->request('GET', $puzzlePage)->filter('.more-menu .action-list');
        self::assertGreaterThan(0, $lists->filter('a[href*="/admin/"]')->count());
        $lists->each(static fn (Crawler $list) => self::assertKeepsTheRule($list, $puzzlePage . ' (moderator)'));
    }

    private static function assertKeepsTheRule(Crawler $list, string $page): void
    {
        $title = $list->attr('data-list-title');
        $where = sprintf('%s, "%s"', $page, $title);
        self::assertNotEmpty($title, $where);
        self::assertStringNotContainsString('&', $list->attr('data-list-note') ?? '', $where);
        self::assertNull($list->attr('id'), $where);

        // What each line is, in their order: an action, a divider or something that deletes
        $kinds = $list->filter('.dropdown-item, .dropdown-divider')->each(static function (Crawler $line) use ($where): string {
            $class = (string) $line->attr('class');

            if (str_contains($class, 'dropdown-divider')) {
                return '-';
            }

            self::assertCount(1, $line->filter('.action-list-icon'), $where . ': ' . $line->text());
            self::assertNotSame('', $line->filter('.action-list-words')->text(), $where);

            return str_contains($class, 'action-list-danger') ? 'x' : 'a';
        });

        self::assertMatchesRegularExpression('/^a+(-a+)*(-x+)?$/', implode('', $kinds), $where);
    }
}
