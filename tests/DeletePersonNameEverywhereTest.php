<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventResultsSheet;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\ImportRankingPoints;
use SpeedPuzzling\Web\Tests\Controller\InternalApi\InternalApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture as Cup;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\RankingData;
use SpeedPuzzling\Web\Tests\Services\Leagues\Ranking\WithRankingData;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Delete name…" (docs/features/competitions-management/hidden-names.md "Deleting a name"): a made-up person is written
 * into every place that keeps a name, an admin deletes the name, and then EVERY text and JSON column of the database is
 * read for it. **A new column that keeps the name of somebody at an event goes into GetPlacesOfName / StoredNames and is
 * seeded here** - testEveryColumnWithANameIsDecidedAbout() fails until it is decided.
 */
final class DeletePersonNameEverywhereTest extends WebTestCase
{
    use InternalApiRequests;
    use ResultsImportScenario;
    use WithRankingData;

    private const string NAME = 'Zelda Quixotine';
    private const string API = '/en/participants-sheet-api/' . Cup::COMPETITION_RESULTS_CUP;

    /** Columns whose name says "name" and that the deletion never touches: names of things, of accounts, of a player's own notes */
    private const array NOT_DELETED = [
        // Things
        'artist.name', 'artist.name_key', 'artist.other_name_keys', 'artist_claim.proposed_name', 'collection.name', 'competition.name', 'competition.participant_name_order',
        'competition.participant_names', 'competition_advancement_step.name', 'competition_display.name', 'competition_division.name',
        'competition_division.short_name', 'competition_round.name', 'competition_series.name', 'competition_standing.name', 'conversation.box_name',
        'data_import.file_name', 'email_audit_log.transport_name', 'import_layout.name', 'league.name', 'league_division.name',
        'league_division.short_name', 'league_group.name', 'league_ranking_import.file_name', 'league_ranking_point.event_name', 'league_week.name',
        'listing_request_item.box_name', 'listing_request_offer.box_name', 'manufacturer.name', 'messenger_messages.queue_name', 'oauth2_client.name',
        'oauth2_client_request.client_name', 'online_table.name', 'organization.name', 'organization.short_name', 'personal_access_token.name',
        'player_custom_field.name', 'puzzle.name', 'puzzle.name_language', 'puzzle.search_names', 'puzzle.search_names_apostrophes',
        'puzzle.search_names_loose', 'puzzle_box.name', 'puzzle_box.name_key', 'puzzle_box.name_language', 'puzzle_box_change_request.box_name',
        'puzzle_box_change_request.proposed_name', 'puzzle_box_change_request.proposed_name_language', 'puzzle_change_request.created_manufacturer_name',
        'puzzle_change_request.original_name', 'puzzle_change_request.original_name_language', 'puzzle_change_request.proposed_name',
        'puzzle_change_request.proposed_name_language', 'puzzle_merge_request.source_puzzle_name', 'puzzle_moderation_decision.puzzle_name',
        'photo_stash_entry.name', 'sell_swap_list_item.box_name', 'sold_swapped_item.box_name', 'stopwatch.name', 'tag.name', 'unlisted_puzzle.name',
        'call_measurement_result.phone_name', 'data_import_puzzle.name', 'wjpf_identity.wjpf_name_url', 'live_video_member.name_hash',
        // The names of accounts: their owner changes or deletes them
        'player.name', 'chat_message.sender_name', 'conversation.initiator_name', 'conversation.recipient_name', 'feature_request.author_name',
        'feature_request_comment.author_name', 'participant_link_log.player_name', 'participant_link_request.player_name',
        'puzzle_moderation_decision.decided_by_name', 'result_claim_log.player_name', 'suspicious_time_decision.decided_by_name',
        'transaction_rating.reviewed_player_name', 'transaction_rating.reviewer_name',
        // What a player keeps for themselves
        'data_import_person.name', 'lent_puzzle.current_holder_name', 'lent_puzzle.owner_name', 'lent_puzzle_transfer.from_player_name',
        'lent_puzzle_transfer.owner_name', 'lent_puzzle_transfer.to_player_name', 'sell_swap_list_item.reserved_for_name',
        'sold_swapped_item.buyer_name', 'sold_swapped_item.seller_name',
    ];

    private const array DELETED = [
        'competition_participant.name', 'competition_participant.deleted_name_key', 'competition_registration_named_puzzler.name', 'competition_team.name',
        'competition_team_registration.team_name', 'competition_team_wish.name', 'event_imported_result.name', 'guest_link_request.guest_name', 'guest_registration.name', 'league_entrant.name',
        'league_ranking_person.name', 'league_ranking_person.shown_name', 'league_ranking_point.name', 'league_ranking_point.name_key',
        'league_ranking_shared_name.name_key', 'league_ranking_taken_out.name', 'league_ranking_taken_out.name_key', 'online_advance_request.typed_name',
        'online_check_in_request.instead_of_name', 'online_check_in_request.typed_name', 'participant_link_log.participant_name', 'puzzling_team.name',
        'puzzle_chess_player.guest_name', 'puzzling_team_member.guest_name', 'stopwatch_person.guest_name', 'table_spot.player_name', 'wjpc_participant.name',
    ];

    /** JSON says nothing by the name of its column, so every one of them is here or below: these hold typed names */
    private const array JSON_DELETED = [
        'competition_team_registration.teammates', 'event_results_sheet_tab.problems', 'guest_registration.own_answers', 'guest_registration.teams', 'hidden_result.payload', 'online_check_in_request.teams', 'participant_sheet_change_receipt.changes',
        'participant_sheet_change_receipt.outcomes', 'puzzle_solving_time.team', 'result_auto_removal.snapshot', 'results_import_check.snapshot',
        'round_unofficial_result.names', 'solving_time_graveyard.snapshot',
    ];

