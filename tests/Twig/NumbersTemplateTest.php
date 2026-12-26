<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Markup;

/**
 * A few numbers at a glance (docs/design-system/numbers.md): yours first, a change never told by its colour alone.
 */
final class NumbersTemplateTest extends KernelTestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->twig = self::getContainer()->get(Environment::class);
    }

    public function testAChangeHasItsArrowAndItsWordsNextToTheColour(): void
    {
        $changes = [];

        foreach ([3, -3, 0] as $by) {
            $card = $this->numbers(['items' => [
                ['label' => 'Pieces', 'value' => '1,000', 'change' => ['by' => $by, 'amount' => (string) abs($by), 'than' => 'vs 2025']],
            ]]);
            $changes[] = $card->filter('.numbers-change')->attr('class') . ': ' . $card->filter('.numbers-change')->text();
        }

        self::assertSame([
            'numbers-change is-up: ▲Up 3 vs 2025',
            'numbers-change is-down: ▼Down 3 vs 2025',
            'numbers-change is-same: ±Same 0 vs 2025',
        ], $changes);
    }

    public function testYourOwnNumberStandsFirstAndIsNotCountedAmongTheOthers(): void
    {
        $card = $this->numbers([
            'items' => [
                ['icon' => 'time', 'label' => 'Median', 'value' => '00:50:00'],
                ['label' => 'Average', 'value' => '00:55:00'],
            ],
            'own' => ['icon' => 'best', 'label' => 'Your best', 'value' => '00:40:00', 'sub' => '#3 of 12'],
        ]);

        self::assertSame(['Your best', 'Median', 'Average'], $card->filter('dt')->each(static fn (Crawler $label): string => $label->text()));
        self::assertSame('00:40:00', $card->filter('dl > .numbers__own .numbers__value')->text());
        self::assertSame('#3 of 12', $card->filter('dl > .numbers__own .numbers__sub')->text());
        self::assertCount(1, $card->filter('.numbers__grid--2'), 'Two others side by side under it');
    }

    public function testYourOwnNumberCanLeadToItsRow(): void
    {
        $card = $this->numbers([
            'items' => [['icon' => 'stat-med', 'label' => 'Median', 'value' => '00:50:00']],
            'own' => ['label' => 'Your best', 'value' => '00:40:00', 'link' => ['href' => '#row-"1"', 'data-controller' => 'jump-link']],
        ]);

        // A list of terms takes no link around its cells: the word is the link, the style lays it over the whole line
        $link = $card->filter('dl > .numbers__own > dt > a');
        self::assertSame('Your best', $link->text());
        self::assertSame('#row-"1"', $link->attr('href'));
        self::assertSame('jump-link', $link->attr('data-controller'));
        self::assertSame('/stat-icons-sprite.svg#stat-med', $card->filter('dt svg use')->attr('href'));
    }

    public function testANumberAboutAThingHasItsPictureAndALinkOverTheWholeOfIt(): void
    {
        $card = $this->numbers(['items' => [
            ['label' => 'Biggest', 'value' => '2,000 pieces'],
            [
                'label' => 'Most solved',
                'value' => '7×',
                'sub' => new Markup('<a class="numbers__link" href="/en/puzzle/1">Harbour Lights</a>', 'UTF-8'),
                'picture' => new Markup('<img src="/box.webp" alt="">', 'UTF-8'),
            ],
        ]]);

        self::assertCount(1, $card->filter('.numbers__picture'));
        self::assertCount(1, $card->filter('dl > .has-picture > dt + .numbers__picture > img[alt=""]'));
        self::assertSame('Harbour Lights', $card->filter('.has-picture > .numbers__sub > a.numbers__link')->text());
    }

    public function testANumberThatIsAChangeItselfIsGreenOrRed(): void
    {
        $card = $this->numbers(['items' => [
            ['label' => 'Form', 'value' => '↑ 5 %', 'direction' => 'up'],
            ['label' => 'Form', 'value' => '↓ 5 %', 'direction' => 'down'],
            ['label' => 'Pieces', 'value' => '500'],
        ]]);

        self::assertSame(['numbers__value is-up', 'numbers__value is-down', 'numbers__value'], $card->filter('dd')->extract(['class']));
    }

    public function testOnlyWhatANumberHasIsPrintedAndTextIsEscaped(): void
    {
        $card = $this->numbers([
            'items' => [
                ['label' => '<b>Pieces</b>', 'value' => new Markup('<span class="text-nowrap">15 h</span> <span class="text-nowrap">51 min</span>', 'UTF-8'), 'sub' => null, 'change' => null, 'testid' => 'time'],
            ],
            'attributes' => ['data-testid' => 'tiles', 'aria-label' => '"quoted"'],
        ]);

        self::assertSame('<b>Pieces</b>', $card->filter('dt')->text());
        self::assertCount(2, $card->filter('[data-testid="time"] .text-nowrap'), 'A long time breaks between hours and minutes');
        self::assertCount(0, $card->filter('.numbers__sub, .numbers-change, dt i'));
        self::assertSame('"quoted"', $card->filter('.numbers')->attr('aria-label'));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function numbers(array $parameters): Crawler
    {
        return new Crawler($this->twig->render('_numbers.html.twig', $parameters));
    }
}
