<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * The theme compiles Bootstrap with `$prefix: cz-` (assets/styles/_variables.scss), so Bootstrap's custom properties
 * are `--cz-border-color`, `--cz-btn-bg`, `--cz-table-bg`, … and nothing on the site defines a `--bs-*` one. Reading
 * `var(--bs-border-color)` gets nothing (the border or divider vanishes; with a fallback, the hard-coded value ignores
 * the theme), and setting `--bs-btn-bg` on an element does nothing, because the theme's `.btn` reads `--cz-btn-bg`.
 * No entry compiles stock Bootstrap: `compete`, `online_rounds` and `online_watch` load on top of `app`, the standing
 * embed imports the theme's variables, the display and the analytics studio load no Bootstrap at all.
 *
 * Use `var(--#{$prefix}…)` where the theme's variables are in scope, else the literal `--cz-…`. Bootstrap 5.2 has no
 * secondary-color, secondary/tertiary-bg, *-bg-subtle, *-text-emphasis or form-(in)valid-color property at all:
 * take the Sass variable (`$text-muted`, `$form-feedback-invalid-color`, `tint-color($success, 80%)`) or a
 * `--cz-gray-*` token instead.
 */
final class CssCustomPropertyPrefixTest extends TestCase
{
    /**
     * A read (`var(--bs-x`), a write (`--bs-x:`) or a JS access (`setProperty('--bs-x'`, `getPropertyValue('--bs-x'`).
     * Prose in a comment that names `--bs-*` without one of these shapes is fine.
     */
    private const string BS_PROPERTY = '/var\(\s*--bs-[\w-]+|--bs-[\w-]+\s*:|(?:setProperty|getPropertyValue|removeProperty)\(\s*[\'"`]--bs-/';

    public function testTheThemeKeepsTheCzPrefix(): void
    {
        $variables = (string) file_get_contents(__DIR__ . '/../assets/styles/_variables.scss');

        self::assertMatchesRegularExpression(
            '/^\$prefix:\s+cz- !default;/m',
            $variables,
            'The theme prefix changed - update this test and every `--cz-` literal with it',
        );
    }

    public function testNoStylesheetTemplateOrScriptUsesABsCustomProperty(): void
    {
        $finder = new Finder()
            ->files()
            ->in([__DIR__ . '/../assets', __DIR__ . '/../templates'])
            ->name(['*.scss', '*.css', '*.js', '*.twig']);

        $scanned = 0;
        $offenders = [];

        foreach ($finder as $file) {
            $scanned++;

            foreach (explode("\n", $file->getContents()) as $index => $line) {
                if (preg_match_all(self::BS_PROPERTY, $line, $matches) > 0) {
                    $offenders[] = sprintf('%s:%d %s', $file->getRelativePathname(), $index + 1, implode(', ', $matches[0]));
                }
            }
        }

        self::assertGreaterThan(100, $scanned, 'The scan found almost no files');
        self::assertSame([], $offenders, 'The theme\'s custom properties are `--cz-*` - `--bs-*` is never defined or read');
    }
}
