<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Large letters in the apps (docs/features/mobile-apps/native-chrome.md "Large letters: one place"): only the words grow there, so
 * <html> says how large they are and the styles ask for it with the mixin large-letters. How it looks is seen on a phone only.
 */
final class LetterSizeScriptTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    public function testThePageSaysHowLargeTheLettersAre(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/letter-size-harness.mjs']);
        $process->setTimeout(90);
        $process->mustRun();

        self::assertSame([
            // The size in percent => [the step, the exact size]
            'sizes' => [
                85 => [null, ''],
                100 => [null, ''],
                104 => [null, ''],
                112 => ['115', '1.12'],
                115 => ['115', '1.15'],
                124 => ['130', '1.24'],
                130 => ['130', '1.3'],
                135 => ['165', '1.35'],
                150 => ['165', '1.5'],
                165 => ['165', '1.65'],
                180 => ['200', '1.8'],
                200 => ['200', '2'],
                230 => ['200', '2.3'],
            ],
            // What a line height with a unit is multiplied by: on the phones it grows with the words
            'lines' => ['ipad' => '1.65', 'normal' => '', 'phones' => '1'],
            'changed' => ['165', '1.5'],
            'changedBack' => [null, ''],
            'pageGone' => ['200', '2'],
            'watched' => 1,
            'withoutObserver' => ['130', '1.3'],
            'menu' => ['normal' => '', 'iphone' => 'has-large-letters is-large-text', 'android' => 'has-large-letters is-large-text'],
        ], json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testTheStylesKnowTheSameSteps(): void
    {
        self::assertSame(1, preg_match('/\$letter-steps: ([\d, ]+);/', $this->read('assets/styles/_mixins.scss'), $steps));
        preg_match_all("/'(\d+)'/", $this->read('templates/_letter_size.html.twig'), $said);

        self::assertSame(explode(', ', $steps[1]), $said[1]);
    }

    public function testOnlyTheAppsMeasureAndBeforeAnythingIsDrawn(): void
    {
        self::assertStringContainsString(
            "data-datepicker-clear=\"{{ 'forms.clear'|trans }}\">{{ is_native_app() ? include('_letter_size.html.twig', with_context = false) }}\n",
            $this->read('templates/base.html.twig'),
            'First in the <body>: the iPhone sets the size on it',
        );
        // The menu under the page has a layout of its own, and only the apps open it
        self::assertMatchesRegularExpression(
            '/<body[^\n]*>\s*(\{#[^\n]*#\}\s*)?\{\{ include\(\'_letter_size\.html\.twig\', with_context = false\) \}\}/',
            $this->read('templates/native/side_menu.html.twig'),
        );
    }

    private function read(string $path): string
    {
        $content = file_get_contents(self::ROOT . '/' . $path);
        self::assertIsString($content);

        return $content;
    }
}
