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
    /** Pages of the results desk, admins, competing, venue and stage: their folds come later (docs/TODO.md "Folds") */
    public const string OTHER_PAGES = '#^(
        (admin|analytics_studio|compete
        |live_results|official_results|online_advance|online_giveaways
        |online_moderation|online_rounds|online_venue
        |seating|unofficial_results)/
        |competition_toolkit/(_display_add_form|_stopwatch_reveal|display_control|display_editor|displays)\.html\.twig$
        |manage_round_stopwatch\.html\.twig$
    )#x';

    private const string MENU = 'a menu or a panel behind its own button';
    private const string FORM = 'opens a form or a question before something is changed or removed';
    private const string FEED = 'the footer of a Home feed card, a look of its own that was chosen for it';
    private const string ROW = 'a row of a table or a card of its own component';

    /** @var array<string, array{int, string}> template => [how many, why it is not a fold] */
    private const array NOT_A_FOLD = [
        '_registration_actions.html.twig' => [2, self::FORM],
        '_footer.html.twig' => [1, self::ROW],
        '_registration_question.html.twig' => [2, self::FORM],
        '_whole_team_fields.html.twig' => [1, self::FORM],
        'competition_toolkit/_card_participant_links.html.twig' => [1, self::FORM],
        'competition_toolkit/_tool.html.twig' => [1, self::ROW],
        'competition_toolkit/divisions.html.twig' => [1, self::FORM],
        'competitor_page/page.html.twig' => [1, self::FORM],
        'data_import/_chooser.html.twig' => [1, self::FORM],
        'data_import/_flow_header.html.twig' => [1, self::MENU],
        'data_import/_pile_choose.html.twig' => [1, self::FORM],
        'data_import/add_list.html.twig' => [1, self::FORM],
        'data_import/layouts.html.twig' => [1, self::FORM],
        'data_import/sheet.html.twig' => [1, self::FORM],
        'events/_manage_items.html.twig' => [1, self::FORM],
        'events/_organized_menu.html.twig' => [1, self::MENU],
        'home_feed/cards/busy.html.twig' => [1, self::FEED],
        'home_feed/cards/more.html.twig' => [1, self::ROW],
        'home_feed/cards/puzzle_group.html.twig' => [1, self::FEED],
        'league/_phone_row.html.twig' => [1, self::ROW],
        'league/ranking/_table.html.twig' => [1, self::ROW],
        'league_manage/_night.html.twig' => [1, self::MENU],
        'league_manage/divisions.html.twig' => [1, self::FORM],
        'league_manage/puzzles.html.twig' => [1, self::MENU],
        'league_manage/settings.html.twig' => [2, self::FORM],
        'league_manage/teams.html.twig' => [2, self::FORM],
        'league_manage/weeks.html.twig' => [4, 'forms to add, a menu, and the head of a finished week, which folds the rows of its own card'],
        'league_ranking/settings.html.twig' => [1, self::FORM],
        'manage_page_sections.html.twig' => [1, self::FORM],
        'membership/_benefits.html.twig' => [1, self::ROW],
        'my_data/_columns.html.twig' => [1, self::MENU],
        'onboarding/finish_profile.html.twig' => [1, self::FORM],
        'online_stage/page.html.twig' => [1, 'part of the live sign: the number of people who may not hear the host opens beside it'],
        'organizer/_delete.html.twig' => [1, self::FORM],
        'organizer/_edit_summary.html.twig' => [1, self::FORM],
        'organizer/_menu.html.twig' => [1, self::MENU],
        'pairs_and_teams/_guests.html.twig' => [2, self::FORM],
        'pairs_and_teams/_team_card.html.twig' => [1, self::FORM],
        'pairs_and_teams/guest_claims.html.twig' => [1, self::FORM],
        'partner_finder/_listing_action.html.twig' => [2, self::FORM],
        'registration_questions/_options.html.twig' => [1, self::FORM],
        'review_results/_suspicious_times.html.twig' => [1, self::FORM],
        'unlisted_puzzles/_add_to_catalogue_form.html.twig' => [1, self::FORM],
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

        self::assertSame([], array_diff_assoc($found, $allowed), 'What opens on a tap is _fold.html.twig (DESIGN.md "The Fold Rule"). A menu or a form stands in NOT_A_FOLD with its reason.');
        self::assertSame([], array_diff_assoc($allowed, $found), 'Not there any more: take it off NOT_A_FOLD.');
        self::assertSame([], $drawnByHand, 'The parts of a fold are written only by _fold.html.twig - embed it.');
    }
}
