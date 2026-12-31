<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * WebKit (Safari, the iPhone app) asks every `:has()` rule of the site's sheet about every element that comes into a page. 80
 * numbered rules for one form of organisers were two thirds of the time a list of 150 puzzles took to go in. So a rule of one
 * page that counts stands in that page, and "anything" inside `:has()` stays rare (.claude/rules/frontend.md).
 *
 * Chrome and the Android app keep one list of all that is styled behind a `:has()`. One rule there without a name (`> *`,
 * `> :last-child`) and a button that is disabled styles the whole page again (docs/design-system/long-lists.md).
 *
 * The rules are found by assets/build/has-rules.js, the time is measured by assets/build/measure-put-in.swift.
 */
final class HasRulesGuardTest extends TestCase
{
    private const string ROOT = __DIR__ . '/..';

    /**
     * Selector => why it may count
     */
    private const array MAY_COUNT = [
        '.players-card-shortcuts:not(:has(> :nth-child(4)))' => 'one rule: too little to measure',
        '.pr-words:has(.pr-photo:nth-child(3))' => 'one rule, about elements with a class of their own',
    ];

    /**
     * Selectors that look for "anything" inside `:has()`: together a fifth of that time. Fewer never fails
     */
    private const int BARE_AT_MOST = 41;

    /**
     * Selector => why what it styles behind the `:has()` may have no name
     */
    private const array MAY_HAVE_NO_NAME = [
        'body:has(> main .participants-sheet) > main' => 'a page has one <main>',
        '.results-desk-table tr:has(td.is-table > [role=alert]) > td' => 'cells alone, and the rows of the Results desk are drawn by its script: every cell would need the name',
    ];

    public function testNoRuleOfEveryPageCountsInsideHas(): void
    {
        self::assertSame([], array_diff(self::found()['numbered'], array_keys(self::MAY_COUNT)), 'Put such a rule into the template of its page (advancement_step_form.html.twig), or give the element a class');
    }

    public function testAnythingInsideHasStaysRare(): void
    {
        $bare = self::found()['bare'];

        self::assertLessThanOrEqual(self::BARE_AT_MOST, count($bare), "Name what is looked for: `:has(> .pill)` or `:empty` instead of `:has(> *)`, `:has(input:checked)` instead of `:has(:checked)`\n" . implode("\n", $bare));
    }

    public function testWhatStandsBehindHasIsNamed(): void
    {
        $nameless = self::found()['nameless'];

        self::assertSame([], array_values(array_diff($nameless, array_keys(self::MAY_HAVE_NO_NAME))), 'Give what is styled a class from its template (`.card:has(.open) > .card-foot`, not `> *` or `> span`), or set a custom property on the element with the `:has()` and read it in the plain rule: without a name any change of a long page styles all of it again');
        self::assertSame([], array_values(array_diff(array_keys(self::MAY_HAVE_NO_NAME), $nameless)), 'No such rule any more: take the exception out');
    }

    /**
     * A name helps only where few elements carry it. The rows of a list of times all carry the same ones, and the list has hundreds
     */
    public function testNoPartOfARowOfTimesIsStyledBehindHas(): void
    {
        self::assertSame([], self::found()['times'], 'Let the template say it with a class on the row (`times-row-no-facts`, round_results/_list_row.html.twig), or set a custom property on the element with the `:has()`');
    }

    /**
     * @return array{numbered: list<string>, bare: list<string>, nameless: list<string>, times: list<string>}
     */
    private static function found(): array
    {
        /** @var null|array{numbered: list<string>, bare: list<string>, nameless: list<string>, times: list<string>} $found */
        static $found = null;

        if ($found === null) {
            $node = new ExecutableFinder()->find('node');
            self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

            $process = new Process([$node, self::ROOT . '/assets/build/has-rules.js']);
            $process->setTimeout(60);
            $process->mustRun();

            /** @var array{numbered: list<string>, bare: list<string>, nameless: list<string>, times: list<string>} $found */
            $found = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        return $found;
    }
}
