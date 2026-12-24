<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * What opens on a tap is one shared part with one arrow (_fold.html.twig, DESIGN.md "The Fold Rule"): a <details> of a
 * page's own is a menu, a form or a longer list behind "Show all" - and stands here with its reason.
 */
final class FoldGuardTest extends TestCase
{
    /** Pages of organisers, admins, competing, venue and stage: their folds are not decided yet (docs/TODO.md "Folds") */
    private const string OTHER_PAGES = '#^(
        (admin|analytics_studio|compete|competition_toolkit|event_manage|event_wizard
        |league_manage|league_ranking|league_roster|league_wizard|live_results|official_results|online_advance|online_giveaways
        |online_moderation|online_rounds|online_venue|organization|organizer|participants_sheet|restructure|results_import
        |seating|unofficial_results)/
        |competition/_participant_import_plan\.html\.twig$
        |events/_(manage_items|organized_group|organized_menu)\.html\.twig$
        |(edit_competition|edit_competition_series|manage_competition_series|manage_page_sections|manage_round_stopwatch
        |participant_names_settings|registrations_by_round)\.html\.twig$
    )#x';

    private const string MENU = 'a menu or a panel behind its own button';
    private const string FORM = 'opens a form or a question before something is changed or removed';
    private const string SHOW_ALL = 'the rest of a list behind "Show all"';
    private const string ROW = 'a row of a table or a card of its own component';

    /** @var array<string, array{int, string}> template => [how many, why it is not a fold] */
    private const array NOT_A_FOLD = [
        '_event_registration_card.html.twig' => [1, self::FORM],
        '_event_registration_rounds.html.twig' => [1, self::FORM],
        '_footer.html.twig' => [1, self::ROW],
        'collection_sharing/page.html.twig' => [1, self::SHOW_ALL],
        'competitor_page/page.html.twig' => [1, self::FORM],
        'components/Players/Countries.html.twig' => [1, self::SHOW_ALL],
        'copy_photos/_photos.html.twig' => [2, self::MENU],
        'data_import/_chooser.html.twig' => [1, self::FORM],
        'data_import/_flow_header.html.twig' => [1, self::MENU],
        'data_import/_pile_choose.html.twig' => [1, self::FORM],
        'data_import/add_list.html.twig' => [1, self::FORM],
        'data_import/layouts.html.twig' => [1, self::FORM],
        'data_import/sheet.html.twig' => [1, self::FORM],
        'gallery_sharing/page.html.twig' => [1, self::SHOW_ALL],
        'home_feed/cards/busy.html.twig' => [1, self::SHOW_ALL],
        'home_feed/cards/more.html.twig' => [1, self::ROW],
        'home_feed/cards/puzzle_group.html.twig' => [1, self::SHOW_ALL],
        'league/_phone_row.html.twig' => [1, self::ROW],
        'league/ranking/_table.html.twig' => [1, self::ROW],
        'listing_requests/ask_sheet_modal.html.twig' => [1, self::FORM],
        'membership/_benefits.html.twig' => [1, self::ROW],
        'my_data/_columns.html.twig' => [1, self::MENU],
        'my_data/_toolbar.html.twig' => [1, self::MENU],
        'onboarding/finish_profile.html.twig' => [1, self::FORM],
        'pairs_and_teams/_guests.html.twig' => [2, self::FORM],
        'pairs_and_teams/_team_card.html.twig' => [1, self::FORM],
        'pairs_and_teams/guest_claims.html.twig' => [1, self::FORM],
        'partner_finder/_listing_action.html.twig' => [2, self::FORM],
        'player_statistics/_filters_modal.html.twig' => [1, self::SHOW_ALL],
        'player_statistics/_member_sections.html.twig' => [4, self::SHOW_ALL],
        'previously_owned/_delete.html.twig' => [1, self::FORM],
        'records/index.html.twig' => [2, self::MENU],
        'review_results/_suspicious_times.html.twig' => [1, self::FORM],
        'unlisted_puzzles/_add_to_catalogue_form.html.twig' => [1, self::FORM],
        'xp_explainer.html.twig' => [1, self::SHOW_ALL],
    ];

    public function testAPlayersPageHasNoFoldOfItsOwn(): void
    {
        $found = [];
        $drawnByHand = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../templates')->name('*.html.twig')->sortByName() as $file) {
            $template = $file->getRelativePathname();

            if ($template === '_fold.html.twig') {
                continue;
            }

            // A comment may talk about a <summary>
            $markup = (string) preg_replace('/\{#.*?#\}/s', '', $file->getContents());

            if (preg_match('/class="[^"]*(?<![\w-])fold-(line|arrow|title|body)\b/', $markup) === 1) {
                $drawnByHand[] = $template;
            }

            $own = substr_count($markup, '<summary');

            if ($own > 0 && preg_match(self::OTHER_PAGES, $template) !== 1) {
                $found[$template] = $own;
            }
        }

        $allowed = array_map(static fn (array $entry): int => $entry[0], self::NOT_A_FOLD);

        self::assertSame([], array_diff_assoc($found, $allowed), 'What opens on a tap is _fold.html.twig (DESIGN.md "The Fold Rule"). A menu, a form or "Show all" stands in NOT_A_FOLD with its reason.');
        self::assertSame([], array_diff_assoc($allowed, $found), 'Not there any more: take it off NOT_A_FOLD.');
        self::assertSame([], $drawnByHand, 'The parts of a fold are written only by _fold.html.twig - embed it.');
    }
}