    private const array JSON_NOT_DELETED = [
        // Accounts
        'result_duplicate_case.snapshot', 'store_subscription.last_snapshot', 'store_subscription.owner_history', 'wjpf_identity.last_response',
        'player.favorite_players',
        // What a player keeps for themselves
        'collection_item.custom_values', 'data_import.standing_answers', 'data_import_group_answer.also', 'data_import_row.answers', 'data_import_row.cells',
        'data_import_row.made', 'data_import_row.parsed', 'data_import_sheet.value_answers', 'player_custom_field.choices', 'previously_owned_puzzle.custom_values',
        'solving_time_custom_values.custom_values', 'unlisted_result.made', 'unlisted_result.people',
        // The organiser's own words, for a person to rewrite
        'competition_display.design', 'competition_display_control.recent_messages', 'competition_page_section.content', 'online_stage.overlays', 'online_venue.door',
        // Ids, numbers, codes, puzzles and settings
        'admin_two_factor.backup_code_hashes', 'artist.links', 'artist.other_names', 'auth_audit_log.metadata', 'box_text_mismatch.box_values',
        'box_text_mismatch.evidence', 'candidate_player_taste.state', 'community_player_stats.monthly_solves', 'community_scope_stats.monthly_solves',
        'competition.event_types', 'competition.online_door', 'competition_advancement_step.source_round_ids', 'competition_advancement_step.target_by_source',
        'competition_advancement_step.target_round_ids', 'competition_display.follow_round_ids', 'competition_participant_round.result_puzzles',
        'competition_registration_answer.option_ids', 'competition_registration_question.options', 'competition_round.generated_name', 'competition_round.table_labels',
        'competition_series.event_types', 'competition_standing.round_ids', 'competition_team.result_puzzles', 'competition_time_proposal.puzzle_choice',
        'copy_photo.upload_metadata', 'data_import.pairing_counters', 'data_import_batch.partner_results', 'data_import_batch.skipped',
        'data_import_group_answer.answered_row_ids', 'data_import_person.example_row_ids', 'data_import_puzzle.brand_codes', 'data_import_puzzle.candidates',
        'data_import_puzzle.eans', 'data_import_row.open_questions', 'data_import_row.problems', 'data_import_sheet.hints', 'data_import_sheet.mapping',
        'data_import_sheet.options', 'data_import_undo.partner_player_ids', 'duplicate_puzzle_signal.reasons', 'event_as_told.changes', 'event_as_told.known',
        'event_photo.upload_metadata', 'feed_event.facts', 'feed_event.participant_ids', 'feed_settings.dismissed_beaten', 'feed_settings.hidden_player_ids',
        'feed_settings.kinds', 'feed_settings.piece_buckets', 'finished_photo_analysis.result', 'group_prediction_fit.parameters', 'guest_registration.round_ids',
        'hidden_result.member_player_ids', 'image_estimate_evaluation.by_k', 'image_estimate_evaluation.groups', 'image_estimate_evaluation.overall',
        'import_layout.content', 'import_layout.headers', 'league.rules', 'league_ranking_event_pair.brought', 'league_ranking_event_pair.other',
        'league_ranking_taken_out.scopes', 'oauth2_client_request.redirect_uris', 'oauth2_client_request.requested_scopes', 'oauth2_user_consent.scopes',
        'online_advance_event.payload', 'online_check_in_request.came_with', 'online_check_in_request.partners_to_confirm', 'online_entry.flags',
        'online_entry_event.payload', 'online_entry_media.manifest', 'online_entry_media.verdict', 'online_giveaway.excluded_participant_ids',
        'online_giveaway_winner.pool', 'online_media_check.details', 'online_media_check.gaps', 'online_stage.on_air', 'online_stage.screen', 'online_stage.spotlight',
        'organization.social_links', 'partner_listing.co_member_ids', 'partner_listing.custom_strengths', 'partner_listing.languages', 'partner_listing.looking_for',
        'partner_listing.strengths', 'photo_stash_entry.browser_metadata', 'player.estimates_line_up_people', 'player.my_data_columns', 'player.sell_swap_list_settings', 'player_insights_snapshot.data',
        'player_year_recap.payload', 'prediction_model_fit.parameters', 'previously_owned_puzzle.collection_names', 'push_settings.categories',
        'push_settings.lock_screen', 'puzzle.alternative_names', 'puzzle.image_upload_metadata', 'puzzle_box.alternative_names', 'puzzle_box_change_request.original',
        'puzzle_box_change_request.proposed_alternative_names', 'puzzle_box_change_request.puzzles_to_add', 'puzzle_box_change_request.puzzles_to_remove',
        'puzzle_box_change_request.went_in', 'puzzle_box_suggestion.puzzle_ids', 'puzzle_chess_game.record', 'puzzle_change_request.original_alternative_names',
        'puzzle_change_request.original_artists', 'puzzle_change_request.proposed_alternative_names', 'puzzle_change_request.proposed_artists',
        'puzzle_change_request.proposed_image_upload_metadata', 'puzzle_change_request.tags', 'puzzle_difficulty_estimate.picture_factors',
        'puzzle_difficulty_estimate_model.evaluation', 'puzzle_image_analysis.result', 'puzzle_merge_audit.snapshot_after', 'puzzle_merge_audit.snapshot_before',
        'puzzle_merge_request.merged_puzzle_ids', 'puzzle_merge_request.reported_duplicate_puzzle_ids', 'puzzle_merge_request.reported_name_languages',
        'puzzle_moderation_decision.details', 'puzzle_rating_times.best_times', 'puzzle_rating_times.first_attempt_times',
        'puzzle_solving_time.finished_puzzle_photo_upload_metadata', 'result_photo.upload_metadata', 'result_review_contact.case_ids',
        'result_review_contact.removal_ids', 'result_review_contact.suspicious_notice_ids', 'results_import_log.events', 'stopwatch.laps', 'suspicious_time_case.reasons',
        'suspicious_time_case.reasons_shown', 'suspicious_time_decision.reasons_shown', 'suspicious_time_decision.snapshot', 'unlisted_ownership.made',
        'unlisted_puzzle.brand_codes', 'unlisted_puzzle.eans', 'wjpc_participant.rounds', 'year_recap_community.payload',
    ];

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEveryColumnWithANameIsDecidedAbout(): void
    {
        /** @var list<string> $columns */
        $columns = $this->database->fetchFirstColumn(<<<SQL
SELECT table_name || '.' || column_name FROM information_schema.columns
WHERE table_schema = 'public' AND column_name LIKE '%name%' AND data_type IN ('text', 'character varying')
ORDER BY 1
SQL);

        self::assertSame([], array_values(array_diff($columns, self::DELETED, self::NOT_DELETED)), 'Can it hold the name of somebody at an event? Then GetPlacesOfName + StoredNames, and a row in seedEverywhere().');
        self::assertSame([], array_values(array_diff([...self::DELETED, ...self::NOT_DELETED], $columns)), 'These columns are gone.');

        /** @var list<string> $jsonColumns */
        $jsonColumns = $this->database->fetchFirstColumn(<<<SQL
SELECT c.table_name || '.' || c.column_name FROM information_schema.columns c
INNER JOIN information_schema.tables t ON t.table_name = c.table_name AND t.table_schema = c.table_schema AND t.table_type = 'BASE TABLE'
WHERE c.table_schema = 'public' AND c.data_type IN ('json', 'jsonb', 'ARRAY')
ORDER BY 1
SQL);

        self::assertSame([], array_values(array_diff($jsonColumns, self::JSON_DELETED, self::JSON_NOT_DELETED)), 'Can somebody type a name into it? Then GetPlacesOfName or StoredNames, and a row in seedEverywhere(). Else say so in JSON_NOT_DELETED.');
        self::assertSame([], array_values(array_diff([...self::JSON_DELETED, ...self::JSON_NOT_DELETED], $jsonColumns)), 'These JSON columns are gone.');
    }

