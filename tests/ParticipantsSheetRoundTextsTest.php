<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;

/**
 * The round texts of the participants spreadsheet (templates/participants_sheet/_texts_round.html.twig) are one JSON
 * object holding every text the round tabs' JavaScript asks for (views/team_round_view.js, solo_round_view.js,
 * round_cards_view.js, round/round_common.js) - a key the JS uses but the partial misses would show its key to the
 * organiser. Calls on the core texts (`core.t(…)`) are the core partial's business (ParticipantsSheetCoreTextsTest).
 */
final class ParticipantsSheetRoundTextsTest extends KernelTestCase
{
    // `tk(key)` = `key_pair` / `key_team`; keys built from a prefix (`paste_result_${reason}`); keys picked in a ternary
    private const array DYNAMIC = [
        'paste_result_' => ['unknown_name', 'unknown_entry', 'unknown_code', 'empty', 'not_in_round', 'waitlisted', 'below_list', 'no_entry', 'listed_again', 'new_pair', 'new_team'],
        'paste_results_' => ['intro', 'intro_tables'],
        'paste_create_' => ['pair', 'team'],
        'paste_looks_like_' => ['email', 'number', 'country'],
        'sorted_' => ['by_rank'],
        'where_tray_' => ['pair', 'team'],
        'size_too_many_' => ['pair', 'team'],
        'filter_incomplete_' => ['pair', 'team'],
        'copy_people_intro_' => ['pair', 'team'],
        'copy_people_offer_one_' => ['pair', 'team'],
        'copy_people_offer_many_' => ['pair', 'team'],
        'size_same_name_' => ['pair', 'team', 'other_pair', 'other_team'],
        'filter_without_' => ['pair', 'team'],
        'count_new_' => ['pairs', 'teams'],
        'count_' => ['pairs_matched', 'teams_matched', 'moves', 'new_people', 'to_choose', 'shared_names', 'results', 'replaces', 'skipped', 'unreadable', 'listed_twice', 'into_round', 'already_in'],
        'results_' => ['shown', 'hidden'],
        'member_' => ['ambiguous', 'unknown'],
        'added_' => ['to_round', 'new_to_round'],
        'link_' => ['live_entry', 'results_desk', 'seating'],
        'wish_tray_' => ['pair', 'team'],
        'whole_last_' => ['duo_unnamed', 'team_unnamed'],
        'whole_keeps_' => ['duo', 'team', 'paid_duo', 'paid_team'],
        'together_' => ['put_pair', 'put_team', 'check_pair', 'check_team', 'title_pair', 'title_team', 'intro_pair', 'intro_team', 'done_pair', 'done_team', 'too_many_pair', 'too_many_team', 'names_differ_pair', 'names_differ_team', 'with_others', 'too_many_there', 'full', 'not_here', 'not_in_round', 'several', 'waitlisted', 'twice', 'full_now', 'part_agreed', 'part_each_other', 'part_waits', 'part_check', 'part_one_sided'],
    ];

    private const array FILES = [
        'views/team_round_view.js',
        'views/solo_round_view.js',
        'views/round_cards_view.js',
        'round/round_common.js',
        'round/round_divisions.js',
        'round/copy_people.js',
        'round/team_wishes.js',
        'round/put_together_window.js',
        'whole_teams.js',
    ];

    public function testEveryTextTheRoundScriptsUseIsInTheJson(): void
    {
        $texts = $this->render();
        $used = [];

        foreach (self::FILES as $file) {
            $source = (string) file_get_contents(__DIR__ . '/../assets/participants_sheet/' . $file);
            // The core texts' own calls
            $source = (string) preg_replace("/core\\.tc?\\('[A-Za-z0-9_]+'/", '', $source);

            preg_match_all("/\\bt[c]?\\('([A-Za-z0-9_]+)'/", $source, $matches);
            $used = [...$used, ...$matches[1]];

            preg_match_all("/\\btk\\('([A-Za-z0-9_]+)'/", $source, $matches);
            foreach ($matches[1] as $key) {
                $used[] = $key . '_pair';
                $used[] = $key . '_team';
            }

            // `whole_…_${kind}`, by the kind of round
            preg_match_all('/`(whole_[a-z_]+)_\$\{(?:kind|model\.round\([^)]*\)\.category)\}([a-z_]*)/', $source, $matches, PREG_SET_ORDER);
            foreach ($matches as [, $key, $ending]) {
                $used[] = $key . '_duo' . $ending;
                $used[] = $key . '_team' . $ending;
            }
        }

        foreach (self::DYNAMIC as $prefix => $values) {
            foreach ($values as $value) {
                $used[] = $prefix . $value;
            }
        }

        $missing = array_values(array_diff(array_unique($used), array_keys($texts)));

        self::assertSame([], $missing, 'texts the round scripts use but _texts_round.html.twig does not have');
        self::assertGreaterThan(150, count(array_unique($used)));
    }

    // Core texts the round views ask for through a ternary
    private const array CORE_DYNAMIC = ['tab_count_pairs', 'tab_count_teams'];

