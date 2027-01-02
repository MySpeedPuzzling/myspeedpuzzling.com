<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * A puzzle that is only mentioned opens its card, on every page the same (docs/features/puzzle-card.md "One tap, one meaning").
 * A template that leads to a puzzle's page, or takes the shared compact row, says puzzle_card() - or stands here with the reason
 * why a tap opens the page there.
 */
final class PuzzleLinksOpenTheCardTest extends TestCase
{
    private const string OPENS_THE_PAGE = "~path\\('puzzle_detail'|puzzle_path_from_result\\(~";
    // One include of the shared row, up to its end
    private const string SHARED_ROW = "~include\\('(?:puzzle/_row_compact|_puzzle_item|messaging/_puzzle)\\.html\\.twig'.*?\\}\\}~s";
    private const string OPENS_THE_CARD = '~puzzle_card\(|opens_card~';
    // `card: true` of messaging/_puzzle; `link: false`: the row is no link at all
    private const string ROW_IS_NO_LINK_TO_THE_PAGE = '~puzzle_card\(|opens_card|\bcard: true|\blink: false~';

    /** Folders of tools and of what is no page */
    private const array ELSEWHERE = [
        'admin/' => 'moderators work with the puzzle itself',
        'emails/' => 'an e-mail has no card',
    ];

    private const array THE_PAGE = [
        'the row it hands the address to opens the card' => [
            'result/_solved_rows.html.twig',
            'components/RecentActivity.html.twig',
            'home_feed/cards/_same_puzzle.html.twig',
            'insights/frames/improvement.html.twig',
            'insights/frames/pairs.html.twig',
            'leaderboards/_times_board_row.html.twig',
        ],
        'one looks for a puzzle here, and its page is what one looks for' => [
            'components/GlobalSearch.html.twig',
            'components/MultiscanTray.html.twig',
            'marketplace/_listing_card.html.twig',
            'only_a_puzzle/new.html.twig',
            'only_a_puzzle/search.html.twig',
            'puzzle/_popular_row.html.twig',
            'puzzle/_popular_strip.html.twig',
            'puzzle/_row_alone.html.twig',
            'puzzle/_search_result_items.html.twig',
            'puzzle/difficulty_ranking.html.twig',
            'puzzle_picker/_card.html.twig',
            'puzzles_needing_improvement.html.twig',
            'sell-swap/_item_card.html.twig',
            'site_search/_results.html.twig',
        ],
        'the puzzle\'s own page, its parts and what is opened from it: the way back' => [
            'components/PuzzleTimes.html.twig',
            'times/_puzzle_row.html.twig',
            'puzzle/_box_strip.html.twig',
            'puzzle/_box_tiles.html.twig',
            'puzzle/_card.html.twig',
            'puzzle/_dropdown_actions.html.twig',
            'puzzle_box.html.twig',
            'puzzle_detail.html.twig',
            'puzzle_qa/_question_body.html.twig',
            'puzzle_qa/_section.html.twig',
            'puzzle_qa/list.html.twig',
            'result_photos/grid.html.twig',
        ],
        'a form or a window about this puzzle: Cancel, or the puzzle it is about' => [
            'collections/_add_form.html.twig',
            'collections/_move_form.html.twig',
            'collections/add.html.twig',
            'collections/move.html.twig',
            'insights/line_up/_chooser_people.html.twig',
            'insights/line_up/_chooser_row.html.twig',
            'lend-borrow/_borrow_form.html.twig',
            'lend-borrow/_lend_form.html.twig',
            'lend-borrow/_pass_form.html.twig',
            'lend-borrow/borrow.html.twig',
            'lend-borrow/lend.html.twig',
            'lend-borrow/pass.html.twig',
            'my_data/_puzzle_row_form.html.twig',
            'my_data/_result_row_form.html.twig',
            'puzzle-report/_joined_stream.html.twig',
            'puzzle-report/_propose_changes_form.html.twig',
            'puzzle-report/_report_duplicate_form.html.twig',
            'puzzle-report/_reported_same.html.twig',
            'puzzle-report/_same_box_form.html.twig',
            'puzzle-report/_same_puzzle_card.html.twig',
            'puzzle-report/pending_proposals.html.twig',
            'puzzle-report/pending_proposals_modal.html.twig',
            'puzzle-report/propose_changes.html.twig',
            'sell-swap/_add_item_form.html.twig',
            'sell-swap/add_item.html.twig',
            'wishlist/_add_item_form.html.twig',
            'wishlist/add_item.html.twig',
        ],
        'over a message being written the row is no link (its callers say so)' => ['messaging/_puzzle_of_listing.html.twig'],
        'a result\'s own window or page: the puzzle it is of' => [
            'puzzle_result/_puzzle.html.twig',
            'puzzle_result/detail.html.twig',
            'result_page/_hero.html.twig',
            'result_page/_next.html.twig',
            'result_page/board.html.twig',
        ],
        'one\'s own lists and records, as one\'s own library' => [
            '_history_puzzle.html.twig',
            '_history_row.html.twig',
            'components/Collections/DoneSection.html.twig',
            'my_data/_puzzles.html.twig',
            'previously_owned/_entry.html.twig',
            'previously_owned/index.html.twig',
            'stopwatch.html.twig',
            'stopwatch_people/_saved_header.html.twig',
            'unlisted_puzzles/_row_added.html.twig',
            'unlisted_puzzles/detail.html.twig',
        ],
        'a tool: the puzzle is checked, lent or sorted there' => [
            'organization_collection/_lent_off_the_list.html.twig',
            'organization_lending/_lent_row.html.twig',
            'organization_lending/_puzzle.html.twig',
            'organization_lending/history.html.twig',
            'results_import/_event_card.html.twig',
            'review_results/_puzzle.html.twig',
            'review_results/_suspicious_times.html.twig',
            'review_results/index.html.twig',
        ],
        'the link says "Puzzle page"' => ['event_parts/_round_results_inline.html.twig'],
        'the row is about something else and leads to it: a piece of news, a question, a rating' => [
            'notifications/_event.html.twig',
            'puzzle_qa/mine.html.twig',
            'rating/_rating_card.html.twig',
        ],
        'the result it is about has no address there yet' => [
            'own_official_times/_row.html.twig',
            'own_official_times/_row_with_tick.html.twig',
        ],
        'online rounds use it, so not before March 2027 (docs/TODO.md)' => ['competitor_page/_puzzle.html.twig'],
    ];