    public function testTheNameIsGoneFromEveryColumnAndEverythingElseStays(): void
    {
        $this->seedEverywhere();
        $before = $this->columnsWith('quixotine');
        // Every place the test knows about was really written
        self::assertGreaterThanOrEqual(30, count($before), implode(', ', $before));
        self::assertSame([], array_values(array_diff(self::JSON_DELETED, $before)), 'Not seeded');
        $results = $this->database->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time');
        $entries = $this->database->fetchAllAssociative('SELECT id, result_seconds, table_number FROM competition_participant_round ORDER BY id');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $found = $this->places();
        $deleted = $this->delete(array_column($found['places'], 'ref'));

        self::assertSame(200, $deleted);
        self::assertSame([], $this->columnsWith('quixotine'));
        self::assertSame([], $this->columnsWith('zelda'));

        self::assertSame($results, $this->database->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time'));
        self::assertSame($entries, $this->database->fetchAllAssociative('SELECT id, result_seconds, table_number FROM competition_participant_round ORDER BY id'));

        /** @var array<string, null|string> $person */
        $person = $this->database->fetchAssociative('SELECT * FROM competition_participant WHERE id = :id', ['id' => Cup::PARTICIPANT_IVAN]);
        self::assertMatchesRegularExpression('/^Hidden Puzzler [0-9A-F]{4}$/', (string) $person['name']);
        self::assertNotNull($person['name_hidden_at']);
        self::assertNotNull($person['name_deleted_at']);
        self::assertNull($person['country']);
        self::assertNull($person['email']);
        self::assertNull($person['organizer_note']);
        self::assertNull($person['external_id'], 'An id made of the name');

        // A pair keeps the one who was not deleted
        self::assertSame($person['name'] . ' & Ben Steady', $this->database->fetchOne('SELECT name FROM competition_team WHERE id = :id', ['id' => Cup::TEAM_SHARKS]));
        self::assertSame($person['name'], $this->database->fetchOne('SELECT guest_name FROM puzzling_team_member WHERE guest_name IS NOT NULL'));
        // So does a team that waits for its places
        /** @var array{team_name: string, teammates: string} $waiting */
        $waiting = $this->database->fetchAssociative('SELECT team_name, teammates FROM competition_team_registration WHERE round_id = :id', ['id' => Cup::ROUND_PAIRS_FINAL]);
        self::assertSame('Team ' . $person['name'], $waiting['team_name']);
        // Only the name goes: who was picked for the place is still that account
        self::assertEquals([
            ['name' => 'Cara Tied', 'player' => null, 'picked' => false],
            ['name' => $person['name'], 'player' => PlayerFixture::PLAYER_REGULAR, 'picked' => true],
        ], json_decode($waiting['teammates'], true, flags: JSON_THROW_ON_ERROR));
        // And a registration somebody else has not confirmed yet
        self::assertEquals(
            [Cup::ROUND_PAIRS_FINAL => ['text' => 'Team ' . $person['name'], 'options' => [], 'people' => ['Ben Steady', $person['name']]]],
            $this->jsonOf('SELECT teams FROM guest_registration WHERE email = :id', 'cara@example.com'),
        );
        $answers = $this->jsonOf('SELECT own_answers FROM guest_registration WHERE email = :id', 'cara@example.com');
        self::assertIsArray($answers);
        self::assertEquals([['text' => 'Window seat', 'options' => [], 'people' => [$person['name'], 'Ben Steady']]], array_values($answers));
    }

    public function testOnlyTheTickedPlacesAreTouched(): void
    {
        $this->seedEverywhere();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $places = $this->places()['places'];
        self::assertSame('participant:' . Cup::PARTICIPANT_IVAN, $places[0]['ref']);
        self::assertTrue($places[0]['theirs']);

        // Only what is certainly theirs goes when nothing is ticked
        self::assertSame(200, $this->delete([]));
        self::assertStringStartsWith('Hidden Puzzler', $this->nameOf(Cup::PARTICIPANT_IVAN));
        self::assertSame(self::NAME, $this->database->fetchOne('SELECT guest_name FROM puzzling_team_member WHERE guest_name IS NOT NULL'));
        self::assertContains('solving_time_graveyard.snapshot', $this->columnsWith('quixotine'));

        // The rest is still found by what the row keeps of the name, and gets the same words
        $left = $this->places()['places'];
        self::assertContains(self::NAME, array_column($left, 'name'));
        self::assertSame(200, $this->delete(array_column($left, 'ref')));
        self::assertSame([], $this->columnsWith('quixotine'));
        self::assertSame($this->nameOf(Cup::PARTICIPANT_IVAN), $this->database->fetchOne('SELECT guest_name FROM puzzling_team_member WHERE guest_name IS NOT NULL'));
    }

    public function testANameOfOneWordTicksOnlyWhatIsCertainlyTheirs(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);

        foreach (['Zelda' => true, 'Zelda Q.' => true, self::NAME => false] as $name => $isOneWord) {
            $this->database->executeStatement('UPDATE competition_participant SET name = :name WHERE id IN (:ids)', ['name' => $name, 'ids' => [Cup::PARTICIPANT_IVAN, Cup::PARTICIPANT_ANNA]], ['ids' => ArrayParameterType::STRING]);
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $found = $this->places();

            self::assertSame($isOneWord, $found['oneWord'], $name);
            self::assertSame([true, false], array_column($found['places'], 'theirs'), $name);
        }
    }

