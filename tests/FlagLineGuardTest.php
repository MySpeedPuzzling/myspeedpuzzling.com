<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A flag is drawn in one way: `<span class="fi fi-cz">` (`fi fis fi-cz` for a square one). Its thin line comes from one rule in
 * app.scss, no page asks for it, so no new flag can be without it.
 */
final class FlagLineGuardTest extends TestCase
{
    /**
     * Flags from before that rule that still ask for their line with a class. The number only falls
     */
    private const int WITH_THE_OLD_CLASS = 51;

    /** @var array<string, string> file => why a flag there is a picture */
    private const array PICTURES = [
        'templates/live_results/competition_tags.html.twig' => 'printed name tags',
        'templates/live_results/name_tags.html.twig' => 'printed name tags',
        'templates/native/_face_address.html.twig' => 'the apps\' own bars take the address of a picture',
        'templates/puzzled/story.html.twig' => 'the story loads no sheet of the site',
    ];

    public function testEveryFlagHasTheLineWithoutAskingForIt(): void
    {
        $sheet = (string) file_get_contents(dirname(__DIR__) . '/assets/styles/app.scss');

        $rule = strstr($sheet, "\n:where(body:not(.links-as-before) .fi[class*=' fi-']:not(");

        self::assertIsString($rule, 'The rule is gone from app.scss');
        self::assertStringContainsString('box-shadow: $ring-flag;', (string) strstr($rule, "\n}", true));
    }

    public function testNoNewFlagAsksForItsLine(): void
    {
        $found = [];

        foreach (self::files() as $path => $contents) {
            $count = preg_match_all('/(?:\bfi\b|icon|flag)[^"`\n]*\bshadow-custom\b/', $contents);

            if ($count > 0) {
                $found[$path] = $count;
            }
        }

        self::assertLessThanOrEqual(self::WITH_THE_OLD_CLASS, array_sum($found), "`fi fi-xx` is enough, the line comes by itself\n" . print_r($found, true));
    }

    public function testNoFlagIsAPictureOrALetterOfTheKeyboard(): void
    {
        $found = [];

        foreach (self::files() as $path => $contents) {
            if (!isset(self::PICTURES[$path]) && preg_match('#[\x{1F1E6}-\x{1F1FF}]|img/flags/|build/images/\' ?~#u', $contents) === 1) {
                $found[] = $path;
            }
        }

        self::assertSame([], $found, 'Draw it as `fi fi-xx`');
    }

    /**
     * @return iterable<string, string>
     */
    private static function files(): iterable
    {
        $root = dirname(__DIR__);

        foreach (new Finder()->files()->in([$root . '/templates', $root . '/assets'])->name(['*.html.twig', '*.js'])->sortByName() as $file) {
            yield substr($file->getPathname(), strlen($root) + 1) => $file->getExtension() === 'twig' ? (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents()) : $file->getContents();
        }
    }
}
