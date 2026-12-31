<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * "Drag and drop a file here" stands only where there is a mouse. Every photo field takes its words from
 * photo_stash/_drop_message.html.twig and photo_stash/_drop_button.html.twig, which have both and let the styles show one;
 * a field that writes them itself says it on a phone again.
 */
final class PhotoFieldWordsTest extends TestCase
{
    private const string MESSAGE = 'photo_stash/_drop_message.html.twig';
    private const string BUTTON = 'photo_stash/_drop_button.html.twig';

    public function testNoTemplateWritesTheWordsItself(): void
    {
        $written = [];
        $areas = 0;

        foreach (new Finder()->files()->in(dirname(__DIR__) . '/templates')->name('*.twig') as $file) {
            $template = $file->getRelativePathname();
            $contents = $file->getContents();
            $fields = preg_match_all('/<div class="file-drop-area[ "{]/', $contents);
            $areas += $fields;

            // One of each for every area
            self::assertSame($fields, substr_count($contents, "include('" . self::MESSAGE . "'"), $template);
            self::assertSame($fields, substr_count($contents, "include('" . self::BUTTON . "'"), $template);

            if (in_array($template, [self::MESSAGE, self::BUTTON], true) === false && preg_match('/class="file-drop-(message|btn)|forms\.choose_file/', $contents) === 1) {
                $written[] = $template;
            }
        }

        self::assertGreaterThan(4, $areas);
        self::assertSame([], $written);
    }

    public function testTheStylesShowOneOfTheTwo(): void
    {
        $styles = (string) file_get_contents(dirname(__DIR__) . '/assets/styles/components/_forms.scss');

        self::assertStringContainsString("@media (hover: none) and (pointer: coarse) {\n  .drop-words-mouse { display: none; }", $styles);
        self::assertStringContainsString("@media not all and (hover: none) and (pointer: coarse) {\n  .drop-words-touch { display: none; }", $styles);
    }
}
