<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * What the page of a collection, or of the solved or unsolved puzzles or a wishlist, fetches: the whole list as data and rows by their ids (docs/design-system/long-lists.md). A
 * canary that opens a collection's page asks these too - {@see self::everything()} - for whoever may open the page and whoever
 * may not. That the two say what the page says is CollectionListAnswersTest's.
 */
final class CollectionListAnswers
{
    /**
     * Both answers as one text, '' when both say there is no such list - asked for by the address of the page. The list on paper
     * comes along where it has the owner in its address: whoever may open the page may print it, nobody else
     *
     * @param list<string> $puzzleIds
     */
    public static function everything(KernelBrowser $browser, string $pageUrl, array $puzzleIds): string
    {
        $contents = [];

        foreach (['/data.json', '/rows?ids=' . implode(',', $puzzleIds)] as $answer) {
            $browser->request('GET', self::address($pageUrl) . $answer);
            $response = $browser->getResponse();
            Assert::assertContains($response->getStatusCode(), [200, 404], $answer);
            self::assertNeverKept($browser);
            $contents[] = (string) $response->getContent();
            Assert::assertSame($response->getStatusCode() === 404, end($contents) === '', "{$answer}: a refusal says nothing at all.");
        }

        Assert::assertSame($contents[0] === '', $contents[1] === '', 'The two answers do not agree on who may see the list.');

        $print = self::printAddress($pageUrl);

        if ($print !== null) {
            $browser->request('GET', $print);
            Assert::assertSame($contents[0] === '' ? 404 : 200, $browser->getResponse()->getStatusCode(), 'The paper does not agree on who may see the list.');

            if ($contents[0] !== '') {
                self::assertNeverKept($browser);
                $contents[1] .= (string) $browser->getResponse()->getContent();
            }
        }

        // Names as somebody reads them: JSON writes ě and / in another way
        return stripslashes(self::readable($contents[0])) . $contents[1];
    }

    /**
     * For a walk over many pages: is this one a collection's, or the solved or unsolved puzzles, a wishlist?
     */
    public static function areFetchedBy(string $pageUrl): bool
    {
        return preg_match('~/((puzzle-)?collection|(un)?solved-puzzles|wish-list)/[^/?]+$~', $pageUrl) === 1;
    }

    /**
     * The viewer's own view: not in a browser's memory, not in a cache between and not in a search engine - a refusal neither
     */
    public static function assertNeverKept(KernelBrowser $browser): void
    {
        $headers = $browser->getResponse()->headers;

        foreach (['no-store' => true, 'private' => true, 'public' => false, 's-maxage' => false] as $directive => $isThere) {
            Assert::assertSame($isThere, $headers->hasCacheControlDirective($directive), (string) $headers->get('Cache-Control'));
        }

        // Their addresses stand in the page
        Assert::assertSame('noindex, nofollow', $headers->get('X-Robots-Tag'));
    }

    /**
     * null = its paper is the reader's own alone (the wishlist)
     */
    public static function printAddress(string $pageUrl): null|string
    {
        $print = preg_replace(['~^/en/collection/([^/?]+)$~', '~^/en/puzzle-collection/([^/?]+)$~', '~^/en/((?:un)?solved-puzzles)/([^/?]+)$~'], ['/en/collection/$1/print', '/en/main-collection-print/$1', '/en/$1-print/$2'], $pageUrl);

        return $print === $pageUrl ? null : $print;
    }

    public static function address(string $pageUrl): string
    {
        return str_replace(['/collection/', '/puzzle-collection/', '/solved-puzzles/', '/unsolved-puzzles/', '/wish-list/'], ['/collection-list/', '/main-collection-list/', '/solved-puzzles-list/', '/unsolved-puzzles-list/', '/wishlist-list/'], $pageUrl);
    }

    /**
     * @return array<string, string> by the row's id
     */
    public static function rowsOf(Crawler $page): array
    {
        $rows = [];

        $page->filter('[data-puzzle-id][data-collection-filter-target], .collection-box')->each(static function (Crawler $row) use (&$rows): void {
            // The numbers count the lines of their own answer; opened they are the same lines. A form's token is written anew each time
            $rows[$row->attr('data-row-key') ?? $row->attr('data-puzzle-id') ?? (string) $row->attr('data-box-puzzles')] = (string) preg_replace(['~ data-lines="[^"]*"~', '~(name="_token" value=")[^"]*~'], ['', '$1'], $row->outerHtml());
        });

        return $rows;
    }

    /**
     * As `element.dataset` gives them
     *
     * @return array<string, string>
     */
    public static function dataset(Crawler $element): array
    {
        $dataset = [];

        foreach ($element->getNode(0)->attributes ?? [] as $attribute) {
            if (str_starts_with($attribute->nodeName, 'data-')) {
                $dataset[lcfirst(str_replace('-', '', ucwords(substr($attribute->nodeName, 5), '-')))] = (string) $attribute->nodeValue;
            }
        }

        return $dataset;
    }

    /**
     * @param array<mixed> $row
     * @return array<mixed>
     */
    public static function sorted(array $row): array
    {
        Assert::assertIsString($row['artists']);
        // JSON of two languages: the same list, other escapes
        $row['artists'] = json_decode($row['artists'], true, flags: JSON_THROW_ON_ERROR);
        ksort($row);

        return $row;
    }

    /**
     * @return array{rows: list<array<string, string>>, boxes: list<array{id: string, name: string, search: string, puzzles: list<string>}>}
     */
    public static function unpacked(string $json): array
    {
        $node = new ExecutableFinder()->find('node');
        Assert::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/list-rows-data-harness.mjs']);
        $process->setInput('[' . $json . ']');
        $process->mustRun();

        /** @var array{0: array{rows: list<array<string, string>>, boxes: list<array{id: string, name: string, search: string, puzzles: list<string>}>}} $unpacked */
        $unpacked = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $unpacked[0];
    }

    private static function readable(string $json): string
    {
        return $json === '' ? '' : json_encode(json_decode($json, true, flags: JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
