<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Twig;

use DOMDocument;
use DOMElement;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Twig\OwnIconTwigExtension;
use SpeedPuzzling\Web\Value\OwnIconLook;
use SpeedPuzzling\Web\Value\OwnIcons;
use Twig\Environment;
use Twig\Error\RuntimeError;
use Twig\Loader\ArrayLoader;

/**
 * Our own icon set (docs/design-system/icons.md), printed by the real Twig function.
 */
final class OwnIconTwigExtensionTest extends TestCase
{
    public function testEveryIconRendersInEveryLookWithTheSameDrawing(): void
    {
        foreach (array_keys(OwnIcons::DRAWINGS) as $name) {
            $drawings = [];

            foreach (OwnIconLook::cases() as $look) {
                $html = $this->render('{{ own_icon(name, look) }}', ['name' => $name, 'look' => $look->value]);
                self::assertNotSame('', $html);
                $document = new DOMDocument();
                self::assertTrue($document->loadXML($html), "$name is not well-formed");

                $icon = $document->documentElement;
                self::assertInstanceOf(DOMElement::class, $icon);
                self::assertSame('i', $icon->tagName);
                self::assertSame('true', $icon->getAttribute('aria-hidden'));
                self::assertSame($look->cssClasses(), $icon->getAttribute('class'));

                $svg = $icon->firstElementChild;
                self::assertInstanceOf(DOMElement::class, $svg);
                self::assertGreaterThan(0, $svg->childElementCount, "$name draws nothing");
                $drawings[] = $document->saveXML($svg);
            }

            self::assertCount(1, array_unique($drawings), "$name: a script switches the look by a class, so the drawing must not change with it");
        }
    }

    /**
     * An icon is printed many times on a page: a second id is invalid, and a mask inside a `display: none` part takes
     * the drawing with it. A colour of its own would be wrong on a pill or in another look.
     */
    public function testNoDrawingHoldsAnIdOrAColour(): void
    {
        foreach (OwnIcons::DRAWINGS as $name => $drawing) {
            self::assertDoesNotMatchRegularExpression('/\bid=|url\(|href=|<(?:mask|clipPath|defs|use|style)\b/', $drawing, $name);

            preg_match_all('/ (?:fill|stroke)="([^"]*)"/', $drawing, $colours);
            self::assertSame([], array_values(array_diff($colours[1], ['currentColor', 'none'])), $name);

            preg_match_all('/ class="([^"]*)"/', $drawing, $classes);
            self::assertSame([], array_values(array_diff($classes[1], ['own-icon__tone', 'own-icon__in'])), $name);
        }
    }

    public function testAnIconIsAPlainLineUnlessToldAndTakesClasses(): void
    {
        self::assertStringStartsWith('<i class="own-icon" aria-hidden="true"><svg width="1em" height="1em" ', $this->render("{{ own_icon('photo') }}"));
        self::assertStringStartsWith('<i class="bi me-1 own-icon own-icon--soft own-icon--on" ', $this->render("{{ own_icon('photo', 'on', 'bi me-1') }}"));
        self::assertStringStartsWith('<i class="&quot;&gt;&lt;b own-icon" ', $this->render("{{ own_icon('photo', class: '\"><b') }}"));
    }

    public function testAnUnknownNameThrows(): void
    {
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('There is no own icon "hart"');

        $this->render("{{ own_icon('hart') }}");
    }

    public function testAnUnknownLookThrows(): void
    {
        $this->expectException(RuntimeError::class);
        $this->expectExceptionMessage('"red" is not a valid backing value');

        $this->render("{{ own_icon('wish', 'red') }}");
    }

    /**
     * @param array<string, string> $context
     */
    private function render(string $template, array $context = []): string
    {
        $twig = new Environment(new ArrayLoader(['icon' => $template]), ['strict_variables' => true]);
        $twig->addExtension(new OwnIconTwigExtension());

        return $twig->render('icon', $context);
    }
}
