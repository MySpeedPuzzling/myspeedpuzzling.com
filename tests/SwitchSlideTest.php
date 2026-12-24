<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The knob of every switch slides, one value for all ($switch-slide). Bootstrap's own slide hangs on `.form-switch`, which
 * the forms' line (templates/form/_choice.html.twig) does not have: without a transition of its own its switch only jumps.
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
        yield 'Android app, whose knob also grows' => ['.field-choice--android.field-choice--switch > .form-check-input', ['transform', 'background-color', 'box-shadow']];
    }

    public function testEverySwitchOfTheWebHasTheOneSlide(): void
    {
        $variables = (string) file_get_contents(__DIR__ . '/../assets/styles/_variables.scss');

        // Bootstrap gives it to `.form-switch` (settings, filters), these two take it themselves
        self::assertMatchesRegularExpression('/^\$form-switch-transition:\s+background-position \$switch-slide, background-color \$switch-slide,/m', $variables);
        self::assertStringContainsString('@include transition($form-switch-transition);', self::rule((string) file_get_contents(self::STYLES), '.field-choice--switch > .form-check-input'));
        self::assertStringContainsString('@include transition($form-switch-transition,', self::rule((string) file_get_contents(__DIR__ . '/../assets/styles/_organizer.scss'), '.mng-switch-line'));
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