    /**
     * The internal API deletes by the name alone (docs/features/internal-api.md "A person's name"): the same places, the same result
     */
    public function testTheInternalApiDeletesTheNameEverywhereToo(): void
    {
        $this->seedEverywhere();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $onTheSheet = array_column($this->places()['places'], 'ref');

        // Written in another order, as a formal request may
        $found = $this->findByApi('QUIXOTINE, Zelda');
        self::assertEqualsCanonicalizing($onTheSheet, array_column($found['places'], 'ref'));
        self::assertFalse($found['oneWord']);
        self::assertSame([], $found['deletedBefore']);

        $answer = self::callInternalApi($this->browser, 'POST', '/internal-api/person-names/delete', ['name' => self::NAME, 'places' => array_column($found['places'], 'ref'), 'fingerprint' => $found['fingerprint']]);
        self::assertResponseIsSuccessful();
        self::assertSame([], $answer['left']);
        self::assertSame([], $this->columnsWith('quixotine'));
        self::assertSame([], $this->columnsWith('zelda'));
        self::assertMatchesRegularExpression('/^Hidden Puzzler [0-9A-F]{4}$/', $this->nameOf(Cup::PARTICIPANT_IVAN));

        // The next request for the same person is told that it is done
        $again = $this->findByApi(self::NAME);
        self::assertSame([], $again['places']);
        self::assertContains(Cup::PARTICIPANT_IVAN, array_column($again['deletedBefore'], 'participantId'));
    }

