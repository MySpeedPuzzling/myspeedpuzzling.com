<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The knob of the shared switch (templates/form/_choice.html.twig) slides. Bootstrap's own slide hangs on `.form-switch`,
 * which this line does not have, so without a transition of its own the switch only jumps.
 */
final class SwitchSlideTest extends TestCase
{
    private const string STYLES = __DIR__ . '/../assets/styles/components/_field.scss';

    /**
     * @param list<string> $moving
     */
    #[DataProvider('provideSwitches')]
    public function testTheKnobSlides(string $selector, array $moving): void
    {
        $rule = self::rule((string) file_get_contents(self::STYLES), $selector);

        foreach ($moving as $property) {
            // The mixin, not a plain `transition`: it stands still for people who asked for less motion
            self::assertMatchesRegularExpression('/@include transition\([^;]*\b' . $property . ' \$switch-slide/', $rule, $selector);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideSwitches(): iterable
    {
        yield 'web and iPhone app' => ['.field-choice--switch > .form-check-input', ['background-position', 'background-color']];
        yield 'Android app, whose knob also grows' => ['.field-choice--android.field-choice--switch > .form-check-input', ['transform', 'background-color', 'box-shadow']];
    }

    public function testTheIPhoneAppKeepsTheSlideOfTheWeb(): void
    {
        $rule = self::rule((string) file_get_contents(self::STYLES), '.field-choice--ios.field-choice--switch > .form-check-input');

        self::assertStringNotContainsString('transition', $rule);
    }

    private static function rule(string $styles, string $selector): string
    {
        self::assertSame(1, preg_match('/^' . preg_quote($selector, '/') . ' \{\n.*?^\}/ms', $styles, $found), $selector);

        return $found[0];
    }
}
