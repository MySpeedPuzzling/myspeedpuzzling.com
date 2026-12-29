<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * What the page of a collection fetches: the whole list as data and rows by their ids (docs/design-system/long-lists.md). A
 * canary that opens a collection's page asks these too - {@see self::everything()} - for whoever may open the page and whoever
 * may not. That the two say what the page says is CollectionListAnswersTest's.
 */
final class CollectionListAnswers
{
    /**
     * Both answers as one text, '' when both say there is no such list - asked for by the address of the page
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

        // Names as somebody reads them: JSON writes ě and / in another way
        return stripslashes(self::readable($contents[0])) . $contents[1];
    }

    /**
     * For a walk over many pages: is this one a collection's?
     */
    public static function areFetchedBy(string $pageUrl): bool
    {
        return preg_match('~/(puzzle-)?collection/[^/?]+$~', $pageUrl) === 1;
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

    public static function address(string $pageUrl): string
    {
        return str_replace(['/collection/', '/puzzle-collection/'], ['/collection-list/', '/main-collection-list/'], $pageUrl);
    }

    private static function readable(string $json): string
    {
        return $json === '' ? '' : json_encode(json_decode($json, true, flags: JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
