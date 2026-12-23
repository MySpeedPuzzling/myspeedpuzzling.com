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
}
