<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * An animation that never ends runs for as long as its page is visible - in the apps a tab's page for the whole session.
 * Animating box-shadow (or any property but transform and opacity) repaints on the main thread every frame, 120 times
 * a second on a ProMotion iPhone: the Events page's "Live" dots cost 65 ms of main-thread time a second while idle
 * (docs/features/mobile-apps/performance.md "Animations that repaint every frame"). Transform and opacity are run by
 * the compositor. Reads every `animation:` shorthand with `infinite` in assets/, every rule with
 * `animation-iteration-count: infinite` and its `animation-name` / `animation`, and the properties of their keyframes.
 */
final class InfiniteAnimationsCompositedTest extends TestCase
{
    /**
     * Keyframes allowed to animate something else, with the reason
     */
    private const array ALLOWED = [
        // Loading placeholders: shown only until their picture or card arrives
        'story-shimmer' => ['background-position'],
        'pz-shimmer' => ['background-position'],
        // The Christmas voucher modal's snow: only while the modal is open (a proposal in performance.md)
        'gift-announcement-snow' => ['top'],
    ];

    public function testInfiniteAnimationsAnimateOnlyTransformAndOpacity(): void
    {
        $keyframes = [];
        $infinite = [];

        $files = new Finder()->files()->in(__DIR__ . '/../assets')->name(['*.scss', '*.css'])->exclude(['vendor']);

        foreach ($files as $file) {
            $css = $file->getContents();

            foreach ($this->keyframes($css) as $name => $properties) {
                $keyframes[$name] = array_merge($keyframes[$name] ?? [], $properties);
            }

            preg_match_all('/animation\s*:\s*([^;{}]*\binfinite\b[^;{}]*);/', $css, $matches);

            foreach ($matches[1] as $shorthand) {
                foreach (preg_split('/[\s,]+/', trim($shorthand)) ?: [] as $token) {
                    $infinite[$token] = $file->getRelativePathname();
                }
            }

            // The longhand: the names come from the same rule's animation-name (or animation)
            preg_match_all('/animation-iteration-count\s*:\s*[^;{}]*\binfinite\b/', $css, $longhands, PREG_OFFSET_CAPTURE);

            foreach ($longhands[0] as [, $offset]) {
                preg_match_all('/animation(?:-name)?\s*:\s*([^;{}]*)/', $this->ruleAround($css, $offset), $names);

                foreach ($names[1] as $value) {
                    foreach (preg_split('/[\s,]+/', trim($value)) ?: [] as $token) {
                        $infinite[$token] = $file->getRelativePathname();
                    }
                }
            }
        }

        $checked = 0;
        $offenders = [];

        foreach ($infinite as $name => $file) {
            if (!isset($keyframes[$name])) {
                continue; // a timing word, a duration - not a keyframes name
            }

            $checked++;
            $other = array_values(array_diff(array_unique($keyframes[$name]), ['transform', 'opacity'], self::ALLOWED[$name] ?? []));

            if ($other !== []) {
                $offenders[] = sprintf('%s (%s): %s', $name, $file, implode(', ', $other));
            }
        }

        self::assertGreaterThanOrEqual(3, $checked, 'the shorthands were not found - the reader is broken');
        self::assertSame([], $offenders, 'An endless animation repaints every frame - animate transform/opacity of a pseudo-element instead');
    }

    public function testTheLonghandIsReadToo(): void
    {
        $css = ".a { color: red; animation-name: spin; .b { x: y; } animation-iteration-count: infinite; }";

        self::assertStringContainsString('animation-name: spin', $this->ruleAround($css, (int) strpos($css, 'animation-iteration-count')));
        self::assertStringNotContainsString('x: y', $this->ruleAround($css, (int) strpos($css, 'animation-iteration-count')));
    }

    /**
     * The declarations of the rule that holds `$offset` - its nested rules left out
     */
    private function ruleAround(string $css, int $offset): string
    {
        $depth = 0;
        $start = 0;

        for ($at = $offset; $at >= 0; $at--) {
            if ($css[$at] === '}') {
                $depth++;
            } elseif ($css[$at] === '{') {
                if ($depth === 0) {
                    $start = $at + 1;
                    break;
                }
                $depth--;
            }
        }

        $own = '';
        $depth = 0;

        for ($at = $start, $length = strlen($css); $at < $length; $at++) {
            $char = $css[$at];

            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            } elseif ($depth === 0) {
                $own .= $char;
            }
        }

        return $own;
    }

    /**
     * @return array<string, list<string>> keyframes name => the properties it animates
     */
    private function keyframes(string $css): array
    {
        $found = [];
        preg_match_all('/@keyframes\s+([\w-]+)\s*\{/', $css, $matches, PREG_OFFSET_CAPTURE);

        foreach ($matches[1] as $index => [$name]) {
            $start = $matches[0][$index][1] + strlen($matches[0][$index][0]);
            $depth = 1;
            $at = $start;

            while ($depth > 0 && $at < strlen($css)) {
                $depth += match ($css[$at]) {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };
                $at++;
            }

            preg_match_all('/([a-z-]+)\s*:/', substr($css, $start, $at - $start), $properties);
            $found[$name] = array_values(array_diff($properties[1], ['offset']));
        }

        return $found;
    }
}
