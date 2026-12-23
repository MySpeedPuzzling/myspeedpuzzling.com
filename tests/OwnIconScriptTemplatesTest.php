<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A script that builds its own rows takes the favourite star from a `<template>` the page printed
 * (docs/design-system/icons.md) and shows no star without it. So each template that mounts such a script prints one.
 */
final class OwnIconScriptTemplatesTest extends TestCase
{
    public function testEveryPageOfAScriptWithAFavouriteStarPrintsIt(): void
    {
        $root = dirname(__DIR__);
        $mounted = [];

        foreach (new Finder()->files()->in($root . '/assets/controllers')->name('*_controller.js')->contains("'favoriteIcon'") as $script) {
            $name = str_replace(['_controller.js', '_'], ['', '-'], $script->getFilename());

            foreach (new Finder()->files()->in($root . '/templates')->name('*.twig')->contains('~data-controller="(?:[^"]* )?' . $name . '(?: [^"]*)?"~') as $template) {
                $mounted[$name][] = $template->getFilename();

                self::assertMatchesRegularExpression(
                    '~<template data-' . $name . '-target="favoriteIcon">.*own_icon\(\'fav\', \'on\'.*</template>~',
                    $template->getContents(),
                    $template->getRelativePathname() . ' mounts ' . $name . ' without the star',
                );
            }
        }

        ksort($mounted);
        self::assertSame(['comparison-add', 'copuzzler-picker', 'guest-link-picker', 'partner-co-members', 'stopwatch'], array_keys($mounted));
    }
}
