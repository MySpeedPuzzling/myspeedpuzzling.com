<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * One icon has one meaning (docs/design-system/icons.md). A meaning that has moved to our own set gets a rule here: the
 * old glyph next to the words of that meaning, so a new page cannot bring it back. The words may stand on the line of
 * the glyph or on the one before or after it.
 *
 * A place that keeps an old glyph is listed with its reason. A listed place that has moved on is no failure - several
 * people work on the pages at once.
 */
final class OwnIconMeaningsTest extends TestCase
{
    private const string ORGANISER = 'organiser page, moves with the organiser and compete pages';
    private const string ADD_FORM = 'the switch above the form changes with the form';
    private const string MENU = 'the menus change as a whole in a part of their own';
    private const string RATING = 'a rating of a trade or a value of an own field, yellow with a number';

    /**
     * The old icon font (`ci-…`) and the glyphs whose meaning our own set has everywhere: edit, search, information, a
     * hidden or private thing. The hand lens, the pencil … of a new page come from own_icon(); a `ci-…` without a drawing
     * of ours takes its Bootstrap Icons twin.
     */
    private const string OLD_GLYPH = '~(?<![\w.-])(?:ci-[a-z][\w-]*|bi-(?:pencil(?:-square)?|search|info-circle|incognito|lock)(?![\w-]))~';

