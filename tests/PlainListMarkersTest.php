<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A plain `<ul>` / `<ol>` keeps its bullets and numbers everywhere (Jan 2026-12: "How scoring works" on the league page
 * had none - and neither had the privacy policy, the guides or any other plain list since 2026-02). The cause was
 * base.html.twig's critical CSS resetting every list (`ul,ol{…;list-style:none}`): Bootstrap's reboot restores a
 * list's margin and padding once app.css loads, but never its `list-style`, so the reset outlived the first paint. The
 * reset now covers only the header (what is painted before app.css), at zero specificity so the reboot still wins
 * margin and padding there. A component list without markers sets `list-style: none` itself (or `list-unstyled`).
 */
final class PlainListMarkersTest extends TestCase
{
    public function testTheCriticalCssResetsOnlyTheHeadersLists(): void
    {
        $base = (string) file_get_contents(__DIR__ . '/../templates/base.html.twig');
        preg_match_all('/<style>(.*?)<\/style>/s', $base, $styles);
        $css = implode("\n", $styles[1]);

        self::assertStringContainsString(':where(header) ul,:where(header) ol{margin:0;padding:0;list-style:none}', $css, 'The header\'s lists lost their reset before app.css loads');

        // No rule whose selector list names a bare `ul` or `ol` may take the markers away
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);

        foreach ($rules as [, $selectors, $body]) {
            if (preg_match('/list-style(-type)?:\s*none/', $body) !== 1) {
                continue;
            }

            foreach (explode(',', $selectors) as $selector) {
                self::assertDoesNotMatchRegularExpression('/^\s*(ul|ol)\s*$/', $selector, 'The critical CSS takes the markers off every list again: ' . trim($selectors));
            }
        }
    }
}
