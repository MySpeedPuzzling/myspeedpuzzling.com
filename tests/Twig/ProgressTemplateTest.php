<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Markup;

/**
 * How far something is (docs/design-system/progress.md): coral only about you, the number beside the bar, nothing said twice.
 */
final class ProgressTemplateTest extends KernelTestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->twig = self::getContainer()->get(Environment::class);
    }

    public function testTheNumberStandsOverTheBarAndTheBarIsNotReadOutAgain(): void
    {
        $line = $this->progress(['name' => 'Gold <b>', 'number' => '42 / 50', 'note' => '8 more', 'percent' => 84, 'you' => true]);

        self::assertCount(1, $line->filter('.progress-line.progress-line--you'));
        self::assertSame('Gold <b> 42 / 50', $line->filter('.progress-line__head')->text());
        self::assertSame('8 more', $line->filter('.progress-line__note')->text());
        self::assertSame('true', $line->filter('.progress-line__track')->attr('aria-hidden'));
        self::assertNull($line->filter('.progress-line__track')->attr('role'));
        self::assertSame('width: 84%', $line->filter('.progress-line__fill')->attr('style'));
    }

    public function testABarWithoutItsNumberInWordsHasANameAndAValue(): void
    {
        $line = $this->progress(['percent' => 33.337, 'label' => 'Uploading your file']);

        self::assertCount(0, $line->filter('.progress-line--you'), 'Grey unless it is about you');
        self::assertCount(0, $line->filter('.progress-line__head, .progress-line__note'));
        $track = $line->filter('.progress-line__track');
        self::assertNull($track->attr('aria-hidden'));
        self::assertSame(['progressbar', 'Uploading your file', '33'], [$track->attr('role'), $track->attr('aria-label'), $track->attr('aria-valuenow')]);
        self::assertSame('width: 33.3%', $line->filter('.progress-line__fill')->attr('style'));
    }

    public function testMoreThanAllIsAFullBar(): void
    {
        self::assertSame(
            ['width: 100%', 'width: 0%'],
            array_map(fn (int $percent): null|string => $this->progress(['percent' => $percent])->filter('.progress-line__fill')->attr('style'), [140, -5]),
        );
    }

    public function testAScriptFindsTheFilledPartAndANameMayCarryAnIcon(): void
    {
        $line = $this->progress(['name' => new Markup('<i class="bi bi-check"></i>Done', 'UTF-8'), 'percent' => 0, 'small' => true, 'class' => 'mt-3', 'fill' => ['data-x-target' => 'bar']]);

        self::assertCount(1, $line->filter('.progress-line--small.mt-3'));
        self::assertCount(1, $line->filter('.progress-line__name .bi-check'));
        self::assertSame('bar', $line->filter('.progress-line__fill')->attr('data-x-target'));
        self::assertCount(0, $line->filter('div, p'), 'Only spans: it stands in links and buttons too');
    }

    /**
     * @param array<string, mixed> $context
     */
    private function progress(array $context): Crawler
    {
        return (new Crawler('<main>' . $this->twig->render('_progress.html.twig', $context) . '</main>'))->filter('main');
    }
}