    /**
     * File => how many old glyphs it may have at most. Never raise a number and never add a line. Fewer than the number is
     * fine and never fails; whoever moves the icons of a page lowers its number.
     */
    private const array OLD_GLYPHS_AT_MOST = [
        'assets/controllers/clipboard_controller.js' => 1,
        'assets/controllers/copuzzler_picker_controller.js' => 5,
        'assets/controllers/file_drop_area_controller.js' => 2,
        'assets/controllers/guest_link_picker_controller.js' => 1,
        'assets/controllers/kept_photo_controller.js' => 1,
        'assets/controllers/live_results_controller.js' => 3,
        'assets/controllers/multiscan_picker_controller.js' => 1,
        'assets/controllers/partner_co_members_controller.js' => 1,
        'assets/controllers/results_desk_controller.js' => 1,
        'assets/controllers/submit_prevention_controller.js' => 2,
        'assets/controllers/time_form_autocomplete_controller.js' => 1,
        'assets/displays/editor_panel.js' => 1,
        'assets/notice.js' => 1,
        'assets/participants_sheet/preview_dialog.js' => 1,
        'assets/participants_sheet/sheet_grid.js' => 1,
        'assets/participants_sheet/sheet_toasts.js' => 1,
        'assets/participants_sheet/views/people_view.js' => 3,
        'assets/participants_sheet/views/person_editor.js' => 1,
        'assets/participants_sheet/views/round_cards_view.js' => 1,
        'assets/participants_sheet/views/team_round_view.js' => 1,
        'assets/photo_drop_area.js' => 1,
        'src/FormType/CompetitionFormType.php' => 1,
        'src/FormType/OrganizationFormType.php' => 1,
        'templates/_admin_menu_items.html.twig' => 1,
        'templates/_copuzzler_picker.html.twig' => 2,
        'templates/_group_puzzler_input.html.twig' => 1,
        'templates/_leaderboard_not_on_board.html.twig' => 1,
        'templates/_player_avatar.html.twig' => 1,
        'templates/_series_editions_table.html.twig' => 1,
        'templates/_solving_time_form.html.twig' => 8,
        'templates/added_time_recap/_achievements.html.twig' => 1,
        'templates/added_time_recap/_level_row.html.twig' => 1,
        'templates/added_tracking_recap.html.twig' => 1,
        'templates/admin/_puzzle_change_request_outcome.html.twig' => 1,
        'templates/admin/_puzzle_record_image.html.twig' => 1,
        'templates/admin/apps.html.twig' => 1,
        'templates/admin/box_text_mismatches.html.twig' => 1,
        'templates/admin/competition_approvals.html.twig' => 1,
        'templates/admin/puzzle_history.html.twig' => 3,
        'templates/admin/referral_detail.html.twig' => 1,
        'templates/admin/suspicious_times/_case_card.html.twig' => 1,
        'templates/admin/suspicious_times/_case_status.html.twig' => 1,
        'templates/admin/suspicious_times/_decision_log.html.twig' => 2,
        'templates/admin/suspicious_times/_puzzle_card.html.twig' => 1,
        'templates/affiliate_dashboard.html.twig' => 4,
        'templates/artist/detail.html.twig' => 1,
        'templates/badges_overview.html.twig' => 1,
        'templates/base.html.twig' => 11,
        'templates/claim_voucher.html.twig' => 1,
        'templates/collection_sharing/page.html.twig' => 1,
        'templates/collections/_main_collection_only.html.twig' => 2,
        'templates/collections/_selection_bar.html.twig' => 1,
        'templates/collections/add.html.twig' => 1,
        'templates/collections/arrived.html.twig' => 1,
        'templates/collections/move.html.twig' => 1,
        'templates/comparison/_filter_row.html.twig' => 1,
        'templates/comparison/_filters_modal.html.twig' => 4,
        'templates/comparison/_line_up.html.twig' => 1,
        'templates/compete/_screens_round.html.twig' => 1,
        'templates/competition/_start_time_hint.html.twig' => 1,
        'templates/competition_picker/_series_preview.html.twig' => 1,
        'templates/competition_toolkit/_card_participant_links.html.twig' => 1,
        'templates/competition_toolkit/_display_spotlight_picker.html.twig' => 1,
        'templates/competition_toolkit/advancement_steps.html.twig' => 1,
        'templates/competition_toolkit/display_settings.html.twig' => 1,
        'templates/competition_toolkit/standings.html.twig' => 2,
        'templates/components/BorrowPuzzleForm.html.twig' => 2,
        'templates/components/Comparison.html.twig' => 1,
        'templates/components/CompetitionCheckIn.html.twig' => 1,
        'templates/components/GlobalSearch.html.twig' => 2,
        'templates/components/LendPuzzleForm.html.twig' => 2,
        'templates/components/MarketplaceListing.html.twig' => 1,
        'templates/components/MultiscanTray.html.twig' => 2,
        'templates/components/PlayerHeader.html.twig' => 2,
        'templates/components/PlayerRatingProfile.html.twig' => 1,
        'templates/components/PlayerSolvedPuzzles.html.twig' => 1,
        'templates/components/PlayerStatistics.html.twig' => 1,
        'templates/components/Players/People.html.twig' => 1,
        'templates/components/Players/Search.html.twig' => 1,
        'templates/components/ReferralCodeInput.html.twig' => 1,
        'templates/components/RoundTableManager.html.twig' => 1,
        'templates/components/XpLaunchRevealModal.html.twig' => 1,
        'templates/copy_photos/_photos.html.twig' => 1,
        'templates/copy_photos/page.html.twig' => 1,
        'templates/data_import/_answer_said_message.html.twig' => 1,
        'templates/data_import/_chooser.html.twig' => 1,
        'templates/data_import/_explain.html.twig' => 1,
        'templates/data_import/_flow_footer.html.twig' => 1,
        'templates/data_import/_parsed_row.html.twig' => 1,
        'templates/data_import/_puzzle_card.html.twig' => 1,
        'templates/data_import/add.html.twig' => 2,
        'templates/data_import/add_list.html.twig' => 2,
        'templates/data_import/detail.html.twig' => 1,
        'templates/data_import/layouts.html.twig' => 1,
        'templates/data_import/not_added_rows.html.twig' => 1,
        'templates/data_import/puzzles.html.twig' => 1,
        'templates/data_import/sheet.html.twig' => 1,
        'templates/event_collection/_private_note.html.twig' => 1,
        'templates/event_collection/add.html.twig' => 1,
        'templates/event_collection/page.html.twig' => 1,
        'templates/event_manage/_round_form.html.twig' => 1,
        'templates/event_manage/_round_menu.html.twig' => 1,
        'templates/event_manage/more.html.twig' => 1,
        'templates/event_parts/_link_my_results.html.twig' => 1,
        'templates/event_parts/_round_results_inline.html.twig' => 1,
        'templates/event_photos/_upload.html.twig' => 1,
        'templates/event_wizard/_date_field.html.twig' => 1,
        'templates/event_wizard/_review_rounds.html.twig' => 1,
        'templates/event_wizard/entry.html.twig' => 1,
        'templates/event_wizard/online_evening.html.twig' => 1,
        'templates/event_wizard/puzzle.html.twig' => 1,
        'templates/event_wizard/puzzles.html.twig' => 1,
        'templates/event_wizard/review.html.twig' => 1,
        'templates/event_wizard/structure.html.twig' => 1,
        'templates/events/_manage_items.html.twig' => 1,
        'templates/feature_request/detail.html.twig' => 3,
        'templates/first_try/_conflicts.html.twig' => 1,
        'templates/for-artists.html.twig' => 1,
        'templates/gallery/_lock.html.twig' => 1,
        'templates/gallery/manage.html.twig' => 2,
        'templates/gallery_sharing/page.html.twig' => 1,
        'templates/gift_voucher/_purchased.html.twig' => 1,
        'templates/hidden_results/_add_form_field.html.twig' => 1,
        'templates/hidden_results/_attempt_row.html.twig' => 1,
        'templates/hidden_results/edit.html.twig' => 1,
        'templates/homepage.html.twig' => 3,
        'templates/insights/_empty.html.twig' => 1,
        'templates/insights/_filters.html.twig' => 1,
        'templates/insights/_findings.html.twig' => 1,
        'templates/insights/_lock.html.twig' => 1,
        'templates/insights/_questions.html.twig' => 1,
        'templates/insights/frames/_partner_names.html.twig' => 1,
        'templates/insights/frames/pairs.html.twig' => 1,
        'templates/insights/frames/top.html.twig' => 2,
        'templates/insights/line_up/_card_line_up.html.twig' => 1,
        'templates/insights/line_up/_estimates_for_rows.html.twig' => 1,
        'templates/karma/history.html.twig' => 1,
        'templates/league/_tables.html.twig' => 1,
        'templates/league_manage/_layout.html.twig' => 1,
        'templates/league_manage/puzzle_plan/_thumb.html.twig' => 1,
        'templates/league_manage/puzzles.html.twig' => 1,
        'templates/league_manage/teams.html.twig' => 1,
        'templates/league_wizard/basics.html.twig' => 1,
        'templates/league_wizard/teams.html.twig' => 1,
        'templates/lend-borrow/borrow.html.twig' => 2,
        'templates/lend-borrow/history.html.twig' => 1,
        'templates/lend-borrow/lend.html.twig' => 2,
        'templates/lend-borrow/pass.html.twig' => 2,
        'templates/manage_page_sections.html.twig' => 1,
        'templates/manage_round_puzzles.html.twig' => 1,
        'templates/membership.html.twig' => 4,
        'templates/membership/_free_trial_start_form.html.twig' => 1,
        'templates/membership/_free_trial_status.html.twig' => 1,
        'templates/membership/_members_only_window.html.twig' => 1,
        'templates/membership/_subscription_discount.html.twig' => 1,
        'templates/membership/_subscription_plans.html.twig' => 2,
        'templates/membership/_voucher_free_periods.html.twig' => 3,
        'templates/membership/native_store.html.twig' => 2,
        'templates/messaging/_conversation_list_item.html.twig' => 1,
        'templates/messaging/_ignored_card.html.twig' => 1,
        'templates/messaging/_unread_badge.html.twig' => 1,
        'templates/messaging/conversation_detail.html.twig' => 2,
        'templates/messaging/start_conversation.html.twig' => 2,
        'templates/messaging/start_conversation_modal.html.twig' => 2,
        'templates/messaging/start_marketplace_conversation_modal.html.twig' => 2,
        'templates/modals/announcements/_free_trial_offer.html.twig' => 1,
        'templates/modals/announcements/_gift_voucher.html.twig' => 2,
        'templates/moderators/guide.html.twig' => 15,
        'templates/msp_rating/card.html.twig' => 1,
        'templates/multiscan/index.html.twig' => 2,
        'templates/my_activity.html.twig' => 5,
        'templates/my_data/_puzzle_row_form.html.twig' => 2,
        'templates/my_data/_result_row_form.html.twig' => 2,
        'templates/my_data/_result_row_modal.html.twig' => 1,
        'templates/my_data/_results.html.twig' => 2,
        'templates/my_data/puzzle_row.html.twig' => 1,
        'templates/my_data/result_row.html.twig' => 1,
        'templates/my_fields/_manage.html.twig' => 1,
        'templates/my_fields/_previously_owned_values.html.twig' => 1,
        'templates/my_fields/_result_block.html.twig' => 2,
        'templates/my_fields/_values_form.html.twig' => 1,
        'templates/my_fields/_values_modal.html.twig' => 1,
        'templates/native/_menu_items.html.twig' => 2,
        'templates/native/confirm_sign_in.html.twig' => 1,
        'templates/native/more.html.twig' => 1,
        'templates/native/you.html.twig' => 1,
        'templates/notifications/_event.html.twig' => 1,
        'templates/notifications/_who.html.twig' => 1,
        'templates/oauth2/consent.html.twig' => 11,
        'templates/official_results/results_desk.html.twig' => 1,
        'templates/onboarding/finish_profile.html.twig' => 1,
        'templates/online_rounds/_setting_extra_time.html.twig' => 1,
        'templates/online_rounds/_settings_form.html.twig' => 2,
        'templates/online_rounds/links.html.twig' => 1,
        'templates/online_venue/_solved_ahead.html.twig' => 1,
        'templates/organizer/_edit_summary.html.twig' => 1,
        'templates/pairs_and_teams/_guests.html.twig' => 1,
        'templates/pairs_and_teams/_members.html.twig' => 1,
        'templates/pairs_and_teams/_team_card.html.twig' => 1,
        'templates/pairs_and_teams/guest_claims.html.twig' => 1,
        'templates/pairs_and_teams/guest_link.html.twig' => 1,
        'templates/pairs_and_teams/index.html.twig' => 1,
        'templates/participants_sheet/_tools_menu.html.twig' => 1,
        'templates/partner_finder/_filters.html.twig' => 1,
        'templates/partner_finder/_listing_action.html.twig' => 1,
        'templates/partner_finder/_listing_row.html.twig' => 1,
        'templates/photo_stash/_photo_drop_area.html.twig' => 1,
        'templates/player/_header_actions_menu.html.twig' => 2,
        'templates/player_profile.html.twig' => 4,
        'templates/player_statistics/_free_sections.html.twig' => 2,
        'templates/players/_search.html.twig' => 1,
        'templates/players/card.html.twig' => 1,
        'templates/previously_owned/_entry.html.twig' => 1,
        'templates/previously_owned/entry.html.twig' => 1,
        'templates/puzzle-report/_dropdown_action.html.twig' => 1,
        'templates/puzzle-report/_propose_changes_form.html.twig' => 1,
        'templates/puzzle-report/_tabs.html.twig' => 1,
        'templates/puzzle-report/propose_changes.html.twig' => 1,
        'templates/puzzle-tracker-app.html.twig' => 1,
        'templates/puzzle/_detail_actions_menu.html.twig' => 2,
        'templates/puzzle/_popular_row.html.twig' => 1,
        'templates/puzzle/_popular_strip_nav.html.twig' => 2,
        'templates/puzzle_detail.html.twig' => 2,
        'templates/puzzle_library.html.twig' => 1,
        'templates/puzzle_library/_collection_row.html.twig' => 1,
        'templates/puzzle_library/_list_tile.html.twig' => 2,
        'templates/puzzle_picker/_card.html.twig' => 1,
        'templates/puzzle_picker/_presets.html.twig' => 1,
        'templates/puzzle_qa/_menu.html.twig' => 1,
        'templates/puzzle_qa/_question_body.html.twig' => 1,
        'templates/puzzle_qa/_question_row.html.twig' => 1,
        'templates/puzzle_qa/mine.html.twig' => 1,
        'templates/puzzle_result/_body.html.twig' => 1,
        'templates/puzzles_needing_improvement.html.twig' => 1,
        'templates/records/index.html.twig' => 1,
        'templates/referees/competition_referees.html.twig' => 1,
        'templates/registration_welcome.html.twig' => 1,
        'templates/result_comments/_comment.html.twig' => 1,
        'templates/result_page/_next.html.twig' => 1,
        'templates/result_photos/_form_row.html.twig' => 2,
        'templates/result_picture/editor.html.twig' => 1,
        'templates/result_social/_post_footer.html.twig' => 1,
        'templates/result_social/_reactors.html.twig' => 1,
        'templates/results_import/confirm.html.twig' => 1,
        'templates/review_results/_suspicious_times.html.twig' => 1,
        'templates/round_results.html.twig' => 1,
        'templates/round_results/_official.html.twig' => 1,
        'templates/round_results/_player_times.html.twig' => 1,
        'templates/round_results/_unofficial.html.twig' => 1,
        'templates/seating/round_seating.html.twig' => 1,
        'templates/sell-swap/_dropdown_action.html.twig' => 1,
        'templates/sell-swap/_own_offer_lines.html.twig' => 1,
        'templates/sell-swap/add_item.html.twig' => 2,
        'templates/sell-swap/detail.html.twig' => 1,
        'templates/sell-swap/history.html.twig' => 1,
        'templates/sell-swap/modal.html.twig' => 2,
        'templates/settings/_rows.html.twig' => 1,
        'templates/shared_collection/add.html.twig' => 1,
        'templates/site_search/_panel.html.twig' => 6,
        'templates/site_search/_results.html.twig' => 5,
        'templates/site_search/_show_all.html.twig' => 1,
        'templates/stopwatch.html.twig' => 12,
        'templates/unlisted_puzzles/_add_to_catalogue_form.html.twig' => 1,
        'templates/unlisted_puzzles/_row.html.twig' => 1,
        'templates/unlisted_puzzles/detail.html.twig' => 1,
        'templates/unsolved_puzzles/detail.html.twig' => 1,
        'templates/wishlist/detail.html.twig' => 1,
        'templates/xp/_launch_reveal_tease.html.twig' => 1,
        'templates/xp_leaderboard.html.twig' => 1,
    ];

