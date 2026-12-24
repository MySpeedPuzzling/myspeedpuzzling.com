<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * "‹ Page 3 of 24 ›" under a list cut into pages (templates/_page_numbers.html.twig): real links that keep the filters,
 * the first page only ever under its plain address.
 */
final class PageNumbersTemplateTest extends KernelTestCase
{
    private const string BRAND = '/en/puzzle/brand/ravensburger';

    /**
     * @param array<string, mixed> $context
     * @param array<string, string> $links
     */
    #[DataProvider('providePages')]
    public function testWhatItSaysAndWhereItLeads(array $context, null|string $words, array $links): void
    {
        $html = self::getContainer()->get(Environment::class)->render('_page_numbers.html.twig', $context);

        if ($words === null) {
            self::assertSame('', trim($html));

            return;
        }

        $crawler = new Crawler($html);
        self::assertSame($words, $crawler->filter('nav [aria-current="page"]')->text());

        $found = [];

        foreach ($crawler->filter('a') as $link) {
            $link = new Crawler($link);
            $rel = (string) $link->attr('rel');
            $found[$rel !== '' ? $rel : $link->text()] = (string) $link->attr('href');
        }

        self::assertSame($links, $found);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, null|string, array<string, string>}>
     */
    public static function providePages(): iterable
    {
        $brand = ['route' => 'brand_puzzles', 'page_route' => 'brand_puzzles_page', 'parameters' => ['slug' => 'ravensburger', '_locale' => 'en'], 'jumps' => true];
        $photos = ['route' => 'photo_wall', 'parameters' => ['_locale' => 'en', 'view' => 'mine']];

        yield 'one page' => [[...$photos, 'page' => 1, 'pages' => 1], null, []];
        yield 'the first' => [[...$photos, 'page' => 1, 'pages' => 9], 'Page 1 of 9', ['next' => '/en/share-my-photos?view=mine&page=2']];
        yield 'the second leads to the plain address' => [[...$photos, 'page' => 2, 'pages' => 9], 'Page 2 of 9', ['prev' => '/en/share-my-photos?view=mine', 'next' => '/en/share-my-photos?view=mine&page=3']];
        yield 'the last' => [[...$photos, 'page' => 9, 'pages' => 9], 'Page 9 of 9', ['prev' => '/en/share-my-photos?view=mine&page=8']];

        yield 'a long list of the catalogue, the first' => [[...$brand, 'page' => 1, 'pages' => 24], 'Page 1 of 24', ['next' => self::BRAND . '/page/2', 'Last' => self::BRAND . '/page/24']];
        yield 'in the middle' => [[...$brand, 'page' => 3, 'pages' => 24], 'Page 3 of 24', ['prev' => self::BRAND . '/page/2', 'next' => self::BRAND . '/page/4', 'First' => self::BRAND, 'Last' => self::BRAND . '/page/24']];
        yield 'at its end' => [[...$brand, 'page' => 24, 'pages' => 24], 'Page 24 of 24', ['prev' => self::BRAND . '/page/23', 'First' => self::BRAND]];
        yield 'six pages have both' => [[...$brand, 'page' => 2, 'pages' => 6], 'Page 2 of 6', ['prev' => self::BRAND, 'next' => self::BRAND . '/page/3', 'First' => self::BRAND, 'Last' => self::BRAND . '/page/6']];
        yield 'five are few' => [[...$brand, 'page' => 2, 'pages' => 5], 'Page 2 of 5', ['prev' => self::BRAND, 'next' => self::BRAND . '/page/3']];

        yield 'how many is not known' => [['page' => 2, 'previous' => '/mine', 'next' => '/mine?offset=40', 'nofollow' => true], 'Page 2', ['prev nofollow' => '/mine', 'next nofollow' => '/mine?offset=40']];
        yield 'not known and all there' => [['page' => 1, 'previous' => null, 'next' => null], null, []];
    }
}
