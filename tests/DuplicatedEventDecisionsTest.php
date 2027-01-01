<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use BackedEnum;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use ReflectionClass;
use SpeedPuzzling\Web\Message\DuplicateCompetition;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Duplicate" (docs/features/competitions-management/README.md "Duplicating an event"): everything a host set is copied, or
 * the page before duplicating names it as not copied. So every table with a foreign key to an event, a round or anything of
 * an event that is copied (a division, a display, a slide, a round's online timing…), and every column of a copied table, is
 * decided here; a new one fails until somebody has decided.
 *
 * A setting added? Copy it in DuplicateCompetitionHandler and list it under SAME with a value in VALUES that is not the
 * entity's default - the second test then proves that it arrives. Not copied? Say it on the page (`event_duplicate.*`) and
 * list that text here. What the copy has of its own but made from the source's (the rounds of a standing, a step or a display,
 * pictures, the page's content) is proved in DuplicateCompetitionHandlerTest.
 */
final class DuplicatedEventDecisionsTest extends KernelTestCase
{
    // The copy's own: ids, links, the moment it was made, whatever moves with the date or is mapped onto the copied rounds
    private const string ITS_OWN = 'its own';
    // What happened at the event or who came - nobody set it up, the page says "the people … and the results"
    private const string HAPPENED = 'happened at the event';

    private const string PEOPLE = 'event_duplicate.again_people';
    private const string REST = 'event_duplicate.again_rest';
    private const string ONLINE = 'event_duplicate.online.again';
    private const string LOUNGE = 'event_duplicate.online.lounge_again';
    private const string COLLECTION = 'event_duplicate.again_collection';
    private const string LEAGUE = 'event_duplicate.again_league';
    // A ranking over time belongs to a series or an organisation, never to one event: the copy is a new event there, and its
    // rounds count like those of any other new event
    private const string CHOSEN_IN_THE_RANKING = 'chosen in the ranking, round by round';

    /** The tables whose rows are copied, their columns decided below (online_round: DuplicatedOnlineRoundTest) */
    private const array COPIED_TABLES = [
        'competition', 'competition_round', 'competition_standing', 'competition_division', 'competition_round_division',
        'competition_advancement_step', 'competition_display', 'competition_page_section', 'online_slide', 'online_stage_settings',
        'online_lounge', 'competition_registration_question', 'competition_registration_question_round',
    ];

    private const array COPIED_ELSEWHERE = [
        'competition_maintainer' => 'the team, copyTeam()',
        'online_round' => 'DuplicatedOnlineRoundTest decides its columns',
    ];

    /** Set by the hosts and not copied: the text on the page that says so - or what happened there */
    private const array NOT_COPIED_TABLES = [
        'competition_round_puzzle' => self::PEOPLE,
        'competition_referee' => self::REST,
        'event_photo' => self::REST,
        'table_row' => self::REST,
        'event_collection' => self::COLLECTION,
        'online_advance_permission' => self::ONLINE,
        'online_broadcast_seat' => self::ONLINE,
        'online_giveaway' => self::ONLINE,
        'online_message' => self::ONLINE,
        'league_week_round' => self::LEAGUE,
        // Planned for a night of the league; the divisions are matched again when the copy's rounds are put into it
        // (AddRoundsToLeagueHandler)
        'league_planned_puzzle' => self::LEAGUE,
        'league_division_event_division' => self::LEAGUE,
        'league_ranking_left_out_round' => self::CHOSEN_IN_THE_RANKING,

        'competition_display_control' => self::HAPPENED,
        'competition_participant' => self::HAPPENED,
        'competition_participant_round' => self::HAPPENED,
        // What people answered at that event
        'competition_registration_answer' => self::HAPPENED,
        'competition_registration_name_declined' => self::HAPPENED,
        // That they changed an answer, and which organiser looked at it when: about the people of that event
        'competition_registration_change' => self::HAPPENED,
        'competition_registration_look' => self::HAPPENED,
        'competition_round_registration' => self::HAPPENED,
        'competition_round_spotlight' => self::HAPPENED,
        'competition_team' => self::HAPPENED,
        'competition_team_registration' => self::HAPPENED,
        'competition_time_proposal' => self::HAPPENED,
        // What each of its people was last told of its time, place and their table
        'event_as_told' => self::HAPPENED,
        'event_hidden_result' => self::HAPPENED,
        'event_results_sheet_tab' => self::HAPPENED,
        'event_url_redirect' => self::HAPPENED,
        'feed_event' => self::HAPPENED,
        'followed_competition' => self::HAPPENED,
        'guest_registration' => self::HAPPENED,
        'hidden_result' => self::HAPPENED,
        // Points made from the published results
        'league_ranking_point' => self::HAPPENED,
        'live_video_ban' => self::HAPPENED,
        'live_video_host' => self::HAPPENED,
        'live_video_room' => self::HAPPENED,
        'live_video_voice' => self::HAPPENED,
        'notification' => self::HAPPENED,
        'official_result_notice' => self::HAPPENED,
        'online_advance_request' => self::HAPPENED,
        'online_check_in_request' => self::HAPPENED,
        'online_lounge_camera' => self::HAPPENED,
        'online_moderation_action' => self::HAPPENED,
        'online_profile_result' => self::HAPPENED,
        'online_raised_hand' => self::HAPPENED,
        'online_stage' => self::HAPPENED,
        'online_table' => self::HAPPENED,
        'participant_link_request' => self::HAPPENED,
        'participant_sheet_change_receipt' => self::HAPPENED,
        'partner_listing' => self::HAPPENED,
        'puzzle_solving_time' => self::HAPPENED,
        // What the phones of its people were last told
        'round_card' => self::HAPPENED,
        'round_result_change_receipt' => self::HAPPENED,
        'round_unofficial_result' => self::HAPPENED,
        'sell_swap_list_item_event' => self::HAPPENED,
        'studio_invite' => self::HAPPENED,
        'waiting_event_link' => self::HAPPENED,
    ];

    /** The same in the copy */
    private const array SAME = [
        'competition' => [
            'name', 'shortcut', 'logo', 'description', 'link', 'registration_link', 'location', 'location_country_code', 'is_online',
            'series_id', 'organization_id', 'eligibility', 'event_types', 'registration_managed', 'capacity', 'registration_timezone',
            'registration_by_round', 'registration_division_question', 'registration_without_account', 'registration_privacy_text',
            'registration_privacy_tick', 'registration_phone_question', 'registration_has_own_questions', 'entry_fee_text',
            'payment_instructions', 'competitor_pages', 'competitor_pages_live_results', 'time_proposals', 'qr_tag_mode',
            'participant_claims', 'participant_names', 'participant_name_order', 'online_door',
            'online_lounge_opens',
        ],
        'competition_round' => [
            'name', 'minutes_limit', 'badge_background_color', 'badge_text_color', 'category', 'slug', 'timezone', 'table_numbers_off',
            'reveal_delay_minutes', 'team_size', 'start_time_known', 'stopwatch_reveal_delay_minutes', 'day_known', 'table_labels',
            'unboxed', 'registration_capacity', 'registration_left_out', 'registers_whole_teams', 'generated_name',
        ],
        'competition_standing' => [
            'category', 'name', 'slug', 'position', 'mode', 'unfinished_penalty_seconds_per_piece', 'order_rule', 'missing_rule',
            'penalise_finished_missing', 'numbered_across_stages', 'count_best', 'drop_timing',
        ],
        'competition_division' => ['name', 'short_name', 'position'],
        'competition_round_division' => [],
        'competition_advancement_step' => ['name', 'distribution', 'qualify_count', 'qualify_scope', 'best_of_each_country', 'position'],
        'competition_display' => ['kind', 'name', 'locale', 'follow_mode', 'uses_live_results', 'uses_results'],
        'competition_page_section' => ['type', 'position', 'title', 'visible'],
        'online_slide' => ['position', 'not_before_start', 'bytes', 'width', 'height'],
        'online_stage_settings' => ['spectators_allowed', 'broadcast_enabled', 'stage_screen_share'],
        'online_lounge' => ['chat', 'hands_forced'],
        'competition_registration_question' => [
            'kind', 'preset', 'label', 'help', 'is_required', 'may_stay_open', 'position', 'options', 'max_people', 'max_number', 'asks_team_name', 'asks_people',
            'only_chosen_rounds',
        ],
        'competition_registration_question_round' => [],
    ];

    /** Every other column of a copied table: the copy's own, what happened, or the text that says it is not copied */
    private const array OTHERWISE = [
        'competition' => [
            'id' => self::ITS_OWN, 'slug' => self::ITS_OWN, 'date_from' => self::ITS_OWN, 'date_to' => self::ITS_OWN,
            'registration_opens_at' => self::ITS_OWN, 'registration_closes_at' => self::ITS_OWN, 'created_at' => self::ITS_OWN,
            'added_by_player_id' => self::ITS_OWN, 'is_draft' => self::ITS_OWN,
            'registration_answers_until' => self::ITS_OWN,
            'submitted_at' => self::HAPPENED, 'approved_at' => self::HAPPENED, 'approved_by_player_id' => self::HAPPENED,
            'rejected_at' => self::HAPPENED, 'rejected_by_player_id' => self::HAPPENED, 'rejection_reason' => self::HAPPENED,
            'results_link' => self::REST,
            // It carries the event's own puzzles
            'tag_id' => self::PEOPLE,
            'online_join_token' => self::ONLINE, 'online_join_token_created_at' => self::ONLINE,
        ],
        'competition_round' => [
            'id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'starts_at' => self::ITS_OWN,
            'puzzle_format' => 'event_duplicate.formats.notice', 'puzzles_to_solve' => 'event_duplicate.formats.notice',
            'results_link' => self::REST,
            'minutes_limit_filled_by_id' => self::HAPPENED, 'minutes_limit_filled_at' => self::HAPPENED,
            'stopwatch_started_at' => self::HAPPENED, 'stopwatch_first_started_at' => self::HAPPENED,
            'stopwatch_status' => self::HAPPENED, 'stopwatch_stopped_at' => self::HAPPENED,
            'results_published_at' => self::HAPPENED, 'results_first_published_at' => self::HAPPENED,
        ],
        'competition_standing' => [
            'id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'round_ids' => self::ITS_OWN, 'division_id' => self::ITS_OWN,
            'created_at' => self::ITS_OWN, 'published_at' => self::HAPPENED,
        ],
        'competition_division' => ['id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'created_at' => self::ITS_OWN],
        'competition_round_division' => ['id' => self::ITS_OWN, 'round_id' => self::ITS_OWN, 'division_id' => self::ITS_OWN],
        'competition_advancement_step' => [
            'id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'source_round_ids' => self::ITS_OWN,
            'target_round_ids' => self::ITS_OWN, 'target_by_source' => self::ITS_OWN, 'created_at' => self::ITS_OWN,
        ],
        // The design with its pictures in the copy's own folder
        'competition_display' => [
            'id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'token' => self::ITS_OWN, 'design' => self::ITS_OWN,
            'design_version' => self::ITS_OWN, 'created_at' => self::ITS_OWN, 'created_by_id' => self::ITS_OWN,
            'updated_at' => self::ITS_OWN, 'pinned_round_id' => self::ITS_OWN, 'follow_round_ids' => self::ITS_OWN,
        ],
        'competition_page_section' => [
            'id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'series_id' => self::ITS_OWN, 'content' => self::ITS_OWN,
            'created_at' => self::ITS_OWN, 'updated_at' => self::ITS_OWN,
        ],
        'online_slide' => [
            'id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'path' => self::ITS_OWN, 'added_at' => self::ITS_OWN,
            'added_by_id' => self::ITS_OWN,
        ],
        'online_stage_settings' => [
            'id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'broadcast_enabled_at' => self::ITS_OWN,
            'changed_at' => self::ITS_OWN, 'changed_by_id' => self::ITS_OWN,
            'program_token_hash' => self::ONLINE, 'program_token_created_at' => self::ONLINE,
            'youtube_url' => self::ONLINE, 'youtube_embeddable' => self::ONLINE,
        ],
        // Closed before the event = closed in the copy, closed later = the page says that it opens again; "Keep it open" is
        // about the one evening (DuplicatedOnlineRoundTest)
        'online_lounge' => [
            'id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'scope' => self::ITS_OWN,
            'closed_at' => self::LOUNGE, 'kept_open' => self::HAPPENED,
        ],
        // One put aside is not copied, as an option put aside
        'competition_registration_question' => [
            'id' => self::ITS_OWN, 'competition_id' => self::ITS_OWN, 'created_at' => self::ITS_OWN, 'put_aside_at' => self::HAPPENED,
        ],
        'competition_registration_question_round' => ['id' => self::ITS_OWN, 'question_id' => self::ITS_OWN, 'round_id' => self::ITS_OWN],
    ];

    /** A value away from its default for every column of SAME, so a forgotten one shows */
    private const array VALUES = [
        'competition' => [
            'name' => 'The first cup', 'shortcut' => 'TFC', 'logo' => 'first.png', 'description' => 'What we do', 'link' => 'https://first.example',
            'registration_link' => 'https://first.example/in', 'location' => 'Our hall', 'location_country_code' => 'fj', 'is_online' => true,
            'organization_id' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'eligibility' => '18+', 'event_types' => '["marathon"]',
            'registration_managed' => true, 'capacity' => 42, 'registration_timezone' => 'Pacific/Fiji', 'registration_by_round' => true,
            'registration_division_question' => 'required', 'registration_without_account' => true, 'registration_privacy_text' => 'We keep a list',
            'registration_privacy_tick' => true, 'registration_phone_question' => 'required', 'registration_has_own_questions' => true, 'entry_fee_text' => '20 FJD',
            'payment_instructions' => 'At the door', 'competitor_pages' => true, 'competitor_pages_live_results' => true,
            'time_proposals' => true, 'qr_tag_mode' => 'table', 'participant_claims' => 'approval', 'participant_names' => 'always',
            'participant_name_order' => 'last_first',
            'online_door' => '{"who": "list", "passcode": "everyone", "qr": false, "remember_days": 0, "account": true, "signed_in": "wait"}',
            'online_lounge_opens' => 'nobody',
        ],
        'competition_round' => [
            'name' => 'Teams', 'minutes_limit' => 77, 'badge_background_color' => '#112233', 'badge_text_color' => '#445566', 'category' => 'team',
            'slug' => 'teams-one', 'timezone' => 'Pacific/Fiji', 'table_numbers_off' => true, 'reveal_delay_minutes' => 7, 'team_size' => 5,
            'start_time_known' => false, 'stopwatch_reveal_delay_minutes' => 3, 'day_known' => false, 'table_labels' => '["A1", "A2"]',
            'unboxed' => true, 'registration_capacity' => 12, 'registration_left_out' => true, 'registers_whole_teams' => true,
            'generated_name' => '{"kind": "category", "category": "team", "numbers": [2]}',
        ],
        'competition_standing' => [
            'category' => 'team', 'name' => 'Overall', 'slug' => 'overall', 'position' => 3, 'mode' => 'stages',
            'unfinished_penalty_seconds_per_piece' => 9, 'order_rule' => 'total_only', 'missing_rule' => 'as_zero_pieces',
            'penalise_finished_missing' => true, 'numbered_across_stages' => true, 'count_best' => 2, 'drop_timing' => 'every_week',
        ],
        'competition_division' => ['name' => 'Juniors', 'short_name' => 'JUN', 'position' => 4],
        'online_stage_settings' => ['spectators_allowed' => true, 'broadcast_enabled' => true, 'stage_screen_share' => true],
        'online_lounge' => ['chat' => 'slow', 'hands_forced' => true],
        'competition_advancement_step' => [
            'name' => 'To the final', 'distribution' => 'balanced', 'qualify_count' => 6, 'qualify_scope' => 'overall',
            'best_of_each_country' => 2, 'position' => 5,
        ],
        'competition_display' => [
            'kind' => 'overlay', 'name' => 'By the door', 'locale' => 'ja', 'follow_mode' => 'pinned', 'uses_live_results' => true,
            'uses_results' => true,
        ],
        'competition_page_section' => ['type' => 'rich_text', 'position' => 7, 'title' => 'How to get here', 'visible' => false],
        'competition_registration_question' => [
            'kind' => 'one_of_list', 'preset' => 'shirt_size', 'label' => 'Your shirt', 'help' => 'They run small', 'is_required' => true, 'may_stay_open' => false,
            'position' => 4, 'options' => '[{"id": "a", "aside": false, "label": "Small"}, {"id": "b", "aside": false, "label": "Large"}]',
            'max_people' => 3, 'max_number' => 7, 'asks_team_name' => true, 'asks_people' => true, 'only_chosen_rounds' => true,
        ],
        'online_slide' => ['position' => 0, 'not_before_start' => true, 'bytes' => 123, 'width' => 640, 'height' => 360],
    ];

    /** SAME columns proved somewhere else: an edition has no organisation of its own, so one source cannot have both */
    private const array PROVED_ELSEWHERE = ['competition.series_id' => 'DuplicateCompetitionHandlerTest'];
    // Slides are numbered from 0 again (a slide whose picture is gone stays behind) - DuplicatedOnlineRoundTest has a second
    private const array MAY_BE_ZERO = ['online_slide.position'];

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEverythingThatHangsOnAnEventIsCopiedOrNamed(): void
    {
        $copied = [...self::COPIED_TABLES, ...array_keys(self::COPIED_ELSEWHERE)];
        /** @var list<string> $tables */
        $tables = $this->database->fetchFirstColumn(
            "SELECT DISTINCT constraints.table_name
             FROM information_schema.table_constraints constraints
             JOIN information_schema.constraint_column_usage target ON target.constraint_name = constraints.constraint_name AND target.constraint_schema = constraints.constraint_schema
             WHERE constraints.constraint_type = 'FOREIGN KEY' AND target.table_name IN (:copied) AND constraints.table_name <> 'competition'",
            ['copied' => $copied],
            ['copied' => ArrayParameterType::STRING],
        );
        $decided = [...array_diff($copied, ['competition']), ...array_keys(self::NOT_COPIED_TABLES)];
        sort($tables);
        sort($decided);

        self::assertSame($tables, $decided, 'Does a duplicated event take this table along? If not, does the page before duplicating say so?');

        foreach (self::COPIED_TABLES as $table) {
            /** @var list<string> $columns */
            $columns = $this->database->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :table", ['table' => $table]);
            $decided = [...self::SAME[$table], ...array_keys(self::OTHERWISE[$table])];
            sort($columns);
            sort($decided);

            self::assertSame($columns, $decided, sprintf('Does a duplicated event take this column of %s along? If not, does the page say so?', $table));
        }

        // What is not copied is really said on the page
        $page = (string) file_get_contents(__DIR__ . '/../templates/duplicate_competition.html.twig');
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $texts = array_unique(array_diff([...array_values(self::NOT_COPIED_TABLES), ...array_merge(...array_map(array_values(...), array_values(self::OTHERWISE)))], [self::ITS_OWN, self::HAPPENED, self::CHOSEN_IN_THE_RANKING]));

        foreach ($texts as $text) {
            self::assertStringContainsString("'" . $text . "'|trans", $page);
            self::assertNotSame($text, $translator->trans($text, locale: 'en'));
        }
    }

    public function testEverySettingSaidToBeTheSameArrives(): void
    {
        foreach (self::SAME as $table => $columns) {
            foreach ($columns as $column) {
                self::assertTrue(
                    isset(self::VALUES[$table][$column]) || isset(self::PROVED_ELSEWHERE[$table . '.' . $column]),
                    sprintf('Give %s.%s a value in VALUES', $table, $column),
                );
            }
        }

        $day = $this->database->fetchOne("SELECT to_char(starts_at AT TIME ZONE 'UTC' AT TIME ZONE 'Pacific/Fiji', 'YYYY-MM-DD') FROM competition_round WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::assertIsString($day);
        $this->database->update('competition', self::VALUES['competition'], ['id' => self::COMPETITION], self::types(self::VALUES['competition']));
        $this->database->update('competition_round', self::VALUES['competition_round'], ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO], self::types(self::VALUES['competition_round']));
        $this->insert('competition_division', ['created_at' => '2026-10-01 10:00:00']);
        $this->insert('competition_standing', ['round_ids' => '[]', 'created_at' => '2026-10-01 10:00:00']);
        $this->insert('online_stage_settings', ['changed_at' => '2026-10-01 10:00:00']);
        $this->insert('online_lounge', ['scope' => 'hall:' . self::COMPETITION . ':' . $day]);
        $rounds = json_encode([OnlineRoundsFixture::ROUND_ONLINE_SOLO], JSON_THROW_ON_ERROR);
        $this->insert('competition_advancement_step', ['source_round_ids' => $rounds, 'target_round_ids' => $rounds, 'created_at' => '2026-10-01 10:00:00']);
        $this->insert('competition_display', ['token' => 'a-display-of-the-first', 'design' => '{}', 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00', 'pinned_round_id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $this->insert('competition_page_section', ['content' => '{"text": "By bus"}', 'created_at' => '2026-10-01 10:00:00']);
        $this->insert('competition_registration_question', ['created_at' => '2026-10-01 10:00:00']);
        $picture = 'private/online-slides/' . self::COMPETITION . '/decided.jpg';
        self::getContainer()->get(Filesystem::class)->write($picture, 'jpeg');
        $this->insert('online_slide', ['path' => $picture, 'added_at' => '2026-10-01 10:00:00']);

        $copyId = $this->duplicate();

        foreach (self::VALUES as $table => $values) {
            $owner = $table === 'competition' ? 'id' : 'competition_id';
            $source = $this->database->fetchAssociative(sprintf('SELECT * FROM %s WHERE %s = :id', $table, $owner), ['id' => self::COMPETITION]);
            $copy = $this->database->fetchAssociative(sprintf('SELECT * FROM %s WHERE %s = :id', $table, $owner), ['id' => $copyId]);
            self::assertIsArray($source);
            self::assertIsArray($copy, $table);
            $defaults = $this->defaults($table);

            foreach (array_keys($values) as $column) {
                self::assertNotNull($source[$column], $table . '.' . $column);

                if (!in_array($table . '.' . $column, self::MAY_BE_ZERO, true)) {
                    self::assertNotContains(self::comparable($source[$column]), $defaults[$column] ?? [], sprintf('%s.%s has its default: a forgotten copy would not show', $table, $column));
                }

                self::assertSame($source[$column], $copy[$column], $table . '.' . $column);
            }
        }
    }

    private function duplicate(): string
    {
        $this->database->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $copyId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DuplicateCompetition(
            newCompetitionId: $copyId,
            sourceCompetitionId: self::COMPETITION,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            dateFrom: new DateTimeImmutable('2031-06-05'),
        ));

        return $copyId->toString();
    }

    /**
     * @param array<string, string> $more
     */
    private function insert(string $table, array $more): void
    {
        $row = [...self::VALUES[$table], ...$more, 'id' => Uuid::uuid7()->toString(), 'competition_id' => self::COMPETITION];
        $this->database->insert($table, $row, self::types($row));
    }

    /**
     * @param array<string, scalar> $values
     * @return array<string, string>
     */
    private static function types(array $values): array
    {
        return array_map(static fn (mixed $value): string => is_bool($value) ? 'boolean' : (is_int($value) ? 'integer' : 'string'), $values);
    }

    /**
     * What each column has when nobody sets it: in the database and in a new entity
     *
     * @return array<string, list<string>>
     */
    private function defaults(string $table): array
    {
        /** @var array<string, null|string> $ofDatabase */
        $ofDatabase = $this->database->fetchAllKeyValue("SELECT column_name, column_default FROM information_schema.columns WHERE table_schema = 'public' AND table_name = :table", ['table' => $table]);
        $defaults = array_map(static fn (string $default): array => [trim(explode('::', $default)[0], "'")], array_filter($ofDatabase, is_string(...)));

        $entity = array_find(
            self::getContainer()->get(EntityManagerInterface::class)->getMetadataFactory()->getAllMetadata(),
            static fn (ClassMetadata $metadata): bool => $metadata->getTableName() === $table,
        );
        self::assertNotNull($entity);

        foreach (new ReflectionClass($entity->getName())->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($entity->hasField($parameter->getName()) && $parameter->isDefaultValueAvailable()) {
                $defaults[$entity->getColumnName($parameter->getName())][] = self::comparable($parameter->getDefaultValue());
            }
        }

        foreach ($entity->getReflectionClass()->getProperties() as $property) {
            if ($entity->hasField($property->getName()) && $property->hasDefaultValue()) {
                $defaults[$entity->getColumnName($property->getName())][] = self::comparable($property->getDefaultValue());
            }
        }

        return $defaults;
    }

    private static function comparable(mixed $value): string
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            is_string($value) => $value,
            default => json_encode($value, JSON_THROW_ON_ERROR),
        };
    }
}
