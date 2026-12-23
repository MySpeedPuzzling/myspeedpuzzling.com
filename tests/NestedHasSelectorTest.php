<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * `:has()` may not stand inside another `:has()` (Selectors 4: it is not allowed to nest). A browser does not skip
 * the inner part - it drops the whole rule, and a selector list with it, silently. The compete page's red camera frame
 * never showed that way (2026-12-22, `.compete:has(… :not(:has(…)))`). Put the second condition beside the first
 * (`.a:has(x):not(:has(y))`) or let a script set an attribute.
 */
final class NestedHasSelectorTest extends TestCase
{
    public function testNoStylesheetNestsHasInsideHas(): void
    {
        $finder = new Finder()
            ->files()
            ->in([__DIR__ . '/../assets', __DIR__ . '/../templates'])
            ->exclude(['vendor', 'node_modules'])
            ->name(['*.scss', '*.css', '*.twig']);

        $scanned = 0;
        $offenders = [];

        foreach ($finder as $file) {
            $scanned++;

            foreach (self::nestedHas($file->getContents()) as $line) {
                $offenders[] = sprintf('%s:%d', $file->getRelativePathname(), $line);
            }
        }

        self::assertGreaterThan(100, $scanned, 'The stylesheets were not found');
        self::assertSame([], $offenders, "A :has() inside a :has() - browsers drop the whole rule:\n" . implode("\n", $offenders));
    }

    public function testTheCheckFindsANestedHas(): void
    {
        self::assertSame([2], self::nestedHas(".a:has(.b) {}\n.c:has(.d:not(:has(> .e))) {}\n// .f:has(:has(.g))\n"));
        self::assertSame([], self::nestedHas('.c:has(.d):not(:has(.d > .e)) { color: red; } /* :has(:has()) */'));
    }

    /**
     * The lines where a `:has(` stands inside another one's parentheses (comments left out)
     *
     * @return list<int>
     */
    private static function nestedHas(string $source): array
    {
        $source = (string) preg_replace_callback('~/\*.*?\*/~s', static fn (array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]), $source);
        $source = (string) preg_replace('~(?<![:\w"\'])//[^\n]*~', '', $source);
        $lines = [];
        $offset = 0;

        while (($start = strpos($source, ':has(', $offset)) !== false) {
            $depth = 0;
            $end = strlen($source);

            for ($i = $start + 4; $i < strlen($source); $i++) {
                if ($source[$i] === '(') {
                    $depth++;
                } elseif ($source[$i] === ')') {
                    $depth--;

                    if ($depth === 0) {
                        $end = $i;

                        break;
                    }
                }
            }

            $inner = substr($source, $start + 5, $end - $start - 5);
            $nested = strpos($inner, ':has(');

            if ($nested !== false) {
                $lines[] = substr_count($source, "\n", 0, $start + 5 + $nested) + 1;
            }

            $offset = $end;
        }

        return $lines;
    }
}
