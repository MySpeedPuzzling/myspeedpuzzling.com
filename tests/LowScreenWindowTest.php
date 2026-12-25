<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * On a phone on its side the buttons of a window scroll with what is in it (DESIGN.md "The Window Rule"). Two things must not
 * follow: a question, which has no × and would open without any way out in sight, and an upright phone whose keyboard makes
 * the page low (the Android app) - "landscape" for CSS, but narrow.
 */
final class LowScreenWindowTest extends TestCase
{
    private const string STYLES = __DIR__ . '/../assets/styles/';

    public function testAQuestionKeepsItsButtonsInView(): void
    {
        self::assertStringNotContainsString('$window-low-screen', $this->read('_question.scss'));
        self::assertMatchesRegularExpression('/@media #\{\$window-low-screen\} \{\s*\.modal-dialog[^{]*:not\(\.modal-question\) > \.modal-content/', $this->read('_window.scss'));
    }

    public function testAnUprightPhoneWithItsKeyboardOpenIsNoLowScreen(): void
    {
        self::assertSame(1, preg_match('/^\$window-low-screen:\s*\'\(orientation: landscape\) and \(min-width: (\d+)px\) and \(max-height: (\d+)px\)\'/m', $this->read('_variables.scss'), $size));
        self::assertGreaterThan(500, (int) $size[1], 'the widest upright phones have about 480 px');
        self::assertLessThan(500, (int) $size[2]);
    }

    private function read(string $file): string
    {
        return (string) file_get_contents(self::STYLES . $file);
    }
}
