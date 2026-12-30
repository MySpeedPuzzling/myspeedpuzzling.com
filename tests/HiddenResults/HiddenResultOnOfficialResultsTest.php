<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetPublishedRoundResults;
use SpeedPuzzling\Web\Services\RoundResults\OfficialEntryTimePrefill;
use SpeedPuzzling\Web\Tests\CompetitionToolkit\RoundPuzzleFormatSetup;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\OfficialEntryProfileState;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A round's published results offer "Add to my profile" on the viewer's own row until they have the result - also when
 * they have it saved with "Don't show this result yet": adding it again would save the same solve twice.
 */
final class HiddenResultOnOfficialResultsTest extends WebTestCase
{
    use HiddenResultScenario;
    use RoundPuzzleFormatSetup;

    private const string GROUP_A_URL = '/en/events/results-cup/results/group-a';

    /**
     * Anna, 1:00:00, is linked to PLAYER_ADMIN
     */
    public function testAWaitingResultTakesThePlaceOfTheOffer(): void
    {
        $cases = [
            'saved for the round, whatever its time' => [['time' => '1:00:50', 'roundId' => OfficialResultsFixture::ROUND_GROUP_A], OfficialEntryProfileState::Waiting],
            'the same time, for the event' => [['time' => '01:00:00', 'competitionId' => OfficialResultsFixture::COMPETITION_RESULTS_CUP], OfficialEntryProfileState::Waiting],
            'the same time, for no event' => [['time' => '01:00:00'], OfficialEntryProfileState::Waiting],
            'another time, for no round: may be another solve' => [['time' => '01:00:50'], OfficialEntryProfileState::Offer],
            'another round of the event' => [['time' => '01:00:00', 'roundId' => OfficialResultsFixture::ROUND_GROUP_B], OfficialEntryProfileState::Offer],
            'with a partner: not the solo round' => [['time' => '01:00:00', 'groupPlayers' => ['A Guest']], OfficialEntryProfileState::Offer],
        ];

        self::bootKernel();
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        self::assertSame(OfficialEntryProfileState::Offer, $this->annasState());

        foreach ($cases as $case => [$payload, $expected]) {
            $id = $this->saveHidden(playerId: PlayerFixture::PLAYER_ADMIN, puzzleId: PuzzleFixture::PUZZLE_1000_05, payloadOverrides: $payload);

            self::assertSame($expected, $this->annasState(), $case);

            // The add form is filled in only for what the page offers
            self::assertSame($expected === OfficialEntryProfileState::Offer, self::getContainer()->get(OfficialEntryTimePrefill::class)->forViewer(
                OfficialResultsFixture::COMPETITION_RESULTS_CUP,
                'participant_round:' . OfficialResultsFixture::ENTRY_A_ANNA,
                PlayerFixture::PLAYER_ADMIN,
                null,
            ) !== null, $case);

            $this->db()->executeStatement('DELETE FROM hidden_result WHERE id = :id', ['id' => $id]);
        }
    }

    /**
     * A payload may say null where it has no list, and an online event's pages stay as they are for now
     */
    public function testNoListOfPartnersAndAnOnlineEvent(): void
    {
        self::bootKernel();
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        $id = $this->saveHidden(playerId: PlayerFixture::PLAYER_ADMIN, puzzleId: PuzzleFixture::PUZZLE_1000_05, payloadOverrides: ['time' => '01:00:00']);
        $this->db()->executeStatement("UPDATE hidden_result SET payload = jsonb_set(payload, '{group_players}', 'null'::jsonb) WHERE id = :id", ['id' => $id]);

        self::assertSame(OfficialEntryProfileState::Waiting, $this->annasState());

        $this->db()->executeStatement('UPDATE competition SET is_online = true WHERE id = :id', ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP]);

