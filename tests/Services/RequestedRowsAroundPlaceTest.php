<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Value\RowsAroundPlace;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * What Back may ask for in a big collection (assets/kept_rows.js). Which of the ids are on the list: CollectionWindowTest
 */
final class RequestedRowsAroundPlaceTest extends TestCase
{
    private const string A = '01a00000-0000-7000-8000-00000000000a';
    private const string B = '01a00000-0000-7000-8000-00000000000b';

    public function testTheIdsInTheirOrder(): void
    {
        $asked = self::asked('[{"of":"results","list":"x","rows":100},{"of":"collection-place","ids":"' . self::B . '.' . strtoupper(self::A) . '.' . self::B . '","boxes":"' . self::A . '"}]');
        self::assertSame([[self::B, self::A], [self::A]], [$asked?->puzzleIds, $asked?->boxIds]);

        self::assertSame([self::A], self::asked('[{"of":"collection-place","ids":"' . self::A . '"}]')?->puzzleIds);
        self::assertCount(50, self::asked(self::entry(50))->puzzleIds ?? []);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'no header' => [''];
        yield 'no JSON' => ['['];
        yield 'a word' => ['"collection-place"'];
        yield 'words in a list' => ['["collection-place"]'];
        yield 'another list' => ['[{"of":"results","list":"x","rows":100}]'];
        yield 'no ids' => ['[{"of":"collection-place"}]'];
        yield 'none' => ['[{"of":"collection-place","ids":"","boxes":""}]'];
        yield 'only a box' => ['[{"of":"collection-place","ids":"","boxes":"' . self::A . '"}]'];
        yield 'a list for a text' => ['[{"of":"collection-place","ids":["' . self::A . '"]}]'];
        yield 'a number of boxes' => ['[{"of":"collection-place","ids":"' . self::A . '","boxes":7}]'];
        yield 'one is no id' => ['[{"of":"collection-place","ids":"' . self::A . ".' OR 1" . '"}]'];
        yield 'one too many' => [self::entry(51)];
        yield 'one too many with the box' => [self::entry(50, self::A)];
        yield 'too long' => ['[{"of":"collection-place","ids":"' . self::A . '","x":"' . str_repeat('x', 4000) . '"}]'];
    }

    #[DataProvider('refused')]
    public function testAnythingElseIsTheFirstRows(string $header): void
    {
        self::assertNull(self::asked($header));
    }

    private static function entry(int $count, string $boxes = ''): string
    {
        $ids = array_map(static fn (int $number): string => sprintf('01a00000-0000-7000-8000-%012d', $number), range(1, $count));

        return json_encode([['of' => 'collection-place', 'ids' => implode('.', $ids), 'boxes' => $boxes]], JSON_THROW_ON_ERROR);
    }

    private static function asked(string $header): null|RowsAroundPlace
    {
        $request = Request::create('/en/collection/x');
        $request->headers->set(RequestedKeptRows::HEADER, rawurlencode($header));
        $requests = new RequestStack();
        $requests->push($request);

        return new RequestedKeptRows($requests)->aroundPlace();
    }
}
