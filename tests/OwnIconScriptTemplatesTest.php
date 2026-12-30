<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A script that builds its own rows takes the favourite star from a `<template>` the page printed
 * (docs/design-system/icons.md) and shows no star without it. So each template that mounts such a script prints one.
 */
final class OwnIconScriptTemplatesTest extends TestCase
{
    /**
     * @param list<string> $scripts
     */
    #[TestWith(['favoriteIcon', "own_icon('fav', 'on'", ['comparison-add', 'copuzzler-picker', 'guest-link-picker', 'partner-co-members', 'stopwatch']])]
    #[TestWith(['teamIcon', "own_icon(kind == 'pairs' ? 'pair' : 'team', 'line'", ['comparison-add']])]
    #[TestWith(['eventIcon', "own_icon('event', 'line'", ['partner-finder-gate']])]
    #[TestWith(['photoIcon', "own_icon('photo', 'line'", ['result-photos']])]
    public function testEveryPageOfAScriptWithAnIconPrintsIt(string $target, string $icon, array $scripts): void
    {
        $root = dirname(__DIR__);
        $mounted = [];

        foreach (new Finder()->files()->in($root . '/assets/controllers')->name('*_controller.js')->contains("'" . $target . "'") as $script) {
            $name = str_replace(['_controller.js', '_'], ['', '-'], $script->getFilename());

            foreach (new Finder()->files()->in($root . '/templates')->name('*.twig')->contains('~data-controller="(?:[^"]* )?' . $name . '(?: [^"]*)?"~') as $template) {
                $mounted[$name][] = $template->getFilename();

                self::assertMatchesRegularExpression(
                    '~<template data-' . $name . '-target="' . $target . '">.*' . preg_quote($icon, '~') . '.*</template>~',
                    $template->getContents(),
                    $template->getRelativePathname() . ' mounts ' . $name . ' without its icon',
                );
            }
        }

        ksort($mounted);
        self::assertSame($scripts, array_keys($mounted));
    }

    /**
     * A script of many pages that shows its icon only where the page hands it the words for it.
     */
    #[TestWith(['submit-prevention', 'still-saving-text', 'waitIcon', "own_icon('wait', 'line'"])]
    #[TestWith(['time-form-autocomplete', 'shared-code-texts', 'searchIcon', "own_icon('search', 'line'"])]
    public function testEveryPageThatHandsAScriptItsWordsPrintsTheIcon(string $script, string $words, string $target, string $icon): void
    {
        $root = dirname(__DIR__);
        self::assertStringContainsString('has' . ucfirst($target) . 'Target', (string) file_get_contents($root . '/assets/controllers/' . str_replace('-', '_', $script) . '_controller.js'));

        $pages = 0;

        foreach (new Finder()->files()->in($root . '/templates')->name('*.twig')->contains('data-' . $script . '-' . $words . '-value') as $template) {
            $pages++;
            self::assertStringContainsString(
                '<template data-' . $script . '-target="' . $target . '">{{ ' . $icon,
                $template->getContents(),
                $template->getRelativePathname() . ' hands ' . $script . ' its words without the icon',
            );
        }

        self::assertGreaterThan(0, $pages);
    }

    /**
     * An icon many scripts need is printed once for all pages, assets/own_icon.js clones it.
     */
    public function testEveryPageHasTheIconsThatScriptsTakeFromIt(): void
    {
        $root = dirname(__DIR__);
        preg_match_all("~<template data-own-icon=\"([a-z]+)\">\\{\\{ own_icon\\('\\1', 'line', 'bi'\\) }}</template>~", (string) file_get_contents($root . '/templates/base.html.twig'), $printed);
        $asked = [];

        foreach (new Finder()->files()->in($root . '/assets')->name('*.js')->contains('own_icon.js') as $script) {
            preg_match_all("~(?:ownIcon(?:Html)?\\(|menuLink\\('[a-z]+', )'([a-z]+)'~", $script->getContents(), $names);
            self::assertNotSame([], $names[1], $script->getRelativePathname());
            $asked = [...$asked, ...$names[1]];
        }

        // The hat and glasses only for somebody signed in: nobody else meets a picker of players
        $asked = array_values(array_unique($asked));
        sort($asked);
        sort($printed[1]);
        self::assertSame($printed[1], $asked);
    }

    /**
     * The participants sheet builds its whole page in scripts: sheet_icon.js clones each icon from the list the page prints.
     */
    public function testTheParticipantsSheetPrintsEveryIconItsScriptsAskFor(): void
    {
        $root = dirname(__DIR__);
        self::assertSame(1, preg_match("~for icon in \\[([^\\]]+)\\] %}<template data-sheet-icon=~", (string) file_get_contents($root . '/templates/participants_sheet/page.html.twig'), $list));
        preg_match_all("~'([a-z]+)'~", $list[1], $printed);

        $asked = [];

        foreach (new Finder()->files()->in([$root . '/assets/participants_sheet', $root . '/assets/controllers'])->path('~^(?!.*_controller\.js)|^participants_sheet_controller\.js~')->name('*.js') as $script) {
            // iconHtml('edit'), icon: 'edit', a line of an icon map (info: 'info'), a link's [url, text key, icon]
            preg_match_all("~(?:iconHtml\\(|\\bicon: |\\b(?:info|queue|change): |'link_[a-z_]+', )'([a-z]+)'~", $script->getContents(), $names);
            $asked = [...$asked, ...$names[1]];
        }

        $asked = array_values(array_unique($asked));
        sort($asked);
        self::assertSame($printed[1], $asked);
    }
}
