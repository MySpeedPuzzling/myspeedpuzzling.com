<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Facts and numbers stand in the small table (DESIGN.md "Tables", assets/styles/_small-table.scss): a quiet grey head, lines
 * between the rows. Stripes, a line that colours under the mouse and a coloured head (.custom-table in its wrapper, a
 * Bootstrap table-dark …) are the old look: the tables that still have it are counted here, only more than that fails.
 */
final class SmallTableGuardTest extends TestCase
{
    /** @var array<string, int> template => parts in the old look: fewer is welcome, then lower the number */
    private const array OLD_LOOK = [
        'account_recent_activity.html.twig' => 1,
        'components/Admin/EmailAuditLogList.html.twig' => 1,
        'components/CompetitionParticipants.html.twig' => 4,
        'components/LadderTable.html.twig' => 2,
        'components/MspRatingLadder.html.twig' => 2,
        'data_import/guide/_sample.html.twig' => 2,
        'event_parts/_results_preview.html.twig' => 2,
        'for-developers.html.twig' => 1,
        'league/_tables.html.twig' => 2,
        'league/_week_ranking.html.twig' => 2,
        'lend-borrow/history.html.twig' => 1,
        'pairs_and_teams/team_detail.html.twig' => 1,
        'round_results/_challenge_table.html.twig' => 2,
        'round_results/_official.html.twig' => 2,
        'round_results/_player_times.html.twig' => 2,
        'round_results/_unofficial.html.twig' => 2,
        'sell-swap/history.html.twig' => 1,
        'standing/_public_stages.html.twig' => 1,
        'standing/_public_table.html.twig' => 2,
        'standing/_stages_table.html.twig' => 2,
        'xp_leaderboard.html.twig' => 2,
    ];

    public function testNoNewTableHasStripesOrAColouredHead(): void
    {
        $more = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.html.twig')->sortByName() as $file) {
            $template = $file->getRelativePathname();
            $count = preg_match(FoldGuardTest::OTHER_PAGES, $template) === 1 ? 0 : self::oldLook($file->getContents());

            if ($count > (self::OLD_LOOK[$template] ?? 0)) {
                $more[$template] = $count;
            }
        }

        self::assertSame([], $more, 'No stripes, no hover and no coloured head on a table (DESIGN.md "Tables"): facts and numbers are class "small-table" in a "small-table-card" (assets/styles/_small-table.scss), times of people the list of times.');
    }

    public function testAFoldingTableKeepsItsRoles(): void
    {
        $tables = 0;
        $without = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.html.twig')->contains('small-table-folds')->sortByName() as $file) {
            preg_match_all('/<table[^>]*\ssmall-table-folds.*?<\/table>/s', $file->getContents(), $found);
            $tables += count($found[0]);

            foreach ($found[0] as $table) {
                foreach (self::partsWithoutRole($table) as $part) {
                    $without[] = $file->getRelativePathname() . ': ' . $part;
                }
            }
        }

        self::assertGreaterThanOrEqual(4, $tables, 'The scan found almost no folding tables');
        self::assertSame([], $without, 'On a phone a folding table gives up its table boxes and a screen reader its rows and columns: role="table", "rowgroup", "row", "columnheader", "rowheader" and "cell" stand in the markup, as in the list of times.');
    }

    public function testItSeesAPartWithoutItsRole(): void
    {
        self::assertSame([], self::partsWithoutRole('<table role="table" class="small-table"><tbody role="rowgroup"><tr role="row"{% if a > b %} class="small-table-lit"{% endif %}><th role="rowheader" scope="row">1</th><td role="cell" data-label="">–</td></tr></tbody></table>'));
        self::assertSame(['<table', '<tr', '<th', '<td'], self::partsWithoutRole('<table class="small-table"><thead role="rowgroup"><tr><th scope="col">1</th><td role="row">2</td></tr></thead></table>'));
    }

    public function testItSeesTheOldLook(): void
    {
        self::assertSame(1, self::oldLook('<table class="table table-striped mb-0">'));
        self::assertSame(1, self::oldLook('<table data-a="b > c" class="table table-sm table-hover">'));
        self::assertSame(2, self::oldLook('<div class="custom-table-wrapper"><table class="table custom-table">'));
        self::assertSame(1, self::oldLook('<thead class="table-dark">'));
        self::assertSame(1, self::oldLook("<table class=\"table{{ wide ? ' table-striped' }}\">"));

        self::assertSame(0, self::oldLook('<div class="small-table-card"><table class="small-table small-table-numbers">'));
        self::assertSame(0, self::oldLook('<table class="table table-sm align-middle">'));
        self::assertSame(0, self::oldLook('<div class="table-responsive">'));
        self::assertSame(0, self::oldLook('{# <table class="table table-striped"> #}'));
    }

    /** @return list<string> */
    private static function partsWithoutRole(string $table): array
    {
        preg_match_all('/<(?:table(?! role="table")|thead(?! role="rowgroup")|tbody(?! role="rowgroup")|tr(?! role="row")|th(?! role="(?:column|row)header")|td(?! role="cell"))(?=[\s>])/', $table, $parts);

        return $parts[0];
    }

    private static function oldLook(string $template): int
    {
        $markup = (string) preg_replace('/\{#.*?#\}/s', '', $template);
        preg_match_all('/\sclass="((?:\{\{.*?\}\}|\{%.*?%\}|[^"{])*)"/s', $markup, $elements);

        return count(array_filter($elements[1], static fn (string $classes): bool => preg_match(
            '/(?<![\w-])(table-(striped|hover|dark|light|primary|secondary|success|danger|info|warning)|custom-table(-wrapper)?)(?![\w-])/',
            $classes,
        ) === 1));
    }
}
