<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/**
 * The end of a list that goes on (templates/_show_more.html.twig): what it says for each kind of list.
 */
final class ShowMoreTemplateTest extends KernelTestCase
{
    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('provideLists')]
    public function testWhatStandsUnderAList(array $context, string $words): void
    {
        $html = self::getContainer()->get(Environment::class)->render('_show_more.html.twig', $context + [
            'list' => '.row',
            'button' => ['data-action' => 'live#action'],
            'show_all' => ['data-action' => 'live#action'],
        ]);

        self::assertSame($words, trim((string) preg_replace('/\s+/', ' ', strip_tags($html))));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideLists(): iterable
    {
        yield 'a list that fits' => [['step' => 50, 'shown' => 50, 'total' => 500], 'Show 50 more 50 of 500. Show all'];
        yield 'a longer one grows step by step' => [['step' => 50, 'shown' => 50, 'total' => 501], 'Show 50 more 50 of 501'];
        yield 'the last tap shows all anyway' => [['step' => 1, 'shown' => 50, 'total' => 51], 'Show 1 more 50 of 51'];
        yield 'a list that cannot show all' => [['step' => 50, 'shown' => 50, 'total' => 400, 'show_all' => null], 'Show 50 more 50 of 400'];
        yield 'how many is not known' => [[], 'Show more'];
    }

    public function testAnAddressMakesItALink(): void
    {
        $html = self::getContainer()->get(Environment::class)->render('_show_more.html.twig', [
            'list' => '.row',
            'button' => ['href' => '/en/list?offset=20&a="b"', 'rel' => 'nofollow'],
        ]);

        self::assertStringContainsString('<a class="btn btn-outline-secondary show-more-button" data-show-more-target="button" href="/en/list?offset=20&amp;a=&quot;b&quot;" rel="nofollow">', $html);
        self::assertStringNotContainsString('<button', $html);
    }
}