    /** @var null|array<string, string> file => contents */
    private static null|array $sources = null;

    /**
     * @param array<string, string> $allowed file, or a folder ending with "/" => why its glyph stays
     */
    #[DataProvider('provideMeanings')]
    public function testAMeaningDoesNotGetItsOldGlyphBack(string $glyph, null|string $words, array $allowed, string $instead, string $old): void
    {
        self::assertNotSame([], self::glyphLines("<p>\n" . $old . "\n</p>", $glyph, $words), 'The rule does not see the markup it is there for');

        $scanned = 0;
        $found = [];

        foreach (self::sources() as $file => $contents) {
            $scanned++;

            if (self::isAllowed($file, $allowed)) {
                continue;
            }

            foreach (self::glyphLines($contents, $glyph, $words) as $line) {
                $found[] = $file . ':' . $line;
            }
        }

        self::assertGreaterThan(1000, $scanned, 'The scan found almost no files');
        self::assertSame([], $found, 'Use ' . $instead . ' - docs/design-system/icons.md');
    }

    /**
     * @return iterable<string, array{glyph: string, words: null|string, allowed: array<string, string>, instead: string, old: string}>
     */
    public static function provideMeanings(): iterable
    {
        yield 'Unboxed is the crossed picture, not a crossed eye (hidden) and not a box (your copy)' => [
            'glyph' => '~\bbi-(?:eye-slash|box(?:-seam)?)(?![-\w])|\'(?:eye-slash|box-seam)\'~',
            'words' => '~unboxed~i',
            'allowed' => [
                'templates/event_manage/_round_puzzle.html.twig' => self::ORGANISER,
                'templates/event_wizard/_review_rounds.html.twig' => self::ORGANISER,
                'templates/event_wizard/puzzles.html.twig' => self::ORGANISER,
                'templates/methodology/index.html.twig' => 'how much a puzzle needs its box, a trait of the puzzle',
            ],
            'instead' => "own_icon('unboxed')",
            'old' => '<i class="bi bi-eye-slash"></i> {{ \'unboxed\'|trans }}',
        ];

        yield 'A personal best is the lightning, a fastest time the cup - no star (favourite player), no trophy glyph' => [
            'glyph' => '~\b(?:bi|ci)-(?:star|trophy)(?!s)~',
            'words' => '~personal_?best|is_?best|my_?best|own_best|best_leads|practice\.best|fastest|gap_?to_?best|puzzle_?record|beat_?my_?record~i',
            'allowed' => [],
            'instead' => "own_icon('best') or own_icon('place')",
            'old' => '{% if row.isBest %}<i class="bi bi-star-fill text-warning"></i>{% endif %}',
        ];

        yield 'How far behind the fastest is the crown - the cup is a place or the fastest time itself' => [
            'glyph' => '~\b(?:bi|ci)-(?:star|trophy|1-circle|crown)(?!s)|own_icon\(\'place\'~',
            'words' => '~gap_?to_?(?:fastest|leader)|\bto_leader~i',
            'allowed' => [],
            'instead' => "own_icon('crown')",
            'old' => '<span title="{{ \'puzzle_times.leaderboard.gap_to_fastest\'|trans }}">{{ own_icon(\'place\', \'line\', \'bi\') }}{{ to_leader|gapTime }}</span>',
        ];

        yield 'The star is a favourite player and is drawn by our own set - a rating keeps its yellow star' => [
            'glyph' => '~\b(?:bi|ci)-star(?!s)~',
            'words' => null,
            'allowed' => [
                'templates/rating/_rate_transaction_form.html.twig' => self::RATING,
                'templates/rating/_rating_stars.html.twig' => self::RATING,
                'templates/marketplace/_listing_card.html.twig' => self::RATING,
                'templates/messaging/_conversation_list_item.html.twig' => self::RATING,
                'templates/messaging/_system_message_bubble.html.twig' => self::RATING,
                'templates/notifications/_event.html.twig' => self::RATING,
                'templates/my_fields/_inputs.html.twig' => self::RATING,
                'templates/players/_card.html.twig' => 'the player card changes as a whole in a part of its own',
                'templates/collections/_make_default_button.html.twig' => 'the default list: choices to be drawn',
                'templates/gallery/manage.html.twig' => 'the cover photo: choices to be drawn',
                'templates/methodology/index.html.twig' => 'how first tries count in the rating: choices to be drawn',
            ],
            'instead' => "own_icon('fav')",
            'old' => '<i class="ci-star-filled text-warning me-1"></i>',
        ];

        yield 'The lightning is a personal best and is drawn by our own set - never speed, power or XP' => [
            'glyph' => '~\b(?:bi|ci)-lightning~',
            'words' => null,
            'allowed' => [
                'templates/home_feed/cards/beat.html.twig' => 'how much faster somebody else was: no icon of the set says it, choices to be drawn',
                'templates/guides/_guide_base.html.twig' => 'a guide about getting faster: choices to be drawn',
                'templates/methodology/index.html.twig' => 'a large picture for the MSP Rating: choices to be drawn',
                'templates/puzzle-tracker-app.html.twig' => 'a large picture for people who like speed: choices to be drawn',
            ],
            'instead' => "own_icon('best'), nothing beside XP",
            'old' => '<i class="bi bi-lightning-charge-fill"></i> 120 XP',
        ];

        yield 'A 1 in a circle was the fastest time in one place and the 1st try in another' => [
            'glyph' => '~\b1-circle\b~',
            'words' => null,
            'allowed' => [],
            'instead' => "own_icon('place') or own_icon('first')",
            'old' => '<i class="bi bi-1-circle"></i>',
        ];

        yield 'The target is the 1st try' => [
            'glyph' => '~\bbi-bullseye\b~',
            'words' => null,
            'allowed' => [
                'templates/puzzle/_difficulty_section.html.twig' => 'how predictable a puzzle is: choices to be drawn',
                'templates/methodology/index.html.twig' => 'how predictable a puzzle is: choices to be drawn',
                'templates/online_rounds/control.html.twig' => self::ORGANISER,
                'templates/online_rounds/review.html.twig' => self::ORGANISER,
            ],
            'instead' => "own_icon('first')",
            'old' => '<i class="bi bi-bullseye"></i>',
        ];

        yield 'An event is the calendar with a star - no diamond, and no trophy (the cup is a place and the fastest time)' => [
            'glyph' => '~\b(?:bi|ci)-(?:trophy|diamond|calendar-event)\b~',
            'words' => null,
            'allowed' => [
                'templates/compete/' => self::ORGANISER,
                'templates/competition_toolkit/' => self::ORGANISER,
                'templates/event_manage/' => self::ORGANISER,
                'templates/event_parts/_round_results_inline.html.twig' => self::ORGANISER,
                'templates/event_wizard/' => self::ORGANISER,
                'templates/events/_header.html.twig' => self::ORGANISER,
                'templates/events/_manage_items.html.twig' => self::ORGANISER,
                'templates/events/organized.html.twig' => self::ORGANISER,
                'templates/league/' => self::ORGANISER,
                'templates/league_manage/' => self::ORGANISER,
                'templates/manage_competition_series.html.twig' => self::ORGANISER,
                'templates/official_results/' => self::ORGANISER,
                'templates/online_join/' => self::ORGANISER,
                'templates/online_rounds/' => self::ORGANISER,
                'templates/online_venue/' => self::ORGANISER,
                'templates/restructure/' => self::ORGANISER,
                'templates/round_results.html.twig' => self::ORGANISER,
                'templates/round_results/' => self::ORGANISER,
                'templates/admin/' => 'administration',
                'templates/_account_menu_items.html.twig' => self::MENU,
                'templates/base.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
                'templates/players/_card.html.twig' => 'the player card changes as a whole in a part of its own',
                'templates/components/Players/MostActive.html.twig' => 'a milestone of a player: choices to be drawn',
                'templates/methodology/index.html.twig' => 'the skill of a player: choices to be drawn',
                'src/Value/XpLaunchRevealHighlight.php' => 'the top tier of an achievement: choices to be drawn',
            ],
            'instead' => "own_icon('event')",
            'old' => '<i class="bi bi-trophy-fill"></i> {{ time.competitionName }}',
        ];

        yield 'The gem is membership and is drawn by our own set' => [
            'glyph' => '~\bbi-gem\b~',
            'words' => null,
            'allowed' => [],
            'instead' => "own_icon('gem')",
            'old' => '<i class="bi bi-gem"></i>',
        ];

        yield 'Membership is the gem - no heart, star or person' => [
            'glyph' => '~\b(?:bi|ci)-(?:heart|star|person|user)(?!s)~',
            'words' => '~player_header\.member\b|menu\.membership|membership\.modal\.cta~',
            'allowed' => [
                'templates/base.html.twig' => self::MENU,
                'templates/native/_menu_items.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
                'templates/native/you.html.twig' => self::MENU,
            ],
            'instead' => "own_icon('gem')",
            'old' => '<a class="player-head-member"><i class="ci-heart-filled"></i> {{ \'player_header.member\'|trans }}</a>',
        ];

        yield 'The referral program is the gift - no heart (wishlist), no megaphone' => [
            'glyph' => '~\b(?:bi|ci)-(?:heart|megaphone)~',
            'words' => '~referral|affiliate~i',
            'allowed' => [
                'templates/_account_menu_items.html.twig' => self::MENU,
                'templates/admin/' => 'administration',
            ],
            'instead' => "own_icon('gift')",
            'old' => '<i class="ci-heart me-1"></i> {{ \'referral.supporters.title\'|trans }}',
        ];

        yield 'Helpful, karma and thanks are the thumb - no heart (wishlist)' => [
            'glyph' => '~\b(?:bi|ci)-(?:heart|hand-thumbs-up)~',
            'words' => '~karma|helpful|thanks~i',
            'allowed' => ['assets/online/console_video.js' => self::ORGANISER],
            'instead' => "own_icon('thumb')",
            'old' => "{{ hub_row(path('karma_explainer'), 'bi-heart', 'karma') }}",
        ];

        yield 'The flame is the streak and is drawn by our own set' => [
            'glyph' => '~\b(?:bi|ci)-(?:fire|flame)\b~',
            'words' => null,
            'allowed' => [],
            'instead' => "own_icon('streak')",
            'old' => '<i class="bi bi-fire text-danger"></i>',
        ];

        yield 'The steaming cup is Relax and is drawn by our own set' => [
            'glyph' => '~\bbi-cup-hot~',
            'words' => null,
            'allowed' => [
                'templates/edit-time.html.twig' => self::ADD_FORM,
                'templates/edit-time_modal.html.twig' => self::ADD_FORM,
                'templates/puzzle_add.html.twig' => self::ADD_FORM,
            ],
            'instead' => "own_icon('relax')",
            'old' => '<i class="bi bi-cup-hot"></i> {{ \'badge.relax\'|trans }}',
        ];

        yield 'The stopwatch is a time (how long) and is drawn by our own set' => [
            'glyph' => '~\bbi-stopwatch~',
            'words' => null,
            'allowed' => [
                'templates/edit-time.html.twig' => self::ADD_FORM,
                'templates/edit-time_modal.html.twig' => self::ADD_FORM,
                'templates/puzzle_add.html.twig' => self::ADD_FORM,
                'templates/home_feed/_group_meta.html.twig' => 'the fastest time of a group: choices to be drawn',
                'templates/home_feed/cards/puzzle_group.html.twig' => 'the fastest time of a group: choices to be drawn',
                'templates/_admin_menu_items.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
                'templates/for-organizers.html.twig' => self::ORGANISER,
                'templates/compete/' => self::ORGANISER,
                'templates/event_manage/' => self::ORGANISER,
                'templates/event_wizard/' => self::ORGANISER,
                'templates/live_results/' => self::ORGANISER,
                'templates/manage_competition_rounds.html.twig' => self::ORGANISER,
                'templates/manage_competition_series.html.twig' => self::ORGANISER,
                'templates/official_results/' => self::ORGANISER,
                'templates/online_join/' => self::ORGANISER,
                'templates/online_rounds/' => self::ORGANISER,
                'templates/round_results.html.twig' => self::ORGANISER,
                'templates/round_results/' => self::ORGANISER,
                'templates/series_manage/' => self::ORGANISER,
                'assets/controllers/live_results_controller.js' => self::ORGANISER,
            ],
            'instead' => "own_icon('time')",
            'old' => '<i class="bi bi-stopwatch me-1"></i>',
        ];

        yield 'The clock turning back is "when": a history, a period' => [
            'glyph' => '~\bbi-clock-history\b~',
            'words' => null,
            'allowed' => [
                'templates/puzzle/_difficulty_section.html.twig' => 'the prediction of a time: changes with the puzzle page',
                'templates/puzzle_picker/_card.html.twig' => 'no prediction yet: a state, no history',
                'templates/native/more.html.twig' => self::MENU,
                'templates/admin/' => 'administration',
                'templates/compete/' => self::ORGANISER,
                'templates/event_wizard/' => self::ORGANISER,
                'assets/controllers/live_results_controller.js' => self::ORGANISER,
            ],
            'instead' => "own_icon('period')",
            'old' => '<i class="bi bi-clock-history me-1"></i>',
        ];

        yield 'I solved it is the circle with a tick of our own set' => [
            'glyph' => '~\b(?:bi|ci)-(?:check|check2|check2-circle|check-circle(?:-fill)?)(?![-\w])~',
            'words' => '~mark_solved\.|\bstatus\.solved|puzzles_solved_by_user|isSolvedPuzzles~',
            'allowed' => [],
            'instead' => "own_icon('solved')",
            'old' => '<span class="badge"><i class="ci-check"></i> {{ \'status.solved\'|trans }}</span>',
        ];

        yield 'How many times solved is the piece with a tick' => [
            'glyph' => '~\bbi-arrow-repeat\b~',
            'words' => '~attempts\b|\btries\b~',
            'allowed' => ['templates/_result_pill.html.twig' => 'the relay, on the line beside, keeps the round arrows'],
            'instead' => "own_icon('times')",
            'old' => '<i class="bi bi-arrow-repeat"></i>{{ \'result_page.tries\'|trans }}',
        ];

        yield 'A pair is two people, a team is three, one is solo' => [
            'glyph' => '~\bbi-(?:people|person)(?:-fill)?(?![-\w])~',
            'words' => '~\bis_?(?:team|group|pair)\b|line_?up|teamName|display\.(?:solo|pair|team)|item\.team\b|pairs_and_teams\.title~i',
            'allowed' => [
                'templates/competition/' => self::ORGANISER,
                'templates/league/' => self::ORGANISER,
                'templates/event_parts/' => self::ORGANISER,
                'templates/event_wizard/' => self::ORGANISER,
                'templates/official_results/' => self::ORGANISER,
                'templates/round_results/' => self::ORGANISER,
                'templates/standing/' => self::ORGANISER,
                'templates/competitor_page/' => self::ORGANISER,
            ],
            'instead' => "own_icon('one'), own_icon('pair') or own_icon('team')",
            'old' => '{% if subject.isTeam %}<i class="bi bi-people-fill"></i>{% endif %}',
        ];

        yield 'A collection is the pile of our own set - no bookmark (reserved)' => [
            'glyph' => '~\bbi-(?:collection\b|bookmark-(?:plus|dash|check-fill))~',
            'words' => null,
            'allowed' => [
                'templates/puzzle_add.html.twig' => self::ADD_FORM,
                'templates/collections/_form_fields.html.twig' => 'the picture a player picks for a collection',
                'templates/site_search/_results.html.twig' => 'a series: choices to be drawn',
                'templates/_account_menu_items.html.twig' => self::MENU,
                'templates/marketplace/_listing_card.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/sell-swap/_item_card.html.twig' => 'the offer card changes as a whole in a part of its own',
            ],
            'instead' => "own_icon('list')",
            'old' => '<i class="bi bi-bookmark-plus me-1"></i>',
        ];

        yield 'The shop is an offer, the marketplace' => [
            'glyph' => '~\b(?:bi|ci)-(?:shop|tag|bag)\b(?!-)~',
            'words' => null,
            'allowed' => [
                'templates/marketplace/_offer_facts.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/seating/' => self::ORGANISER,
                'assets/participants_sheet/' => self::ORGANISER,
                'templates/base.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
                'templates/admin/' => 'administration',
                'templates/marketplace/_listing_card.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/sell-swap/_item_card.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/marketplace/event_offers_picker.html.twig' => 'bringing a puzzle to an event: choices to be drawn',
                'templates/messaging/_conversation_bring_to_event.html.twig' => 'bringing a puzzle to an event: choices to be drawn',
                'templates/result_picture/editor.html.twig' => 'the label under a picture',
                'templates/online_venue/' => self::ORGANISER,
            ],
            'instead' => "own_icon('offer'), own_icon('brand')",
            'old' => '<i class="bi bi-shop me-2"></i>',
        ];

        yield 'The bookmark is a reserved offer' => [
            'glyph' => '~\bbi-bookmark~',
            'words' => '~reserv~i',
            'allowed' => [
                'templates/marketplace/_listing_card.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/sell-swap/_item_card.html.twig' => 'the offer card changes as a whole in a part of its own',
            ],
            'instead' => "own_icon('saved')",
            'old' => '<i class="bi bi-bookmark-check"></i> {{ \'sell_swap_list.mark_reserved.button\'|trans }}',
        ];

        yield 'The box is your copy' => [
            'glyph' => '~\bbi-box-seam\b~',
            'words' => '~your_copy|owned|my_box~i',
            'allowed' => [],
            'instead' => "own_icon('box')",
            'old' => '<i class="bi bi-box-seam"></i> {{ \'your_copy.title\'|trans }}',
        ];

        yield 'A photo is the camera of our own set' => [
            'glyph' => '~\bbi-camera(?:-fill)?(?![-\w])~',
            'words' => null,
            'allowed' => [
                'templates/result_photos/_form_row.html.twig' => 'the photo field changes with the form',
                'templates/sell-swap/_listing_photos_badge.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/compete/' => self::ORGANISER,
                'templates/online_rounds/' => self::ORGANISER,
            ],
            'instead' => "own_icon('photo')",
            'old' => '<i class="bi bi-camera"></i>',
        ];

        yield 'An artist is the palette of our own set' => [
            'glyph' => '~\bbi-palette\b~',
            'words' => null,
            'allowed' => [
                'templates/gift_membership.html.twig' => 'the colours of a voucher, no artist',
                'templates/modals/announcements/_gift_voucher.html.twig' => 'the colours of a voucher, no artist',
                'templates/_admin_menu_items.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
            ],
            'instead' => "own_icon('artist')",
            'old' => '<i class="bi bi-palette"></i>',
        ];

        yield 'A brand is the tag' => [
            'glyph' => '~\bci-view-grid\b~',
            'words' => null,
            'allowed' => [
                'templates/oauth2/consent.html.twig' => 'the rights an outside app asks for, one list of glyphs',
                'templates/native/more.html.twig' => self::MENU,
            ],
            'instead' => "own_icon('brand')",
            'old' => '<i class="ci-view-grid"></i>',
        ];

        yield 'Hidden is the crossed eye of our own set' => [
            'glyph' => '~\bbi-eye-slash\b~',
            'words' => null,
            'allowed' => [
                'assets/displays/' => self::ORGANISER,
                'assets/controllers/password_toggle_controller.js' => 'shows and hides a password, a control',
                'assets/controllers/results_desk_controller.js' => self::ORGANISER,
                'templates/data_import/sheet.html.twig' => 'a column that is not imported',
                'templates/unlisted_puzzles/' => 'a puzzle kept for its owner alone: choices to be drawn',
                'templates/admin/' => 'administration',
                'templates/competition_toolkit/' => self::ORGANISER,
                'templates/competitor_page/' => self::ORGANISER,
                'templates/event_manage/' => self::ORGANISER,
                'templates/event_parts/' => self::ORGANISER,
                'templates/league/' => self::ORGANISER,
                'templates/league_manage/' => self::ORGANISER,
                'templates/league_ranking/' => self::ORGANISER,
                'templates/manage_competition_registration.html.twig' => self::ORGANISER,
                'templates/manage_page_sections.html.twig' => self::ORGANISER,
                'templates/manage_round_puzzles.html.twig' => self::ORGANISER,
                'templates/manage_round_stopwatch.html.twig' => self::ORGANISER,
                'templates/official_results/' => self::ORGANISER,
                'templates/online_rounds/' => self::ORGANISER,
                'templates/organizer/' => self::ORGANISER,
            ],
            'instead' => "own_icon('hidden')",
            'old' => '<i class="bi bi-eye-slash"></i>',
        ];

        yield 'What next? is the picker of our own set' => [
            'glyph' => '~\bbi-shuffle\b~',
            'words' => null,
            'allowed' => [
                'templates/_account_menu_items.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
                'templates/league_manage/' => self::ORGANISER,
                'templates/seating/' => self::ORGANISER,
            ],
            'instead' => "own_icon('next')",
            'old' => '<i class="bi bi-shuffle me-1"></i>',
        ];

        yield 'A bulb is Insights or a tip, never one glyph for both' => [
            'glyph' => '~\bbi-lightbulb(?:-fill)?\b~',
            'words' => null,
            'allowed' => [
                'templates/base.html.twig' => self::MENU,
                'templates/_account_menu_items.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
                'templates/edit-time.html.twig' => self::ADD_FORM,
                'assets/controllers/time_form_autocomplete_controller.js' => self::ADD_FORM,
                'templates/_barcode_scanner_hud.html.twig' => 'the torch of the camera, a control',
                'assets/controllers/barcode_scanner_controller.js' => 'the torch of the camera, a control',
                'templates/admin/' => 'administration',
                'templates/competition_toolkit/' => self::ORGANISER,
                'templates/event_wizard/' => self::ORGANISER,
            ],
            'instead' => "own_icon('insights'), own_icon('tip') or own_icon('wrench')",
            'old' => '<i class="bi bi-lightbulb me-1"></i>',
        ];

        yield 'Achievements are the medal of our own set' => [
            'glyph' => '~\bbi-award\b(?!-)~',
            'words' => null,
            'allowed' => [
                'templates/_account_menu_items.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
                'src/Value/PageSectionType.php' => self::ORGANISER,
            ],
            'instead' => "own_icon('medal')",
            'old' => '<i class="bi bi-award"></i>',
        ];

        yield 'My data is the table, import and export the arrows of our own set' => [
            'glyph' => '~\bbi-(?:table|file-earmark-spreadsheet)\b(?!-)~',
            'words' => null,
            'allowed' => [
                'assets/participants_sheet/' => self::ORGANISER,
                'templates/_account_menu_items.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
                'templates/data_import/sheet.html.twig' => 'one sheet of the file',
                'templates/admin/' => 'administration',
                'templates/for-organizers.html.twig' => self::ORGANISER,
                'templates/results_import/' => self::ORGANISER,
                'templates/participants_sheet/' => self::ORGANISER,
                'templates/competition/' => self::ORGANISER,
                'templates/comparison/_results.html.twig' => 'the switch between a table and cards: how it is shown, not whose data',
            ],
            'instead' => "own_icon('data'), own_icon('import') or own_icon('export')",
            'old' => '<i class="bi bi-table me-1"></i>',
        ];

        yield 'Home is the house of our own set' => [
            'glyph' => '~\b(?:bi-house(?:-door)?|ci-home)\b(?!-)~',
            'words' => null,
            'allowed' => [
                'templates/base.html.twig' => self::MENU,
            ],
            'instead' => "own_icon('home')",
            'old' => '<i class="ci-home me-1"></i>',
        ];

        yield 'Questions of the FAQ have the icon of our own set' => [
            'glyph' => '~\bbi-patch-question\b~',
            'words' => null,
            'allowed' => [
                'templates/base.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
            ],
            'instead' => "own_icon('faq')",
            'old' => '<i class="bi bi-patch-question"></i>',
        ];

        yield 'The partner finder is a person with a plus' => [
            'glyph' => '~\bbi-(?:people|person-plus)(?:-fill)?(?![-\w])~',
            'words' => '~partner_finder~i',
            'allowed' => [
                'templates/native/more.html.twig' => self::MENU,
            ],
            'instead' => "own_icon('pplus')",
            'old' => '<i class="bi bi-people-fill"></i> {{ \'partner_finder.page.found_here\'|trans }}',
        ];

        yield 'Developers have the icon of our own set' => [
            'glyph' => '~\bbi-code-slash\b~',
            'words' => null,
            'allowed' => [
                'templates/native/more.html.twig' => self::MENU,
            ],
            'instead' => "own_icon('code')",
            'old' => '<i class="bi bi-code-slash"></i>',
        ];

        yield 'Two bubbles are messages between players, one bubble a comment or a question - no bubble glyph' => [
            'glyph' => '~\b(?:bi|ci)-(?:chat|message)~',
            'words' => null,
            'allowed' => [
                'templates/marketplace/_listing_card.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/event_manage/' => self::ORGANISER,
                'templates/online_rounds/' => self::ORGANISER,
                'templates/components/MultiscanTray.html.twig' => 'a note of one\'s own: choices to be drawn',
                'templates/data_import/_not_ready.html.twig' => 'rows that wait for an answer: choices to be drawn',
                'templates/fair-use-policy.html.twig' => 'telling us about a project: choices to be drawn',
            ],
            'instead' => "own_icon('chat') or own_icon('comment')",
            'old' => '<i class="bi bi-chat-dots me-2"></i>{{ \'messaging.title\'|trans }}',
        ];

        yield 'A message is no letter - the envelope is e-mail' => [
            'glyph' => '~\b(?:bi|ci)-(?:envelope|mail)~',
            'words' => '~messaging\.|player_header\.message|start_conversation~',
            'allowed' => [
                'templates/marketplace/_listing_card.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/sell-swap/_item_card.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/messaging/_unread_badge.html.twig' => self::MENU,
            ],
            'instead' => "own_icon('chat')",
            'old' => '<i class="bi bi-envelope me-1"></i> {{ \'messaging.send_message\'|trans }}',
        ];

        yield 'Compare is the scales' => [
            'glyph' => '~\bbi-arrow-left-right\b~',
            'words' => '~compar|players\.card~i',
            'allowed' => [
                'templates/players/_card.html.twig' => 'the player card changes as a whole in a part of its own',
                'templates/msp_rating/_card.html.twig' => 'the player card changes as a whole in a part of its own',
            ],
            'instead' => "own_icon('compare')",
            'old' => '<i class="bi bi-arrow-left-right"></i> {{ \'comparison_entry.add\'|trans }}',
        ];

        yield 'The heart is the wishlist and is drawn by our own set' => [
            'glyph' => '~\b(?:bi|ci)-[\w-]*heart~',
            'words' => null,
            'allowed' => [
                'templates/_puzzle_library_item.html.twig' => 'the box with a heart on "It arrived" waits for a decision',
                'templates/_account_menu_items.html.twig' => self::MENU,
                'templates/marketplace/_listing_card.html.twig' => 'the offer card changes as a whole in a part of its own',
                'templates/native/more.html.twig' => self::MENU,
                'templates/native/you.html.twig' => self::MENU,
                'assets/online/board_panel.js' => self::ORGANISER,
            ],
            'instead' => "own_icon('wish')",
            'old' => '<i class="bi bi-heart-fill"></i> {{ \'wish_list.on_wishlist\'|trans }}',
        ];

        yield 'The way to the events is the calendar with a star, a plain calendar is a date' => [
            'glyph' => '~\b(?:bi|ci)-calendar~',
            'words' => '~menu\.events|browse\.events|path\(\'events\'\)|event\.isSeries~',
            'allowed' => [
                'templates/base.html.twig' => self::MENU,
                'templates/native/more.html.twig' => self::MENU,
            ],
            'instead' => "own_icon('event')",
            'old' => '<a href="{{ path(\'events\') }}"><i class="ci-calendar"></i> {{ \'menu.events\'|trans }}</a>',
        ];
    }

