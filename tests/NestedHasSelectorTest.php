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
 *
 * And the functions of JavaScript that Safari 15.0 and an Android WebView of 2021 do not have (Array.prototype.at: Chrome
 * 92, Safari 15.4): the build translates new syntax, never adds a missing function, so the script ends there with an error.
 */
final class NestedHasSelectorTest extends TestCase
{
    /** @var array<string, string> what an older browser does not have => what to write */
    private const array MISSING_IN_OLDER_BROWSERS = [
        '~\.at\(\s*-\d~' => 'list[list.length - 1]',
        '~\bObject\.hasOwn\(~' => 'Object.prototype.hasOwnProperty.call()',
        '~\.findLast(?:Index)?\(~' => 'filter().pop()',
        '~\.to(?:Sorted|Reversed|Spliced)\(~' => 'a copy first: [...list].sort()',
        '~\b(?:Object|Map)\.groupBy\(~' => 'reduce() or a loop',
        '~\bstructuredClone\(~' => 'a copy by hand',
        '~\bcrypto\??\.randomUUID\(~' => 'crypto.getRandomValues()',
        '~\b(?:querySelector(?:All)?|matches|closest)\(.*:has\(~' => 'a search in two steps: `:has()` throws there',
    ];

    /** The whole file is refused, not only the line: Safari before 16.4 */
    private const string LOOKBEHIND = '~\(\?<[=!]~';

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

    public function testNoScriptCallsWhatAnOlderBrowserDoesNotHave(): void
    {
        $finder = new Finder()
            ->files()
            ->in([__DIR__ . '/../assets', __DIR__ . '/../templates'])
            ->exclude(['vendor', 'node_modules'])
            ->name(['*.js', '*.mjs', '*.twig']);

        $scanned = 0;
        $offenders = [];

        foreach ($finder as $file) {
            $scanned++;

            foreach (self::missingInOlderBrowsers($file->getContents(), $file->getExtension() !== 'twig') as $line => $instead) {
                $offenders[] = sprintf('%s:%d - %s', $file->getRelativePathname(), $line, $instead);
            }
        }

        self::assertGreaterThan(300, $scanned, 'The scripts were not found');
        self::assertSame([], $offenders, "Safari 15 and older Android phones do not have this function:\n" . implode("\n", $offenders));
    }

    public function testTheCheckFindsWhatIsMissing(): void
    {
        self::assertSame([1, 3, 4, 5], array_keys(self::missingInOlderBrowsers("rows.at(-1);\n// rows.at(-1)\nObject.hasOwn(a, b);\n/(?<!\\d)1/;\nrow.querySelector('li:has(b)');\n", true)));
        self::assertSame([], self::missingInOlderBrowsers("cues.at(CLICK + 50);\nthis.at(event);\n/(?<year>\\d+)/;\nlist[list.length - 1];\n", true));
    }

    /**
     * @return array<int, string> line => what to write instead
     */
    private static function missingInOlderBrowsers(string $source, bool $isScript): array
    {
        $found = [];

        foreach (explode("\n", self::withoutComments($source)) as $index => $line) {
            foreach (self::MISSING_IN_OLDER_BROWSERS as $pattern => $instead) {
                if (preg_match($pattern, $line) === 1) {
                    $found[$index + 1] = $instead;
                }
            }

            // A template's own regular expressions run on the server
            if ($isScript && preg_match(self::LOOKBEHIND, $line) === 1) {
                $found[$index + 1] = 'the character before as a part of the match: (?:^|\D)';
            }
        }

        return $found;
    }

    private static function withoutComments(string $source): string
    {
        $source = (string) preg_replace_callback('~/\*.*?\*/~s', static fn (array $m): string => (string) preg_replace('/[^\n]/', ' ', $m[0]), $source);

        return (string) preg_replace('~(?<![:\w"\'])//[^\n]*~', '', $source);
    }

    /**
     * The lines where a `:has(` stands inside another one's parentheses (comments left out)
     *
     * @return list<int>
     */
    private static function nestedHas(string $source): array
    {
        $source = self::withoutComments($source);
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
