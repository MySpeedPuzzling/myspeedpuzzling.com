<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The web tab bar sits at the bottom of every phone page (phase 1b, docs/features/home-feed/phase-1b-navigation.md
 * "Lifting"): anything else anchored to the bottom of the viewport would hide under it. So every `position: fixed` or
 * `sticky` rule with a `bottom` - in the styles (wherever `bottom` sits in the rule) and in a template's inline style -
 * either moves with the bar (`var(--tab-bar-height` - a fixed bar is lifted by a transform, a sticky one by its bottom
 * offset) or is listed here with the reason it does not need to.
 */
final class BottomAnchoredElementsTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    /** "file :: selector" => why it does not move with the tab bar */
    private const array ALLOWED = [
        '_web-tab-bar.scss :: .web-tab-bar' => 'the tab bar itself',
        // Sheets and dialogs above the bar: they cover it, as the apps' modal sheets do (Decisions 27)
        '_achievement-medal.scss :: #dynamic-modal-container.achievement-sheet-open .modal-dialog' => 'a modal sheet (Bootstrap modal z-index, above the bar) - covers it',
        '_xp-recap.scss :: .recap-sheet' => 'the XP recap sheet (z-index 1045) - covers the bar',
        '_multiscan.scss :: .multiscan-sheet' => 'a modal sheet (z-index 1045 over its own backdrop) - covers the bar',
        '_puzzle-search.scss :: @mixin puzzle-filters-bottom-sheet' => 'the puzzle filter sheet - offcanvas z-index (1045), covers the bar',
        // Excluded routes and own layouts: no tab bar there
        'analytics_studio.scss :: .as-gone' => 'the analytics studio - its own layout (no site header, no tab bar)',
        'analytics_studio.scss :: .as-notice' => 'the analytics studio - its own layout',
        // Inside a scrolling box, not the viewport
        '_tom-select.scss :: .ts-create-last .ts-dropdown-content > .create.create--new' => 'sticky inside the dropdown\'s own scroll box',
        'display.scss :: .msp-display' => 'competition displays and overlays - their own layout (no site header, no tab bar)',
        'display.scss :: .msp-display__fullscreen' => 'competition displays - their own layout',
        '_core.scss :: .sheet-toasts, .participants-sheet-bar .sheet-toasts' => 'the participants sheet - full screen, no site header, no tab bar',
        '_people.scss :: .sheet-bulk-bar' => 'the participants sheet - full screen, no tab bar',
        '_people.scss :: .sheet-person' => 'the participants sheet - full screen, no tab bar',
        // Not used by any template
        '_buttons.scss :: .btn-scroll-top' => 'unused - no template has a scroll-to-top button',
        '_handheld-toolbar.scss :: .handheld-toolbar' => 'unused - a theme component no template renders',
        '_offcanvas.scss :: .sidebar-toggle' => 'unused - a theme component no template renders',
    ];

    public function testEveryBottomAnchoredRuleMovesWithTheTabBar(): void
    {
        $offenders = [];
        $seen = [];

        foreach ($this->styleFiles() as $file) {
            foreach ($this->rules((string) file_get_contents($file)) as [$selector, $declarations]) {
                if (preg_match('/(^|;|\s)position:\s*(fixed|sticky)/', $declarations) !== 1 || preg_match('/(^|;|\s)bottom:/', $declarations) !== 1) {
                    continue;
                }

                $key = basename($file) . ' :: ' . $selector;
                $seen[] = $key;

                if (!str_contains($declarations, 'var(--tab-bar-height') && !array_key_exists($key, self::ALLOWED)) {
                    $offenders[] = $key;
                }
            }
        }

        self::assertSame([], $offenders, 'Bottom-anchored rules that would sit under the web tab bar: use var(--tab-bar-height) (_web-tab-bar.scss) or list the rule in ALLOWED with the reason');
        self::assertSame([], array_values(array_diff(array_keys(self::ALLOWED), $seen)), 'ALLOWED lists rules that no longer exist - remove them');
    }

    public function testEveryBottomAnchoredInlineStyleMovesWithTheTabBar(): void
    {
        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/templates', \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            preg_match_all('/style="([^"]*)"/', $source, $styles);

            // Bootstrap's bottom-anchored utility classes never see the bar either
            if (preg_match('/class="[^"]*\b(fixed-bottom|sticky-bottom)\b/', $source) === 1) {
                $offenders[] = substr($file->getPathname(), strlen(self::ROOT . '/')) . ': a fixed-bottom / sticky-bottom class';
            }

            foreach ($styles[1] as $style) {
                if (preg_match('/position:\s*(fixed|sticky)/', $style) === 1 && preg_match('/(^|;|\s)bottom:/', $style) === 1 && !str_contains($style, 'var(--tab-bar-height')) {
                    $offenders[] = substr($file->getPathname(), strlen(self::ROOT . '/')) . ': ' . $style;
                }
            }
        }

        self::assertSame([], $offenders, 'Inline styles anchored to the bottom of the viewport must use var(--tab-bar-height)');
    }

    /** @return list<string> */
    private function styleFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/assets/styles', \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.scss')) {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * Every block of a stylesheet with its full selector (parents joined, `&` resolved) and its own declarations (not
     * those of nested blocks). Comments are dropped first.
     *
     * @return list<array{string, string}>
     */
    private function rules(string $scss): array
    {
        $scss = (string) preg_replace('~/\*.*?\*/~s', '', $scss);
        $scss = (string) preg_replace('~(^|[^:])//[^\n]*~', '$1', $scss);
        // Interpolations hold braces of their own: `#{$offset}` is a value, not a block
        $scss = (string) preg_replace('/#\{[^}]*\}/', 'X', $scss);

        $rules = [];
        $stack = [];
        $buffer = '';
        $length = strlen($scss);

        for ($i = 0; $i < $length; $i++) {
            $char = $scss[$i];

            if ($char === '{') {
                // The selector is what follows the last declaration of the parent
                $parts = explode(';', $buffer);
                $selector = trim((string) preg_replace('/\s+/', ' ', (string) array_pop($parts)));
                $parentDeclarations = implode(';', $parts);

                if ($stack !== []) {
                    $stack[count($stack) - 1]['declarations'] .= $parentDeclarations . ';';
                }

                $parent = $stack === [] ? '' : $stack[count($stack) - 1]['selector'];
                $isAtRule = str_starts_with($selector, '@media') || str_starts_with($selector, '@supports') || str_starts_with($selector, '@include');
                $full = $isAtRule ? $parent : ($parent === '' || str_starts_with($parent, '@mixin') ? $selector : (str_contains($selector, '&') ? str_replace('&', $parent, $selector) : $parent . ' ' . $selector));
                $stack[] = ['selector' => $full, 'declarations' => ''];
                $buffer = '';
            } elseif ($char === '}') {
                $block = array_pop($stack);

                if ($block !== null) {
                    $block['declarations'] .= $buffer;
                    $rules[] = [$block['selector'], $block['declarations']];
                }

                $buffer = '';
            } else {
                $buffer .= $char;
            }
        }

        return $rules;
    }
}