        self::assertSame(OfficialEntryProfileState::Offer, $this->annasState());
    }

    public function testAPartnersWaitingResultCountsUnlessTheViewerBlocksThem(): void
    {
        self::bootKernel();
        $this->db()->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_PAIRS]);
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);

        // Anna's pair, 1:30:00 - saved by her partner with her in it
        $this->saveHidden(playerId: PlayerFixture::PLAYER_WITH_STRIPE, puzzleId: PuzzleFixture::PUZZLE_2000, payloadOverrides: [
            'time' => '01:30:00',
            'groupPlayers' => ['#admin'],
            'roundId' => OfficialResultsFixture::ROUND_PAIRS,
        ]);

        self::assertSame(OfficialEntryProfileState::Waiting, $this->stateOf(OfficialResultsFixture::ROUND_PAIRS, OfficialResultsFixture::TEAM_SHARKS));

        $this->db()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => '018d0009-0000-0000-0000-00000000ab01', 'blocker' => PlayerFixture::PLAYER_ADMIN, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);

        self::assertSame(OfficialEntryProfileState::Offer, $this->stateOf(OfficialResultsFixture::ROUND_PAIRS, OfficialResultsFixture::TEAM_SHARKS));
    }

    /**
     * Two puzzles of a round's three, each added on its own: the one whose result waits says so, the other is offered
     */
    public function testAPickRoundSaysItPerPuzzle(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $big = self::addRoundPuzzles($this->db());
        self::makePick($this->db(), 2);
        $this->db()->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => self::ROUND]);
        $this->db()->executeStatement('UPDATE competition_participant_round SET result_puzzles = :puzzles WHERE id = :id', [
            'id' => OfficialResultsFixture::ENTRY_B_HUGO,
            'puzzles' => json_encode([
                ['roundPuzzleId' => $big, 'done' => true, 'atSeconds' => 2700],
                ['roundPuzzleId' => self::PUBLIC, 'done' => true, 'atSeconds' => 4500],
            ], JSON_THROW_ON_ERROR),
        ]);
        $this->saveHidden(puzzleId: PuzzleFixture::PUZZLE_2000, payloadOverrides: ['time' => '00:30:00']);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/events/results-cup/results/group-b');

        self::assertSelectorTextSame('[data-official-waiting]', self::PUBLIC_NAME . ' · Hidden for now');
        self::assertSelectorCount(1, '[data-official-add-to-profile]');
        self::assertSelectorTextContains('[data-official-add-to-profile]', 'Puzzle 17');
        self::assertStringNotContainsString(self::SECRET_NAME, (string) $browser->getResponse()->getContent());
    }

    public function testOnlyTheOwnerReadsOnThePageThatItWaits(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        $this->saveHidden(playerId: PlayerFixture::PLAYER_ADMIN, puzzleId: PuzzleFixture::PUZZLE_1000_05, payloadOverrides: ['roundId' => OfficialResultsFixture::ROUND_GROUP_A]);

        $browser->request('GET', self::GROUP_A_URL);
        self::assertSelectorNotExists('[data-official-waiting]');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::GROUP_A_URL);
        self::assertSelectorNotExists('[data-official-waiting]');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', self::GROUP_A_URL);
        self::assertSelectorTextSame('[data-official-waiting]', 'Hidden for now');
        self::assertSelectorNotExists('[data-official-add-to-profile]');
    }

    private function annasState(): null|OfficialEntryProfileState
    {
        return $this->stateOf(OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::ENTRY_A_ANNA);
    }

    private function stateOf(string $roundId, string $entryId): null|OfficialEntryProfileState
    {
        foreach (self::getContainer()->get(GetEditionRounds::class)->forCompetition(OfficialResultsFixture::COMPETITION_RESULTS_CUP) as $round) {
            if ($round->id !== $roundId) {
                continue;
            }

            foreach (self::getContainer()->get(GetPublishedRoundResults::class)->forRound($round, PlayerFixture::PLAYER_ADMIN)->entries ?? [] as $entry) {
                if ($entry->ref->id === $entryId) {
                    return $entry->profileState;
                }
            }
        }

        self::fail('No such entry');
    }
}
