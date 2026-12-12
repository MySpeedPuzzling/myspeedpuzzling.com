<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\HiddenResultNotFound;
use SpeedPuzzling\Web\Exceptions\HiddenResultRefused;
use SpeedPuzzling\Web\Exceptions\InvalidPiecesPlaced;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\EditHiddenResult;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\FirstTryResolution;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Edit" of a waiting hidden result (docs/features/hidden-results.md §17): new values through the save's own checks,
 * the moment, the status and the people untouched, nothing written on a refusal; the tracker only.
 */
final class EditHiddenResultHandlerTest extends KernelTestCase
{
    use HiddenResultScenario;
    use ReadsRoundAutomaticReveal;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testTheTrackerChangesTheValuesAndNothingElse(): void
    {
        $id = $this->saveHidden(payloadOverrides: [
            'unboxed' => false,
            'paceConfirmedExpectedSeconds' => 3000,
            'duplicateConfirmed' => true,
            'groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)],
        ]);
        $before = $this->hiddenRow($id);
        self::assertNotNull($before);

        $this->edit($id, time: '1:05:30', finishedAt: new DateTimeImmutable('2026-10-01'), comment: 'Fixed the typo', unboxed: true);

        $payload = $this->jsonOf($id);
        self::assertSame('1:05:30', $payload['time']);
        self::assertSame('Fixed the typo', $payload['comment']);
        self::assertTrue($payload['unboxed']);
        self::assertStringStartsWith('2026-10-01', self::text($payload['finished_at']));
        // An answer given for the old time is no answer for the new one
        self::assertNull($payload['pace_confirmed_expected_seconds']);
        self::assertFalse($payload['duplicate_confirmed']);
        // Who puzzled, the moment and the state stay
        self::assertSame(['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)], $payload['group_players']);
        $after = $this->hiddenRow($id);
        self::assertNotNull($after);
        self::assertSame($before['release_at'], $after['release_at']);
        self::assertSame($before['member_player_ids'], $after['member_player_ids']);
        self::assertSame('waiting', $after['status']);
        self::assertNull($this->resultRow($id), 'Editing never shows it.');
    }

    public function testTheSameTimeKeepsThePaceAnswer(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['paceConfirmedExpectedSeconds' => 3000]);

        $this->edit($id, time: '1:10:00', comment: 'Only the comment');

        self::assertSame(3000, $this->jsonOf($id)['pace_confirmed_expected_seconds']);
    }

    public function testNobodyButTheTrackerEditsIt(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['groupPlayers' => ['#' . $this->codeOf(PlayerFixture::PLAYER_WITH_FAVORITES)]]);

        foreach ([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_ADMIN] as $playerId) {
            self::assertInstanceOf(HiddenResultNotFound::class, $this->refusalOf(fn () => $this->edit($id, time: '0:59:00', playerId: $playerId)), $playerId);
        }

        self::assertSame('01:10:00', $this->jsonOf($id)['time']);
    }

    public function testATimeTooFastForThePiecesIsRefused(): void
    {
        $id = $this->saveHidden();

        // 1500 pieces in 10 minutes = 150 pieces a minute
        self::assertInstanceOf(SuspiciousPpm::class, $this->refusalOf(fn () => $this->edit($id, time: '0:10:00')));
        self::assertSame('01:10:00', $this->jsonOf($id)['time']);
    }

    public function testASecondWaitingFirstTryOfThePuzzleIsRefusedButItsOwnIsNot(): void
    {
        $first = $this->saveHidden(payloadOverrides: ['firstAttempt' => true]);
        $second = $this->saveHidden();

        // Its own first try is no second one
        $this->edit($first, time: '1:01:00', firstAttempt: true);
        self::assertTrue($this->jsonOf($first)['first_attempt']);

        $refusal = $this->refusalOf(fn () => $this->edit($second, time: '1:10:00', firstAttempt: true));
        self::assertInstanceOf(HiddenResultRefused::class, $refusal);
        self::assertSame(HiddenResultRefused::FIRST_TRY_WAITING, $refusal->reason);
        self::assertFalse($this->jsonOf($second)['first_attempt']);
    }

    public function testAFirstTryHeldByAShownResultIsRefused(): void
    {
        $held = $this->db()->fetchAssociative(
            "SELECT player_id, puzzle_id FROM puzzle_solving_time WHERE first_attempt = true AND puzzling_type = 'solo' AND player_id IS NOT NULL AND seconds_to_solve > 1800 ORDER BY id LIMIT 1",
        );
        self::assertIsArray($held, 'No canary: the fixtures hold no solo first try.');
        $playerId = self::text($held['player_id']);
        $id = $this->saveHidden(playerId: $playerId, puzzleId: self::text($held['puzzle_id']), payloadOverrides: ['time' => '05:00:00']);

        self::assertInstanceOf(FirstTryAlreadyTaken::class, $this->refusalOf(fn () => $this->edit($id, time: '5:00:00', firstAttempt: true, playerId: $playerId)));
        self::assertFalse($this->jsonOf($id)['first_attempt']);
    }