    public function testAPuzzleThatIsMentionedOpensItsCard(): void
    {
        $listed = array_merge(...array_values(self::THE_PAGE));
        $new = [];
        $found = [];

        foreach (Finder::create()->files()->in(__DIR__ . '/../templates')->name('*.twig') as $file) {
            $name = $file->getRelativePathname();
            $template = (string) preg_replace('~\{#.*?#\}~s', '', $file->getContents());

            if (array_any(array_keys(self::ELSEWHERE), static fn (string $folder): bool => str_starts_with($name, $folder))) {
                continue;
            }

            if (self::opensThePage($template) === false) {
                continue;
            }

            $found[] = $name;

            if (!in_array($name, $listed, true)) {
                $new[] = $name;
            }
        }

        sort($new);
        self::assertSame([], $new, 'Give the link puzzle_card() (docs/features/puzzle-card.md "The tap"), or list the template with its reason');
        // A place that has moved on leaves the list, or the next one there goes unseen
        self::assertSame([], array_values(array_diff($listed, $found)), 'These open the card now or are gone: take them off the list');
    }

    private static function opensThePage(string $template): bool
    {
        preg_match_all(self::SHARED_ROW, $template, $rows);

        foreach ($rows[0] as $row) {
            if (preg_match(self::ROW_IS_NO_LINK_TO_THE_PAGE, $row) !== 1) {
                return true;
            }
        }

        return preg_match(self::OPENS_THE_PAGE, $template) === 1 && preg_match(self::OPENS_THE_CARD, $template) !== 1;
    }
}
