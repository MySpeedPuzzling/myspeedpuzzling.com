<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use SpeedPuzzling\Web\Tests\OwnIconFinder;
use SpeedPuzzling\Web\Value\PuzzlePickerPreset;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Error\RuntimeError;

final class IconNamedTemplateTest extends KernelTestCase
{
    private Environment $twig;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->twig = self::getContainer()->get(Environment::class);
    }

    public function testAGlyphKeepsItsClassAndABareNameIsOurOwnDrawing(): void
    {
        self::assertSame('<i class="bi bi-image me-1" aria-hidden="true"></i>', $this->render('bi-image', 'me-1'));
        self::assertSame('<i class="bi bi-image" aria-hidden="true"></i>', $this->render('bi bi-image'));
        self::assertSame('<i class="ci-time me-2" aria-hidden="true"></i>', $this->render('ci-time', 'me-2'));

        $own = new Crawler($this->render('place', 'me-1'));
        self::assertCount(1, OwnIconFinder::find($own, 'place')->filter('.bi.me-1'));

        $this->expectException(RuntimeError::class);
        $this->render('no-such-icon');
    }

    public function testEveryPresetOfThePickerHasAnIconThatCanBeDrawn(): void
    {
        foreach (PuzzlePickerPreset::cases() as $preset) {
            self::assertCount(1, (new Crawler($this->render($preset->icon())))->filter('i[aria-hidden]'), $preset->name);
        }
    }

    private function render(string $name, string $class = ''): string
    {
        return trim($this->twig->render('_icon_named.html.twig', ['name' => $name, 'class' => $class]));
    }
}