    public function testNoPageGetsMoreOldGlyphs(): void
    {
        self::assertSame(2, self::oldGlyphs('page.html.twig', '<i class="ci-edit"></i> {# ci-trash #} <i class="bi bi-search"></i> <i class="bi bi-lock-fill"></i>'));

        $tooMany = [];

        foreach (self::sources() as $file => $contents) {
            $count = self::oldGlyphs($file, $contents);
            $most = self::OLD_GLYPHS_AT_MOST[$file] ?? 0;

            if ($count > $most) {
                $tooMany[] = $file . ': ' . $count . ' old glyphs, at most ' . $most;
            }
        }

        self::assertSame([], $tooMany, "Use own_icon('edit'), 'search', 'info', 'hidden', 'lock' …, for a `ci-…` without a drawing of ours its Bootstrap Icons twin - docs/design-system/icons.md");
    }

    private static function oldGlyphs(string $file, string $contents): int
    {
        if (str_ends_with($file, '.twig')) {
            $contents = (string) preg_replace('~\{#.*?#\}~s', '', $contents);
        }

        return (int) preg_match_all(self::OLD_GLYPH, $contents);
    }

    /**
     * @param array<string, string> $allowed
     */
    private static function isAllowed(string $file, array $allowed): bool
    {
        return isset($allowed[$file]) || array_any(array_keys($allowed), static fn (string $place): bool => str_ends_with($place, '/') && str_starts_with($file, $place));
    }

