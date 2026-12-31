<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A row of a list that opens at the tap is 44 px high under a finger, 48 px in the Android app, in every picker of the site: one rule
 * in `_tom-select.scss`, so a new picker has it too. A picker may have higher rows, never lower ones (docs/design-system/forms.md).
 */
final class ListRowsForAFingerTest extends TestCase
{
    private const string STYLES = __DIR__ . '/../assets/styles';

    public function testEveryListHasRowsForAFinger(): void
    {
        $sheet = (string) file_get_contents(self::STYLES . '/_tom-select.scss');
        $pages = 'body:not(.links-as-before, .desk-as-before) .ts-dropdown) :is(.option, .ts-waiting__row) {';

        self::assertMatchesRegularExpression('/:where\(' . preg_quote($pages, '/') . '\s+min-height: 44px;/', $sheet);
        self::assertMatchesRegularExpression('/:where\(html\.platform-android ' . preg_quote($pages, '/') . '\s+min-height: 48px;/', $sheet);
    }

    public function testNoPickerMakesItsRowsLower(): void
    {
        $lower = [];

        foreach (new Finder()->files()->in(self::STYLES)->name('*.scss') as $file) {
            preg_match_all('/^[^\n{}\/]*\.option\b[^\n{}]*\{([^{}]*)\}/m', $file->getContents(), $rules, PREG_SET_ORDER);

            foreach ($rules as [$rule, $inside]) {
                if (preg_match('/(?<![\w-])(?:max-|min-)?height:\s*(?:(\d+)px|([\d.]+)rem|0|auto|unset|initial)/', $inside, $height) !== 1) {
                    continue;
                }

                $pixels = isset($height[2]) ? (float) $height[2] * 16 : (float) ($height[1] ?? 0);

                if ($pixels < 44) {
                    $lower[] = $file->getRelativePathname() . ': ' . trim(strtok($rule, "\n") ?: $rule);
                }
            }
        }

        self::assertSame([], $lower, 'A row of a list needs 44 px under a finger');
    }
}
