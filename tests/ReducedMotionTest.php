<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Less motion when the visitor asked their system for it (Android "Remove animations", iOS "Reduce Motion", desktop
 * settings): the stylesheet's global reset (assets/styles/_reduced-motion.scss) and the scripts' helper
 * (assets/reduced_motion.js) - docs/features/mobile-apps/research/I-native-menu-and-motion.md §3.3, Jan 2026-12-11.
 */
final class ReducedMotionTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    public function testTheResetComesLastSoNothingOverridesIt(): void
    {
        $app = (string) file_get_contents(self::ROOT . '/assets/styles/app.scss');
        $reset = strpos($app, "@import 'reduced-motion';");

        self::assertNotFalse($reset, 'app.scss imports the reduced-motion reset');

        $after = substr($app, $reset + strlen("@import 'reduced-motion';"));
        self::assertDoesNotMatchRegularExpression('/@import|@use/', $after, 'Nothing is imported after the reset');
        // Only the asset-generation lever may follow, and it sets no motion
        self::assertDoesNotMatchRegularExpression('/animation|transition/', (string) preg_replace('~//[^\n]*~', '', $after));
    }

    /** Else a height set by a script is a transition too, and measured right after it is still the old one */
    public function testOnlyADeclaredTransitionIsOne(): void
    {
        $app = (string) preg_replace('~//[^\n]*~', '', (string) file_get_contents(self::ROOT . '/assets/styles/app.scss'));
        $first = strpos($app, "@import 'reduced-motion-first';");

        self::assertNotFalse($first);
        // Only what Sass reads and nothing that makes a style stands before it: `*` gives way to a rule that weighs nothing either
        self::assertSame(1, preg_match('/^(?:\s*@import \'(?:user-variables|variables|mixins|utilities|bootstrap\/scss\/(?:mixins\/banner|functions|variables|maps|mixins|utilities))\';)*\s*$/', substr($app, 0, $first)));

        $styles = (string) preg_replace('~//[^\n]*~', '', (string) file_get_contents(self::ROOT . '/assets/styles/_reduced-motion-first.scss'));
        self::assertMatchesRegularExpression('/^\s*@media \(prefers-reduced-motion: reduce\) \{\s*\*,\s*::before,\s*::after \{\s*transition-property: none;\s*\}\s*\}\s*$/', $styles);
    }

    public function testTheResetEndsMotionWithoutSilencingTheEndEvents(): void
    {
        $reset = (string) file_get_contents(self::ROOT . '/assets/styles/_reduced-motion.scss');

        self::assertStringContainsString('@media (prefers-reduced-motion: reduce)', $reset);
        // .01ms, never none: Bootstrap modals and our controllers wait for transitionend / animationend
        self::assertStringContainsString('animation-duration: .01ms !important', $reset);
        self::assertStringContainsString('transition-duration: .01ms !important', $reset);
        self::assertStringContainsString('animation-iteration-count: 1 !important', $reset);
        self::assertStringNotContainsString('animation: none', $reset);
        self::assertStringNotContainsString('transition: none', $reset);
        // Busy indicators keep turning
        self::assertStringContainsString('.spinner-border', $reset);
        self::assertStringContainsString('.btn-ring', $reset);
        // The same ring drawn by the stylesheet (_times.scss)
        self::assertStringContainsString('.lb-reveal-icon, .lb-gap-button[data-bringing]', $reset);
    }

    /**
     * A tapped link's page starts at its top at once: the page glides only while Turbo shows no other page (`aria-busy` on
     * <html>). `:where()` keeps the rule as weak as a plain `html`, so the apps' `html.native-app` and the reset win.
     */
    public function testThePageGlidesOnlyWithinItself(): void
    {
        $app = (string) preg_replace('~//[^\n]*~', '', (string) file_get_contents(self::ROOT . '/assets/styles/app.scss'));

        self::assertSame(1, preg_match_all('/(?<!over)scroll-behavior/', $app));
        self::assertMatchesRegularExpression(
            '/@media \(prefers-reduced-motion: no-preference\) \{\s*html:where\(:not\(\[aria-busy\]\)\) \{\s*scroll-behavior: smooth;/',
            $app,
        );
    }

    public function testNoScriptGlidesWithoutAskingFirst(): void
    {
        $offending = [];

        foreach ((new Finder())->files()->in(self::ROOT . '/assets')->name('*.js')->exclude('vendor') as $file) {
            if (preg_match("/behavior:\\s*['\"]smooth['\"]/", $file->getContents()) === 1) {
                $offending[] = $file->getRelativePathname();
            }
        }

        self::assertSame([], $offending, 'A smooth scroll takes its behavior from scrollBehavior() in assets/reduced_motion.js');
    }
}
