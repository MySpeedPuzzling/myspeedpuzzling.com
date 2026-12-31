<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Value\RememberedFilters;
use SpeedPuzzling\Web\Value\RememberedFiltersCookie;
use SpeedPuzzling\Web\Value\RememberedLists;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

/**
 * Which cookie the server takes, and which it passes over: then the page asks once more, as it did before there was one
 */
final class RememberedFiltersCookieTest extends KernelTestCase
{
    private const string PLAYER = '018d0000-0000-0000-0000-00000000ada1';

    private const array ENTRY = ['chosen' => 'condition=new&difficulty%5B0%5D=1', 'seen' => ['newest' => '', 'rows' => 0], 'player' => self::PLAYER, 'again' => false];

    public function testAPageTheBrowserLoadsItselfHasIt(): void
    {
        $kept = $this->read(self::ENTRY);
        self::assertSame(self::ENTRY['chosen'], $kept?->chosen);
        self::assertTrue($kept->isOf(self::PLAYER));
        self::assertNotNull($this->read(self::ENTRY, '?return=x&utm_source=y'), 'No filter of this list');
    }

    /**
     * @return iterable<string, array{mixed, 1?: string, 2?: string, 3?: null|string, 4?: string}>
     */
    public static function passedOver(): iterable
    {
        yield 'a filter in the address wins' => [self::ENTRY, '?condition=like_new'];
        yield 'a link somebody sent, with the very same ones' => [self::ENTRY, '?' . self::ENTRY['chosen']];
        yield 'loaded again with another filter' => [['again' => true] + self::ENTRY, '?' . self::ENTRY['chosen'] . '&sort=price_asc'];
        yield 'loaded again with a search' => [['again' => true] + self::ENTRY, '?' . self::ENTRY['chosen'] . '&search=eva'];
        yield 'Turbo' => [self::ENTRY, '', 'GET', 'cors'];
        yield 'an old browser' => [self::ENTRY, '', 'GET', null];
        yield 'a form' => [self::ENTRY, '', 'POST'];
        yield 'a private collection' => [['private' => ['collection' => 'none', 'own' => []]] + self::ENTRY];
        yield 'an own field' => [['private' => ['collection' => null, 'own' => ['018d0000-0000-0000-0000-00000000f1e1' => 'none']]] + self::ENTRY];
        yield 'puzzles from a collection of one\'s own' => [['chosen' => 'list=collection%3A018d0000-0000-0000-0000-00000000c011'] + self::ENTRY, '', 'GET', 'navigate', 'puzzles'];
        yield 'too long' => [['chosen' => 'manufacturer=' . str_repeat('a', 2000)] + self::ENTRY];
        yield 'an array' => [null];
        yield 'nothing' => [''];
        yield 'no entry' => [['chosen' => 1] + self::ENTRY];
    }

    #[DataProvider('passedOver')]
    public function testItIsPassedOver(mixed $entry, string $query = '', string $method = 'GET', null|string $mode = 'navigate', string $list = 'marketplace'): void
    {
        self::assertNull($this->read($entry, $query, $method, $mode, $list));
    }

    public function testAPageLoadedAgainHasTheKeptOnesInItsAddress(): void
    {
        $again = ['again' => true] + self::ENTRY;
        self::assertNotNull($this->read($again, '?' . $again['chosen']));
        self::assertNotNull($this->read($again, '?difficulty%5B%5D=1&condition=new&shipToMyCountry=0&search=&return=x'), 'As a Live component writes them');
        self::assertNotNull($this->read($again), 'Pulled to refresh on Android');
    }

    /**
     * A cookie goes along to everything below its path, so one request must not collect those of several lists. The times of a puzzle are
     * below the puzzle database, all others stand apart
     */
    public function testNoListIsBelowAnother(): void
    {
        $routes = self::getContainer()->get(RouterInterface::class)->getRouteCollection();
        $lists = [
            'results' => '~^player_results\.~', 'marketplace' => '~^marketplace\.~', 'puzzles' => '~^puzzles\.~', 'times' => '~^puzzle_detail\.~',
            'rating' => '~^msp_rating_ladder\.~', 'insights' => '~^insights$~', 'players' => '~^players_directory\.~',
            'records' => '~^(records|ladder_(solo|pairs|groups)_\d+_pieces)\.~', 'level' => '~^level_leaderboard\.~',
            'achievement-points' => '~^achievement_points_leaderboard\.~', 'karma' => '~^karma_leaderboard\.~',
        ];
        $paths = [];

        foreach (array_keys(RememberedLists::FILTERS) as $list) {
            $names = $lists[$list];

            foreach ($routes as $name => $route) {
                if (preg_match($names, $name) === 1) {
                    // The cookie of the times is for every puzzle: pathOf() in assets/remembered_cookie.js
                    $paths[$list][] = $list === 'times' ? str_replace('{puzzleId}', '', $route->getPath()) : $route->getPath();
                }
            }

            self::assertCount(match ($list) {
                'insights' => 1, 'records' => 54, default => 6
            }, $paths[$list] ?? [], $list);
        }

        $below = [];

        foreach ($paths as $list => $itsPaths) {
            foreach ($itsPaths as $path) {
                foreach ($paths as $other => $otherPaths) {
                    foreach ($otherPaths as $otherPath) {
                        if ($path !== $otherPath && str_starts_with($path, rtrim($otherPath, '/') . '/')) {
                            $below[] = "{$list} below {$other}: {$path}";
                        }
                    }
                }
            }
        }

        sort($below);
        self::assertSame(['times below puzzles: /de/puzzle/', 'times below puzzles: /en/puzzle/', 'times below puzzles: /fr/puzzle/', 'times below puzzles: /ja/パズル/', 'times below puzzles: /puzzle/'], $below);
    }

    /**
     * @param mixed $entry null = `msp_kept_marketplace[]=`, a text as it is, else an entry of the browser's
     */
    private function read(mixed $entry, string $query = '', string $method = 'GET', null|string $mode = 'navigate', string $list = 'marketplace'): null|RememberedFilters
    {
        $value = $entry === null ? [''] : (is_string($entry) ? $entry : json_encode($entry, JSON_THROW_ON_ERROR));
        $request = Request::create('/en/marketplace' . $query, $method, cookies: [RememberedFiltersCookie::PREFIX . $list => $value]);
        $request->headers->set('Sec-Fetch-Mode', $mode);

        return RememberedFiltersCookie::read($request, $list);
    }
}