    /**
     * The round views also read core texts (`this.core.t(…)` / `.tc(…)`): every one must be in the core partial
     * (templates/participants_sheet/_texts_core.html.twig) - review D NIT.
     */
    public function testEveryCoreTextTheRoundScriptsUseIsInTheCoreJson(): void
    {
        $texts = $this->render('participants_sheet/_texts_core.html.twig');
        $used = self::CORE_DYNAMIC;

        foreach (self::FILES as $file) {
            $source = (string) file_get_contents(__DIR__ . '/../assets/participants_sheet/' . $file);
            preg_match_all("/core\\.tc?\\('([A-Za-z0-9_]+)'/", $source, $matches);
            $used = [...$used, ...$matches[1]];
        }

        $used = array_values(array_unique($used));
        $missing = array_values(array_diff($used, array_keys($texts)));

        self::assertSame([], $missing, 'core texts the round scripts use but _texts_core.html.twig does not have');
        self::assertContains('team_no_name', $used);
    }

    public function testPluralTextsCarryTheirMessageAndLocaleAndResultsReuseOfficialResultsTexts(): void
    {
        $texts = $this->render();

        self::assertSame('In the round without a pair', $texts['tray_title_pair'] ?? null);
        self::assertSame(['message' => '1 too many|%count% too many', 'locale' => 'en'], $texts['filter_too_many'] ?? null);
        self::assertSame('%count% of %expected% people', $texts['size_incomplete_team'] ?? null);
        self::assertSame('Did not start', $texts['result_did_not_start'] ?? null);
        self::assertSame('%placed% / %pieces% pcs', $texts['result_pieces_placed_of'] ?? null);
    }

    /**
     * The `pick` round texts (competition toolkit A4) come only with an event that has such a round - every other sheet
     * gets exactly the JSON it always got.
     */
    public function testPickRoundTextsOnlyForAnEventWithAPickRound(): void
    {
        $withPick = $this->render();
        self::assertSame('Puzzles', $withPick['col_puzzles'] ?? null);
        self::assertIsString($withPick['puzzles_cleared'] ?? null);

        $json = self::getContainer()->get(Environment::class)->render('participants_sheet/_texts_round.html.twig', ['state' => ['rounds' => [['puzzleFormat' => null, 'divisions' => [['id' => 'd1', 'name' => 'Regular', 'shortName' => null]], 'registersWholeTeams' => true]]]]);
        $texts = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);
        self::assertArrayNotHasKey('col_puzzles', $texts);
        self::assertArrayNotHasKey('puzzles_cleared', $texts);
        self::assertArrayNotHasKey('puzzles_popover_title', $texts);
        self::assertSame('Per-puzzle record', $withPick['puzzles_popover_title'] ?? null);
        self::assertSame('Finished', $withPick['puzzles_popover_done'] ?? null);
        self::assertSame(array_keys($texts), array_values(array_diff(array_keys($withPick), ['col_puzzles', 'puzzles_cleared', 'puzzles_planned', 'puzzles_popover_title', 'puzzles_popover_none', 'puzzles_popover_done', 'puzzles_popover_own_time', 'puzzles_popover_edit_on_desk'])));
    }

    /**
     * The Division texts (shared-puzzles-and-divisions.md §3.4) come only with an event that has a round using divisions
     * - every other sheet gets exactly the JSON it always got (a round without the key, as the state serialises it).
     */
    public function testDivisionTextsOnlyForAnEventWithDivisions(): void
    {
        $withDivisions = $this->render();
        self::assertSame('Division', $withDivisions['col_division'] ?? null);

        $json = self::getContainer()->get(Environment::class)->render('participants_sheet/_texts_round.html.twig', ['state' => ['rounds' => [['puzzleFormat' => ['mode' => 'pick'], 'registersWholeTeams' => true]]]]);
        $texts = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);
        $divisionKeys = array_values(array_filter(array_keys($withDivisions), static fn (string $key): bool => $key === 'col_division' || str_starts_with($key, 'division_')));
        self::assertCount(10, $divisionKeys);
        self::assertSame(array_keys($texts), array_values(array_diff(array_keys($withDivisions), $divisionKeys)));
    }

    /**
     * The texts of whole pairs and teams (registration.md) come only with a round one person registers them for - every other
     * sheet gets exactly the JSON it always got.
     */
    public function testWholeTeamTextsOnlyForAnEventWithWholeTeams(): void
    {
        $withTeams = $this->render();
        self::assertSame('Looks after it', $withTeams['whole_col'] ?? null);

        $json = self::getContainer()->get(Environment::class)->render('participants_sheet/_texts_round.html.twig', ['state' => ['rounds' => [['puzzleFormat' => ['mode' => 'pick'], 'divisions' => [['id' => 'd1', 'name' => 'Regular', 'shortName' => null]], 'registersWholeTeams' => false]]]]);
        $texts = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);
        self::assertSame(array_keys($texts), array_values(array_filter(array_keys($withTeams), static fn (string $key): bool => str_starts_with($key, 'whole_') === false)));
    }

    /**
     * @return array<string, mixed>
     */
    private function render(string $template = 'participants_sheet/_texts_round.html.twig'): array
    {
        $container = self::bootKernel()->getContainer();
        $request = Request::create('/en/participants-sheet/x?tab=people');
        $request->setLocale('en');
        $container->get('request_stack')->push($request);
        $container->get('router')->getContext()->setParameter('_locale', 'en');

        // An event with a `pick` round (competition toolkit A4), a round with divisions and one for whole teams - their texts too
        $json = self::getContainer()->get(Environment::class)->render($template, ['state' => ['rounds' => [['puzzleFormat' => ['mode' => 'pick'], 'divisions' => [['id' => 'd1', 'name' => 'Regular', 'shortName' => null]], 'registersWholeTeams' => true]]]]);
        $texts = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);

        /** @var array<string, mixed> $texts */
        return $texts;
    }
}