    public function testUntickingFirstTryDropsItsResolution(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['firstAttempt' => true, 'firstTryResolution' => FirstTryResolution::MoveHere]);

        $this->edit($id, time: '1:10:00', firstAttempt: false);

        $payload = $this->jsonOf($id);
        self::assertFalse($payload['first_attempt']);
        self::assertSame(FirstTryResolution::None->value, $payload['first_try_resolution']);
    }

    public function testAnUnfinishedResultKeepsTheUnfinishedRules(): void
    {
        $id = $this->saveHidden(puzzleId: PuzzleFixture::PUZZLE_500_02, payloadOverrides: [
            'kind' => HiddenResultKind::Unfinished,
            'time' => null,
            'piecesPlaced' => 300,
            'competitionId' => CompetitionFixture::COMPETITION_WJPC_2024,
            'roundId' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION,
        ]);

        self::assertInstanceOf(InvalidPiecesPlaced::class, $this->refusalOf(fn () => $this->edit($id, time: null, piecesPlaced: 500)));
        self::assertSame(300, $this->jsonOf($id)['pieces_placed']);

        $this->edit($id, time: null, piecesPlaced: 420);
        self::assertSame(420, $this->jsonOf($id)['pieces_placed']);
    }

    public function testARelaxResultChangesItsDayAndCommentOnly(): void
    {
        $id = $this->saveHidden(payloadOverrides: ['kind' => HiddenResultKind::Relax, 'time' => null]);

        $this->edit($id, time: '0:01:00', comment: 'Slow and happy', firstAttempt: true, unboxed: true);

        $payload = $this->jsonOf($id);
        self::assertNull($payload['time']);
        self::assertFalse($payload['first_attempt']);
        self::assertSame('Slow and happy', $payload['comment']);
    }

    public function testARowNeedingAttentionKeepsItsNote(): void
    {
        $id = $this->saveHidden();
        $this->db()->executeStatement("UPDATE hidden_result SET status = 'needs_attention', failure = 'refused' WHERE id = :id", ['id' => $id]);

        $this->edit($id, time: '1:09:00');

        $row = $this->hiddenRow($id);
        self::assertNotNull($row);
        self::assertSame('needs_attention', $row['status']);
        self::assertSame('1:09:00', $this->jsonOf($id)['time']);
    }

    public function testAnOrganiserEditsTheirResultOfASecretRoundPuzzleAndNobodyWhoMayNotSeeItDoes(): void
    {
        // P3 (§8): the organiser (PLAYER_REGULAR) saved their test of a round puzzle hidden until the reveal
        $puzzleId = $this->secretRoundPuzzle();
        $id = $this->saveHidden(puzzleId: $puzzleId);

        $this->edit($id, time: '1:20:00', comment: 'Tested twice');

        self::assertSame('1:20:00', $this->jsonOf($id)['time']);
        self::assertSame('Tested twice', $this->jsonOf($id)['comment']);

        // A tracker who may not see the puzzle (a puzzle made secret after the row was saved) changes nothing and does
        // not learn it exists
        $this->db()->executeStatement('UPDATE hidden_result SET player_id = :p WHERE id = :id', ['p' => PlayerFixture::PLAYER_PRIVATE, 'id' => $id]);

        self::assertInstanceOf(PuzzleNotFound::class, $this->refusalOf(fn () => $this->edit($id, time: '1:30:00', playerId: PlayerFixture::PLAYER_PRIVATE)));
        self::assertSame('1:20:00', $this->jsonOf($id)['time']);
    }

    private function secretRoundPuzzle(): string
    {
        $roundPuzzleId = Uuid::uuid7();

        $this->bus()->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: CompetitionApiFixture::ROUND_FUTURE,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: 'Organiser Test ' . substr($roundPuzzleId->toString(), -8),
            piecesCount: 1000,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            shownAutomaticRevealAt: self::automaticRevealOf(CompetitionApiFixture::ROUND_FUTURE),
        ));

        $entityManager = self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        $entityManager->clear();
        $roundPuzzle = $entityManager->find(CompetitionRoundPuzzle::class, $roundPuzzleId->toString());
        self::assertNotNull($roundPuzzle);
        $puzzleId = $roundPuzzle->puzzle->id->toString();
        $entityManager->clear();

        return $puzzleId;
    }

    private function edit(
        string $id,
        null|string $time,
        null|int $piecesPlaced = null,
        null|DateTimeImmutable $finishedAt = null,
        null|string $comment = null,
        bool $firstAttempt = false,
        bool $unboxed = false,
        string $playerId = PlayerFixture::PLAYER_REGULAR,
    ): void {
        $this->bus()->dispatch(new EditHiddenResult($id, $playerId, $time, $piecesPlaced, $finishedAt, $comment, $firstAttempt, $unboxed));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
    }

    private function codeOf(string $playerId): string
    {
        return self::text($this->db()->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]));
    }
}
