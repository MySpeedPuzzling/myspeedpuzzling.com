<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The web tab bar sits at the bottom of every phone page (phase 1b, docs/features/home-feed/phase-1b-navigation.md
 * "Lifting"): anything else anchored to the bottom of the viewport would hide under it. So every `position: fixed` or
 * `sticky` rule with a `bottom` - in the styles (wherever `bottom` sits in the rule, and wherever the position comes
 * from: the same block, another block of the same selector or a parent, or a `position-fixed` class in the markup), in
 * a template's inline style, and `position-* bottom-*` utility classes - either moves with the bar (`var(--tab-bar-height` - a fixed bar is lifted by a transform, a sticky one by its bottom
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
        '_home-feed.scss :: .hf-sheet' => 'the feed card\'s ⋯ sheet - offcanvas z-index, over its own backdrop - covers the bar',
        '_home-feed.scss :: .hf-settings-actions' => 'Customize feed\'s actions inside the modal (a sheet over the bar); the plain page lifts them by `main .hf-settings-actions`',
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
        $positionedByMarkup = $this->classesPositionedInTemplates();

        foreach ($this->styleFiles() as $file) {
            $rules = $this->rules((string) file_get_contents($file));

            // The position may come from another block of the same selector (a media query that sets only `bottom`,
            // a parent's rule) or from a class in the markup (`class="position-fixed toast-container"`)
            $positioned = [];

            foreach ($rules as [$selector, $declarations]) {
                if (preg_match('/(^|;|\s)position:\s*(fixed|sticky)/', $declarations) === 1) {
                    $positioned[$selector] = true;
                }
            }

            foreach ($rules as [$selector, $declarations]) {
                if (preg_match('/(^|;|\s)bottom:\s*(?!auto|initial|unset|inherit)/', $declarations) !== 1) {
                    continue;
                }

                if (!$this->isPositioned($selector, $positioned, $positionedByMarkup)) {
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

    /** The phone toasts: position from the markup (base.html.twig), `bottom` from a media query - the case a per-block check missed */
    public function testThePhoneToastsAreLifted(): void
    {
        self::assertArrayHasKey('toast-container', $this->classesPositionedInTemplates());

        $lifted = false;

        foreach ($this->rules((string) file_get_contents(self::ROOT . '/assets/styles/app.scss')) as [$selector, $declarations]) {
            if (str_ends_with($selector, '.toast-container') && preg_match('/(^|;|\s)bottom:/', $declarations) === 1) {
                $lifted = $lifted || str_contains($declarations, 'var(--tab-bar-height');
            }
        }

        self::assertTrue($lifted, 'the phone toasts sit above the tab bar');
    }

    public function testEveryBottomAnchoredInlineStyleMovesWithTheTabBar(): void
    {
        $offenders = [];

        foreach ($this->templates() as $path => $source) {
            // Bootstrap's bottom-anchored utility classes never see the bar either
            if (preg_match('/class="[^"]*\b(fixed-bottom|sticky-bottom)\b/', $source) === 1) {
                $offenders[] = $path . ': a fixed-bottom / sticky-bottom class';
            }

            foreach ($this->tags($source) as $tag) {
                preg_match('/\sstyle="([^"]*)"/', $tag, $style);
                preg_match('/\sclass="([^"]*)"/', $tag, $class);
                $style = $style[1] ?? '';
                $class = $class[1] ?? '';
                $lifted = str_contains($style, 'var(--tab-bar-height');

                if (preg_match('/position:\s*(fixed|sticky)/', $style) === 1 && preg_match('/(^|;|\s)bottom:/', $style) === 1 && !$lifted) {
                    $offenders[] = $path . ': ' . $style;
                }

                // `class="position-fixed bottom-0"`: the same, by utility classes (an inline `bottom` with the variable lifts it)
                if (preg_match('/\bposition-(fixed|sticky)\b/', $class) === 1 && preg_match('/(^|\s)bottom-(0|50|100)\b/', $class) === 1 && !$lifted) {
                    $offenders[] = $path . ': class="' . $class . '"';
                }
            }
        }

        self::assertSame([], $offenders, 'Elements anchored to the bottom of the viewport (inline styles or position-* + bottom-* classes) must use var(--tab-bar-height)');
    }

    /**
     * @param array<string, true> $positioned
     * @param array<string, true> $positionedByMarkup
     */
    private function isPositioned(string $selector, array $positioned, array $positionedByMarkup): bool
    {
        // The same selector (another block of it: a media query, an @include), or the same element with more to it
        // (`&.is-open`, `&:hover` of a positioned rule) - a descendant or a ::before has a position of its own
        foreach (array_keys($positioned) as $positionedSelector) {
            $rest = substr($selector, strlen($positionedSelector));

            if ($selector === $positionedSelector || (str_starts_with($selector, $positionedSelector) && preg_match('/^(\.|\[|#|:(?!:))[^\s>+~]*$/', $rest) === 1 && !str_contains($rest, '::'))) {
                return true;
            }
        }

        // The selector's last compound names a class that the markup positions
        $compounds = preg_split('/[\s>+~]+/', trim($selector));
        $last = is_array($compounds) ? (string) end($compounds) : '';
        preg_match_all('/\.([a-zA-Z0-9_-]+)/', $last, $classes);

        foreach ($classes[1] as $className) {
            if (isset($positionedByMarkup[$className])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The classes that stand next to `position-fixed` / `position-sticky` in a template (the element's own styles live
     * in a stylesheet rule named after one of them)
     *
     * @return array<string, true>
     */
    private function classesPositionedInTemplates(): array
    {
        $classes = [];

        foreach ($this->templates() as $source) {
            preg_match_all('/class="([^"]*)"/', $source, $attributes);

            foreach ($attributes[1] as $attribute) {
                if (preg_match('/\bposition-(fixed|sticky)\b/', $attribute) !== 1) {
                    continue;
                }

                // Plain class names only (not Twig expressions), not Bootstrap's own utilities
                $plain = (string) preg_replace('/\{\{.*?\}\}|\{%.*?%\}/', ' ', $attribute);

                foreach (preg_split('/\s+/', trim($plain)) ?: [] as $name) {
                    if (preg_match('/^[a-z][a-z0-9_-]*$/', $name) === 1 && preg_match('/^(position|top|bottom|start|end|z|translate|d|p[xytbse]?|m[xytbse]?|bg|text|border|rounded|shadow|w|h|fs|fw|gap|flex|align|justify|overflow|opacity)-/', $name) !== 1) {
                        $classes[$name] = true;
                    }
                }
            }
        }

        return $classes;
    }

    /** @return array<string, string> path => source */
    private function templates(): array
    {
        $templates = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/templates', \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && str_ends_with($file->getFilename(), '.twig')) {
                $templates[substr($file->getPathname(), strlen(self::ROOT . '/'))] = (string) file_get_contents($file->getPathname());
            }
        }

        ksort($templates);

        return $templates;
    }

    /**
     * The opening tags of a template, Twig inside them kept whole (a `{{ a > b }}` does not end the tag)
     *
     * @return list<string>
     */
    private function tags(string $source): array
    {
        preg_match_all('/<[a-zA-Z][a-zA-Z0-9-]*(?:\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}|[^<>{]|\{(?![{%#]))*>/s', $source, $tags);

        return $tags[0];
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
