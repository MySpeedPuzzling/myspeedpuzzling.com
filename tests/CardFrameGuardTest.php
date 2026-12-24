<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A card is white with no line around it (DESIGN.md "The One Box Rule"): a coloured frame or a tinted ground says
 * something only by its colour - and stands here with its reason.
 */
final class CardFrameGuardTest extends TestCase
{
    private const string ERROR = 'the red frame of an error';
    private const string IMPORT = 'the import: goes once the page says in words what is still open (docs/TODO.md "Coloured frames")';
    private const string NOTICE = 'a message, becomes a notice';

    /** @var array<string, array{int, string}> template => [how many, why it is coloured] */
    private const array COLOURED = [
        'data_import/_answer_said_message.html.twig' => [1, self::NOTICE],
        'data_import/_puzzle_card.html.twig' => [1, self::IMPORT],
        'data_import/_to_fix_all_no_time.html.twig' => [1, self::IMPORT],
        'data_import/_to_fix_group.html.twig' => [1, self::ERROR],
        'data_import/add_list.html.twig' => [1, self::IMPORT],
        'data_import/people.html.twig' => [1, self::IMPORT],
        'data_import/sheet.html.twig' => [2, self::IMPORT . '; the second one: ' . self::ERROR],
    ];

    public function testAPlayersPageHasNoColouredCard(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.html.twig')->sortByName() as $file) {
            $template = $file->getRelativePathname();

            if (preg_match(FoldGuardTest::OTHER_PAGES, $template) === 1) {
                continue;
            }

            $coloured = self::colouredCards($file->getContents());

            if ($coloured > 0) {
                $found[$template] = $coloured;
            }
        }

        $allowed = array_map(static fn (array $entry): int => $entry[0], self::COLOURED);

        self::assertSame([], array_diff_assoc($found, $allowed), 'A card has no coloured frame and no tinted ground (DESIGN.md "The One Box Rule"): say it in words, with a label or a notice. An error stands in COLOURED with its reason.');
        self::assertSame([], array_diff_assoc($allowed, $found), 'Not there any more: take it off COLOURED.');
    }

    public function testItSeesEveryWayACardWasColoured(): void
    {
        self::assertSame(1, self::colouredCards('<div class="card border-primary shadow-sm">'));
        self::assertSame(1, self::colouredCards('<div class="card mb-3 bg-primary bg-opacity-10">'));
        self::assertSame(1, self::colouredCards('<div class="card{{ done ? \'\' : \' border-warning\' }}">'));
        self::assertSame(1, self::colouredCards('<div class="card h-100" style="background-color: rgba(var(--cz-primary-rgb), 0.1);">'));

        self::assertSame(0, self::colouredCards('<div class="card mb-3 border-0">'));
        self::assertSame(0, self::colouredCards('<div class="card-header border-primary">'));
        self::assertSame(0, self::colouredCards('{# <div class="card border-primary"> #}'));
    }

    private static function colouredCards(string $template): int
    {
        $markup = (string) preg_replace('/\{#.*?#\}/s', '', $template);
        // class="…" with the Twig parts in it, and the style beside it
        preg_match_all('/class="((?:\{\{.*?\}\}|\{%.*?%\}|[^"{])*)"(?:\s+style="([^"]*)")?/s', $markup, $elements, PREG_SET_ORDER);

        return count(array_filter($elements, static fn (array $element): bool => preg_match('/(?<![\w-])card(?![\w-])/', $element[1]) === 1
            && (preg_match('/(?<![\w-])(border-(primary|secondary|success|warning|danger|info|dark)|bg-opacity-\d+|bg-(primary|success|warning|danger|info)(-subtle)?)(?![\w])/', $element[1]) === 1
                || str_contains($element[2] ?? '', 'background'))));
    }
}