    /**
     * @return list<int>
     */
    private static function glyphLines(string $contents, string $glyph, null|string $words): array
    {
        if (preg_match($glyph, $contents) !== 1) {
            return [];
        }

        $lines = explode("\n", $contents);
        $found = [];

        foreach ($lines as $index => $line) {
            if (preg_match($glyph, $line) !== 1) {
                continue;
            }

            if ($words === null || preg_match($words, implode("\n", array_slice($lines, max(0, $index - 1), $index === 0 ? 2 : 3))) === 1) {
                $found[] = $index + 1;
            }
        }

        return $found;
    }

    /**
     * Templates, scripts and the PHP that names an icon - not the icon font's own style sheets. Read once for all rules.
     *
     * @return array<string, string>
     */
    private static function sources(): array
    {
        if (self::$sources !== null) {
            return self::$sources;
        }

        $root = dirname(__DIR__);
        $files = new Finder()->files()->in([$root . '/templates', $root . '/assets', $root . '/src'])->name(['*.twig', '*.js', '*.php'])->notPath('icons/');
        self::$sources = [];

        foreach ($files as $file) {
            self::$sources[substr($file->getPathname(), strlen($root) + 1)] = $file->getContents();
        }

        return self::$sources;
    }

    public static function tearDownAfterClass(): void
    {
        self::$sources = null;
    }
}
