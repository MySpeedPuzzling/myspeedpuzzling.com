<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Value\ShowAll;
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

    /**
     * A list with every row in the page (templates/_rows_in_steps.html.twig): "Show all" at any length, and its own script
     * looks after the focus
     */
    public function testTheEndOfAListWithAllItsRowsInThePage(): void
    {
        $render = static fn (int $total): string => self::getContainer()->get(Environment::class)->render('_rows_in_steps.html.twig', ['total' => $total]);
        $words = static fn (string $html): string => trim((string) preg_replace('/\s+/', ' ', strip_tags($html)));

        self::assertSame('', trim($render(50)));
        self::assertSame('Show 1 more 50 of 51', $words($render(51)));
        self::assertSame('Show 50 more 50 of 920. Show all', $words($render(920)));
        self::assertStringNotContainsString('data-controller', $render(920));
        // Without the script every row shows: the button would do nothing
        self::assertStringStartsWith('<div hidden ', trim($render(920)));
    }

    /**
     * The first answer hides what the script then lets wait: one number in PHP, script and styles
     */
    public function testTheStepIsTheSameEverywhere(): void
    {
        $root = dirname(__DIR__, 2);

        self::assertStringContainsString('ROWS_IN_A_STEP = ' . ShowAll::ROWS_IN_THE_PAGE . ';', (string) file_get_contents($root . '/assets/rows_in_steps.js'));
        self::assertStringContainsString('.rows-in-steps > :nth-child(n + ' . (ShowAll::ROWS_IN_THE_PAGE + 1) . ' of ', (string) file_get_contents($root . '/assets/styles/_show-more.scss'));
    }

    /**
     * The rest of a short list (templates/_show_rest.html.twig): a button for the list's own script, or the line of a <details>
     */
    public function testTheRestOfAShortList(): void
    {
        $render = static fn (array $context): string => trim(self::getContainer()->get(Environment::class)->render('_show_rest.html.twig', $context));

        $button = $render(['count' => 7, 'button' => ['data-action' => 'list#more']]);
        self::assertStringStartsWith('<button class="show-rest" type="button" data-action="list#more">', $button);
        self::assertSame('Show 7 more', trim(strip_tags($button)));

        $line = $render(['count' => 1, 'summary' => true]);
        self::assertStringStartsWith('<summary class="show-rest" data-action="click->show-rest#open">', html_entity_decode($line));
        self::assertStringEndsWith('</summary>', $line);
        self::assertSame('Show 1 more', trim(strip_tags($line)));

        self::assertSame('Show 9 more brands', trim(strip_tags($render(['count' => 9, 'words' => 'Show 9 more brands', 'summary' => true]))));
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