    public function testTheInternalApiDeletesOnlyWhatWasAgreedTo(): void
    {
        $this->seedEverywhere();
        $found = $this->findByApi(self::NAME);
        $partner = array_values(array_filter(array_column($found['places'], 'ref'), static fn (string $ref): bool => str_starts_with($ref, 'partner:')));
        self::assertNotSame([], $partner);
        $delete = fn (array $places, string $fingerprint): array => self::callInternalApi($this->browser, 'POST', '/internal-api/person-names/delete', ['name' => self::NAME, 'places' => $places, 'fingerprint' => $fingerprint]);

        // Another list than the one somebody said yes to, or a place that is not on it: nothing is deleted
        $before = $this->columnsWith('quixotine');
        self::assertSame('changed_meanwhile', $delete($partner, 'older')['code']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('changed_meanwhile', $delete([...$partner, 'participant:' . Uuid::uuid7()->toString()], $found['fingerprint'])['code']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame($before, $this->columnsWith('quixotine'));

        // One place without an event: the participant and everything else keeps the name
        $delete($partner, $found['fingerprint']);
        self::assertResponseIsSuccessful();
        $guestName = $this->database->fetchOne('SELECT guest_name FROM puzzling_team_member WHERE guest_name IS NOT NULL');
        self::assertIsString($guestName);
        self::assertStringStartsWith('Hidden Puzzler', $guestName);
        self::assertSame(self::NAME, $this->nameOf(Cup::PARTICIPANT_IVAN));
    }

    /**
     * The public does not read the name, the organiser does - and the answer says where hiding does not reach
     */
    public function testTheInternalApiHidesTheNameAndTheOrganiserKeepsIt(): void
    {
        $this->seedEverywhere();
        $found = $this->findByApi(self::NAME);
        $canBeHidden = array_values(array_filter($found['places'], static fn (array $place): bool => $place['canBeHidden']));
        self::assertContains('participant:' . Cup::PARTICIPANT_IVAN, array_column($canBeHidden, 'ref'));
        $refs = array_column($canBeHidden, 'ref');
        $hide = fn (array $places): array => self::callInternalApi($this->browser, 'POST', '/internal-api/person-names/hide', ['name' => self::NAME, 'places' => $places]);

        // Nothing of a list that cannot be hidden as a whole
        $hide(array_column($found['places'], 'ref'));
        self::assertResponseStatusCodeSame(400);
        self::assertNull($this->hiddenAt());

        $answer = $hide($refs);
        self::assertResponseIsSuccessful();
        self::assertSame($refs, $answer['hidden']);
        self::assertIsArray($answer['notHidden']);
        $left = array_column($answer['notHidden'], 'kind');
        self::assertNotContains('participant', $left);
        self::assertContains('partner', $left);
        self::assertSame(self::NAME, $this->nameOf(Cup::PARTICIPANT_IVAN));
        $hiddenAt = $this->hiddenAt();
        self::assertNotNull($hiddenAt);

        // Sent again, nothing changes
        $hide($refs);
        self::assertResponseIsSuccessful();
        self::assertSame($hiddenAt, $this->hiddenAt());
    }

    public function testTheInternalApiRefusesAnIncompleteRequest(): void
    {
        foreach (['find' => ['name'], 'hide' => ['name', 'places'], 'delete' => ['name', 'places', 'fingerprint']] as $action => $fields) {
            $answer = self::callInternalApi($this->browser, 'POST', '/internal-api/person-names/' . $action);
            self::assertResponseStatusCodeSame(400);
            self::assertIsArray($answer['errors']);
            self::assertEqualsCanonicalizing($fields, array_keys($answer['errors']), $action);

            self::callInternalApi($this->browser, 'POST', '/internal-api/person-names/' . $action, ['name' => self::NAME], token: null);
            self::assertResponseStatusCodeSame(401);
        }
    }

    public function testAPlayerOfTheSameNameKeepsItInTheKeptCopies(): void
    {
        $this->seedEverywhere();
        $id = static fn (): string => Uuid::uuid7()->toString();
        $namesake = PlayerFixture::PLAYER_WITH_FAVORITES;
        $this->database->executeStatement('UPDATE player SET name = :name WHERE id = :id', ['name' => self::NAME, 'id' => $namesake]);

        $account = ['id' => $namesake, 'name' => self::NAME, 'code' => 'zelda'];
        $duplicate = ['tracker_a' => $account, 'tracker_b' => $account, 'others' => [$account]];
        $this->database->insert('result_duplicate_case', ['id' => $duplicateId = $id(), 'time_a_id' => $id(), 'time_b_id' => $id(), 'status' => 'open', 'tier' => 'certain', 'kind' => 'same_tracker', 'detected_at' => '2026-01-10 10:00:00', 'detected_by' => 'test', 'snapshot' => json_encode($duplicate, JSON_THROW_ON_ERROR), 'player_id' => $namesake]);
        $people = [['player_id' => $namesake, 'player_name' => self::NAME], ['player_id' => null, 'player_name' => self::NAME], ['player_id' => null, 'player_name' => 'Ben Steady']];
        $this->database->insert('solving_time_graveyard', ['id' => $graveId = $id(), 'solving_time_id' => $id(), 'deleted_at' => '2026-01-10 10:00:00', 'deleted_via' => 'user', 'snapshot' => json_encode(['comment' => self::NAME, 'team' => ['team_id' => null, 'puzzlers' => $people]], JSON_THROW_ON_ERROR)]);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $found = $this->places();
        self::assertContains(self::NAME, array_column($found['accounts'], 'name'), 'The admin is told of the account');
        self::assertSame(200, $this->delete(array_column($found['places'], 'ref')));

        self::assertSame(self::NAME, $this->database->fetchOne('SELECT name FROM player WHERE id = :id', ['id' => $namesake]));
        self::assertEquals($duplicate, $this->jsonOf('SELECT snapshot FROM result_duplicate_case WHERE id = :id', $duplicateId));
        $people[1]['player_name'] = $this->nameOf(Cup::PARTICIPANT_IVAN);
        self::assertEquals(['comment' => self::NAME, 'team' => ['team_id' => null, 'puzzlers' => $people]], $this->jsonOf('SELECT snapshot FROM solving_time_graveyard WHERE id = :id', $graveId));
    }

    public function testAnOrganiserCanNeitherAskNorDelete(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $this->browser->request('GET', self::API . '/places-of-name/' . Cup::PARTICIPANT_IVAN, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(403, $this->delete([]));
        self::assertSame('Ivan Last', $this->nameOf(Cup::PARTICIPANT_IVAN));

        // Nor does the sheet offer it
        $this->browser->request('GET', '/en/participants-sheet/' . Cup::COMPETITION_RESULTS_CUP);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('delete-name', (string) $this->browser->getResponse()->getContent());

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $this->browser->request('GET', '/en/participants-sheet/' . Cup::COMPETITION_RESULTS_CUP);
        self::assertStringContainsString('delete-name', (string) $this->browser->getResponse()->getContent());
    }

    public function testNothingWritesADeletedNameAgain(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertSame(200, $this->delete([]));
        $deletedName = $this->nameOf(Cup::PARTICIPANT_IVAN);

        foreach ([['name', $deletedName, 'Ivan Last'], ['country', null, 'cz'], ['email', null, 'ivan@example.com'], ['nameHidden', 'hidden', null]] as [$field, $from, $to]) {
            $answer = $this->change(['op' => 'field', 'participant' => Cup::PARTICIPANT_IVAN, 'field' => $field, 'from' => $from, 'to' => $to]);
            self::assertStringContainsString('name_deleted', $answer, $field);
        }

        // Their place in the event is still the organiser's to manage
        self::assertStringContainsString('"applied"', $this->change(['op' => 'field', 'participant' => Cup::PARTICIPANT_IVAN, 'field' => 'note', 'from' => null, 'to' => 'Paid in cash']));
        self::assertSame($deletedName, $this->nameOf(Cup::PARTICIPANT_IVAN));
        self::assertNotNull($this->database->fetchOne('SELECT name_hidden_at FROM competition_participant WHERE id = :id', ['id' => Cup::PARTICIPANT_IVAN]));
    }

    public function testTheOrganisersSheetsDoNotBringItBack(): void
    {
        $data = $this->rankingData();
        [$source, $csv] = $this->importResults();
        $ranking = $this->rankingOf($data);
        $this->rename();

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertSame(200, $this->delete(array_column($this->places()['places'], 'ref')));
        self::assertSame([], $this->columnsWith('quixotine'));
        $results = $this->database->fetchAllAssociative('SELECT id, seconds_to_solve FROM puzzle_solving_time ORDER BY id');
        $lines = $data->lines($ranking);

        // The same results sheet once more: the same results, nobody new
        self::applyTab(self::getContainer(), $source, '1', 'Night', $csv . "\r\nLate Team,0:50:00,4,,,,,,,,,");
        self::assertSame([], $this->columnsWith('quixotine'));
        self::assertCount(count($results) + 1, $this->database->fetchAllAssociative('SELECT id FROM puzzle_solving_time'));

        // The same ranking list once more
        $importId = $this->database->fetchOne('SELECT id FROM league_ranking_import WHERE league_id = :id', ['id' => $ranking]);
        self::assertIsString($importId);
        $data->bus->dispatch(new ImportRankingPoints($ranking, $importId, true, 'points.csv', self::rankingLines(), true, PlayerFixture::PLAYER_WITH_FAVORITES));
        self::assertSame([], $this->columnsWith('quixotine'));
        self::assertSame($lines, $data->lines($ranking));
    }

    private function seedEverywhere(): void
    {
        $container = self::getContainer();
        $bus = $container->get(MessageBusInterface::class);
        $data = $this->rankingData();
        $id = static fn (): string => Uuid::uuid7()->toString();
        $now = '2026-01-10 10:00:00';
        $cup = Cup::COMPETITION_RESULTS_CUP;
        $this->rename();

        // A change of the sheet with its receipt: the name is in what was asked and in what was answered
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        self::assertStringContainsString('"applied"', $this->change(['op' => 'field', 'participant' => Cup::PARTICIPANT_IVAN, 'field' => 'name', 'from' => self::NAME, 'to' => 'Quixotine, Zelda']));
        $this->change(['op' => 'field', 'participant' => Cup::PARTICIPANT_IVAN, 'field' => 'name', 'from' => 'Somebody', 'to' => 'Zelda']);
        self::assertStringContainsString('"applied"', $this->change(['op' => 'field', 'participant' => Cup::PARTICIPANT_IVAN, 'field' => 'name', 'from' => 'Quixotine, Zelda', 'to' => self::NAME]));
        self::assertStringContainsString('"applied"', $this->change(['op' => 'field', 'participant' => Cup::PARTICIPANT_IVAN, 'field' => 'note', 'from' => null, 'to' => 'Quixotine asked for a chair']));
        self::assertStringContainsString('"applied"', $this->change(['op' => 'field', 'participant' => Cup::PARTICIPANT_IVAN, 'field' => 'externalId', 'from' => $this->externalIdOf(Cup::PARTICIPANT_IVAN), 'to' => 'zelda-quixotine-cz']));
        $this->database->executeStatement("UPDATE competition_participant SET email = 'zelda@example.com', country = 'cz' WHERE id = :id", ['id' => Cup::PARTICIPANT_IVAN]);

        $this->database->executeStatement('UPDATE competition_team SET name = :name WHERE id = :id', ['name' => self::NAME . ' & Ben Steady', 'id' => Cup::TEAM_SHARKS]);
        $this->database->insert('participant_link_log', ['id' => $id(), 'competition_id' => $cup, 'participant_id' => Cup::PARTICIPANT_IVAN, 'participant_name' => self::NAME, 'player_name' => 'John Doe', 'action' => 'linked', 'at' => $now]);
        $this->database->insert('guest_registration', ['id' => $id(), 'name' => self::NAME, 'email' => 'zelda@example.com', 'locale' => 'en', 'round_ids' => '[]', 'requested_at' => $now, 'competition_id' => $cup]);
        $this->database->insert('guest_registration', ['id' => $id(), 'name' => 'Cara Tied', 'email' => 'cara@example.com', 'locale' => 'en', 'round_ids' => '[]', 'requested_at' => $now, 'competition_id' => $cup, 'teams' => json_encode([Cup::ROUND_PAIRS_FINAL => ['text' => 'Team ' . self::NAME, 'options' => [], 'people' => ['Ben Steady', self::NAME]]], JSON_THROW_ON_ERROR), 'own_answers' => json_encode([$id() => ['text' => 'Window seat', 'options' => [], 'people' => [self::NAME, 'Ben Steady']]], JSON_THROW_ON_ERROR)]);
        $this->database->insert('competition_team_wish', ['id' => $id(), 'name' => self::NAME, 'asked_at' => $now, 'team_id' => Cup::TEAM_SHARKS, 'asked_by_id' => Cup::PARTICIPANT_ANNA]);
        $this->database->insert('competition_team_registration', ['id' => $id(), 'team_name' => 'Team ' . self::NAME, 'teammates' => json_encode([['name' => 'Cara Tied', 'player' => null, 'picked' => false], ['name' => self::NAME, 'player' => PlayerFixture::PLAYER_REGULAR, 'picked' => true]], JSON_THROW_ON_ERROR), 'places' => 3, 'registered_at' => $now, 'round_id' => Cup::ROUND_PAIRS_FINAL, 'captain_id' => Cup::PARTICIPANT_ANNA]);
        $this->database->insert('round_unofficial_result', ['id' => $id(), 'names' => json_encode([self::NAME, 'Ben Steady'], JSON_THROW_ON_ERROR), 'source' => 'host', 'status' => 'waiting', 'on_the_list' => 'false', 'created_at' => $now, 'updated_at' => $now, 'competition_id' => $cup, 'round_id' => Cup::ROUND_GROUP_A]);
        $this->database->insert('online_advance_request', ['id' => $id(), 'status' => 'pending', 'typed_name' => self::NAME, 'wait_token' => bin2hex(random_bytes(16)), 'created_at' => $now, 'round_id' => Cup::ROUND_FINAL]);
        [$row, $table] = [$id(), $id()];
        $this->database->insert('table_row', ['id' => $row, 'position' => 91, 'round_id' => Cup::ROUND_GROUP_A]);
        $this->database->insert('round_table', ['id' => $table, 'position' => 91, 'label' => '91', 'row_id' => $row]);
        $this->database->insert('table_spot', ['id' => $id(), 'position' => 1, 'table_id' => $table, 'player_name' => self::NAME]);
        $this->database->insert('wjpc_participant', ['id' => $id(), 'name' => self::NAME, 'country' => 'cz', 'rounds' => '[]']);
        $this->database->insert('league_entrant', ['id' => $id(), 'name' => self::NAME, 'source' => 'manual', 'created_at' => $now, 'league_id' => LeagueFixture::LEAGUE_PAIRS]);
        $this->database->insert('guest_link_request', ['id' => $id(), 'guest_key' => 'g:zelda quixotine', 'guest_name' => self::NAME, 'requested_at' => $now, 'requester_id' => PlayerFixture::PLAYER_REGULAR, 'target_id' => PlayerFixture::PLAYER_ADMIN]);
        $stopwatch = $this->database->fetchOne('SELECT id FROM stopwatch LIMIT 1');
        $this->database->insert('stopwatch_person', ['id' => $id(), 'guest_name' => self::NAME, 'added_at' => $now, 'position' => 1, 'stopwatch_id' => $stopwatch]);
        $chessGame = $id();
        $this->database->insert('puzzle_chess_game', ['id' => $chessGame, 'started_at' => $now, 'ended_at' => $now, 'saved_at' => $now, 'record' => '{}', 'used_ms_0' => 1000, 'used_ms_1' => 2000]);
        $this->database->insert('puzzle_chess_player', ['id' => $id(), 'side' => 0, 'position' => 0, 'guest_name' => self::NAME, 'game_id' => $chessGame]);
        [$question, $answer] = [$id(), $id()];
        $this->seedQuestion($question);
        $this->database->insert('competition_registration_answer', ['id' => $answer, 'answered_at' => $now, 'question_id' => $question, 'participant_id' => Cup::PARTICIPANT_ANNA]);
        $this->database->insert('competition_registration_named_puzzler', ['id' => $id(), 'position' => 1, 'name' => self::NAME, 'answer_id' => $answer]);
        $this->seedCheckIn();

        // Somebody's partner
        $bus->dispatch(new AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: PuzzleFixture::PUZZLE_1500_02,
            competitionId: null,
            time: '01:00:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [self::NAME],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));
        $snapshot = json_encode(['team' => ['puzzlers' => [['player_name' => self::NAME]]]], JSON_THROW_ON_ERROR);
        $this->database->insert('solving_time_graveyard', ['id' => $id(), 'solving_time_id' => $id(), 'deleted_at' => $now, 'deleted_via' => 'user', 'snapshot' => $snapshot]);
        $this->database->insert('result_duplicate_case', ['id' => $case = $id(), 'time_a_id' => $id(), 'time_b_id' => $id(), 'status' => 'resolved', 'tier' => 'certain', 'kind' => 'same_tracker', 'detected_at' => $now, 'detected_by' => 'test', 'snapshot' => '{}', 'player_id' => PlayerFixture::PLAYER_REGULAR]);
        $this->database->insert('result_auto_removal', ['id' => $id(), 'removed_time_id' => $id(), 'kept_time_id' => $id(), 'case_id' => $case, 'snapshot' => $snapshot, 'removed_at' => $now, 'player_id' => PlayerFixture::PLAYER_REGULAR]);
        $this->database->insert('hidden_result', ['id' => $id(), 'member_player_ids' => '[]', 'kind' => 'finished', 'payload' => json_encode(['group_players' => ['#admin', self::NAME]], JSON_THROW_ON_ERROR), 'release_at' => '2027-01-10 10:00:00', 'status' => 'waiting', 'created_at' => $now, 'player_id' => PlayerFixture::PLAYER_REGULAR, 'puzzle_id' => PuzzleFixture::PUZZLE_1500_02]);

        // The organiser's sheets
        [$source] = $this->importResults();
        $problems = [['code' => 'unreadable_time', 'detail' => self::NAME . ': 0:5x', 'line' => 7], ['code' => 'no_teams', 'detail' => null, 'line' => null]];
        $this->database->executeStatement('UPDATE event_results_sheet_tab SET problems = :problems WHERE sheet_id = :sheet', ['problems' => json_encode($problems, JSON_THROW_ON_ERROR), 'sheet' => $source->id->toString()]);
        $this->database->insert('results_import_check', ['id' => $id(), 'source_id' => $source->id->toString(), 'snapshot' => json_encode(['rows' => [[self::NAME]]], JSON_THROW_ON_ERROR), 'checked_at' => $now]);
        $ranking = $this->rankingOf($data);
        $this->database->executeStatement('UPDATE league_ranking_person SET shown_name = :shown WHERE league_id = :league AND name = :name', ['shown' => 'Quixotine Zelda', 'league' => $ranking, 'name' => self::NAME]);
        $this->database->insert('league_ranking_taken_out', ['id' => $id(), 'name' => self::NAME, 'name_key' => 'zelda quixotine', 'scopes' => '[]', 'taken_out_at' => $now, 'league_id' => $ranking]);
        $this->database->insert('league_ranking_shared_name', ['id' => $id(), 'name_key' => 'zelda quixotine', 'league_id' => $ranking]);
        $container->get(EntityManagerInterface::class)->clear();
    }

    private function seedQuestion(string $id): void
    {
        $this->database->executeStatement(
            "INSERT INTO competition_registration_question (id, competition_id, kind, position, created_at) VALUES (:id, :competition, 'people', 1, '2026-01-10 10:00:00')",
            ['id' => $id, 'competition' => Cup::COMPETITION_RESULTS_CUP],
        );
    }

    private function seedCheckIn(): void
    {
        $venue = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            "INSERT INTO online_venue (id, organization_id, slug, passcode, created_at, passcode_changed_at) SELECT :id, id, 'canary-venue', 'canary', '2026-01-10 10:00:00', '2026-01-10 10:00:00' FROM organization LIMIT 1",
            ['id' => $venue],
        );
        $this->database->insert('online_check_in_request', [
            'id' => Uuid::uuid7()->toString(),
            'status' => 'pending',
            'typed_name' => self::NAME,
            'instead_of_name' => self::NAME,
            'teams' => json_encode([['round' => Cup::ROUND_PAIRS, 'name' => 'Team Zelda Quixotine', 'later' => false, 'members' => [['name' => self::NAME, 'player' => null]]]], JSON_THROW_ON_ERROR),
            'created_at' => '2026-01-10 10:00:00',
            'venue_id' => $venue,
            'competition_id' => Cup::COMPETITION_RESULTS_CUP,
        ]);
    }

    /**
     * @return array{EventResultsSheet, string}
     */
    private function importResults(): array
    {
        $source = $this->createResultsSource(self::getContainer());
        $csv = self::sheetCsv([
            'First Team,0:40:00,4,,Night,Hall,"Springfield, MN",10/1/26,7:00 PM,90,Teams,https://myspeedpuzzling.com/en/puzzle/' . PuzzleFixture::PUZZLE_500_01,
            'Team Zelda Quixotine,0:45:00,4,,,,,,,,,',
            'Zelda Quixotine,0:55:00,1,,,,,,,,,',
        ]);
        self::applyTab(self::getContainer(), $source, '1', 'Night', $csv);

        return [$source, $csv];
    }

    private function rankingOf(RankingData $data): string
    {
        $ranking = $data->ranking();
        $data->import($ranking, self::rankingLines());

        return $ranking;
    }

    /**
     * @return list<\SpeedPuzzling\Web\Value\League\Ranking\RankingImportedLine>
     */
    private static function rankingLines(): array
    {
        return [
            RankingData::imported(self::NAME, 'Spring Cup', '2026-03-07', 90, 'cz'),
            RankingData::imported(self::NAME, 'Autumn Cup', '2026-09-07', 80, 'cz'),
            RankingData::imported('Kim Marsh', 'Spring Cup', '2026-03-07', 70),
        ];
    }

    private function rename(): void
    {
        $this->database->executeStatement('UPDATE competition_participant SET name = :name WHERE id = :id', ['name' => self::NAME, 'id' => Cup::PARTICIPANT_IVAN]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function externalIdOf(string $participantId): null|string
    {
        $externalId = $this->database->fetchOne('SELECT external_id FROM competition_participant WHERE id = :id', ['id' => $participantId]);

        return is_string($externalId) ? $externalId : null;
    }

    private function jsonOf(string $statement, string $id): mixed
    {
        $json = $this->database->fetchOne($statement, ['id' => $id]);
        self::assertIsString($json);

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private function nameOf(string $participantId): string
    {
        $name = $this->database->fetchOne('SELECT name FROM competition_participant WHERE id = :id', ['id' => $participantId]);
        self::assertIsString($name);

        return $name;
    }

    /**
     * @return list<string> the columns of the whole database that hold the text
     */
    private function columnsWith(string $text): array
    {
        /** @var list<array{table_name: string, column_name: string}> $columns */
        $columns = $this->database->fetchAllAssociative(<<<SQL
SELECT c.table_name, c.column_name FROM information_schema.columns c
INNER JOIN information_schema.tables t ON t.table_name = c.table_name AND t.table_schema = c.table_schema AND t.table_type = 'BASE TABLE'
WHERE c.table_schema = 'public' AND c.data_type IN ('text', 'character varying', 'character', 'json', 'jsonb', 'ARRAY')
ORDER BY 1, 2
SQL);
        $tables = [];

        foreach ($columns as $column) {
            $tables[$column['table_name']][] = $column['column_name'];
        }

        $found = [];

        foreach ($tables as $table => $names) {
            $counts = $this->database->fetchAssociative(sprintf(
                'SELECT %s FROM "%s"',
                implode(', ', array_map(static fn (string $name): string => sprintf('COUNT(*) FILTER (WHERE "%s"::text ILIKE :text) AS "%s"', $name, $name), $names)),
                $table,
            ), ['text' => '%' . $text . '%']);

            foreach ($counts === false ? [] : $counts as $name => $count) {
                if ($count > 0) {
                    $found[] = $table . '.' . $name;
                }
            }
        }

        return $found;
    }

    /**
     * @return array{places: list<array{ref: string, name: string, where: string, theirs: bool}>, accounts: list<array{name: string, url: string}>, inPageText: bool, oneWord: bool}
     */
    private function places(): array
    {
        $this->browser->request('GET', self::API . '/places-of-name/' . Cup::PARTICIPANT_IVAN, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        /** @var array{places: list<array{ref: string, name: string, where: string, theirs: bool}>, accounts: list<array{name: string, url: string}>, inPageText: bool, oneWord: bool} $found */
        $found = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        foreach ($found['places'] as $place) {
            self::assertStringNotContainsString('participants_sheet_delete_name', $place['where']);
        }

        return $found;
    }

    /**
     * @return array{places: list<array{ref: string, kind: string, where: string, canBeHidden: bool}>, fingerprint: string, oneWord: bool, deletedBefore: list<array{participantId: string}>}
     */
    private function findByApi(string $name): array
    {
        $found = self::callInternalApi($this->browser, 'POST', '/internal-api/person-names/find', ['name' => $name]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('participants_sheet_delete_name', (string) $this->browser->getResponse()->getContent());

        /** @var array{places: list<array{ref: string, kind: string, where: string, canBeHidden: bool}>, fingerprint: string, oneWord: bool, deletedBefore: list<array{participantId: string}>} $found */
        return $found;
    }

    private function hiddenAt(): mixed
    {
        return $this->database->fetchAssociative('SELECT name_hidden_at FROM competition_participant WHERE id = :id', ['id' => Cup::PARTICIPANT_IVAN])['name_hidden_at'] ?? null;
    }

    /**
     * @param list<string> $places
     */
    private function delete(array $places): int
    {
        $this->browser->catchExceptions(false);
        $this->post('/delete-name', ['participant' => Cup::PARTICIPANT_IVAN, 'places' => $places]);
        $this->browser->catchExceptions(true);

        return $this->browser->getResponse()->getStatusCode();
    }

    /**
     * @param array<string, null|string> $change
     */
    private function change(array $change): string
    {
        $this->post('/changes', ['changesetId' => Uuid::uuid7()->toString(), 'dryRun' => false, 'groups' => [['id' => 'g', 'changes' => [$change]]]]);
        self::assertResponseIsSuccessful();

        return (string) $this->browser->getResponse()->getContent();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(string $path, array $body): void
    {
        $this->browser->request('POST', self::API . $path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode($body, JSON_THROW_ON_ERROR));
    }
}
