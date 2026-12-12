<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\HiddenResults;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzle;
use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\ReleaseHiddenResultWhenDue;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\Services\PuzzleImageNamer;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * The paths a new puzzle kept secret by its hidden result (docs/features/hidden-results.md §18) takes besides "Show
 * now": the delayed message and the 15-minute sweep reveal it with the result, a second waiting row shown first takes
 * it along, deleting the owning row hands it over or keeps it secret to its date (also when the account goes), and a
 * refused save corrected with the switch off makes it the normal new puzzle the form asks for.
 */
final class HiddenResultNewPuzzleSecretFlowsTest extends KernelTestCase
{
    use HiddenResultScenario;

    private const string SENTINEL = '9999-12-31 00:00:00';

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testTheDelayedMessageShowsTheResultAndRevealsThePuzzle(): void
    {
        $puzzleId = $this->newSecretPuzzle();
        $until = $this->inDays(1);
        $id = $this->saveOwning($puzzleId, $until);
        self::assertSame(self::SENTINEL, $this->hideUntil($puzzleId));

        $this->moveClockTo($until->releaseAt);
        $this->bus()->dispatch(new Envelope(new ReleaseHiddenResultWhenDue($id, $until->releaseAt), [new ReceivedStamp('async')]));

        self::assertNotNull($this->resultRow($id));
        self::assertNull($this->hiddenRow($id));
        self::assertNull($this->hideUntil($puzzleId));
    }

    public function testTheSweepShowsTheResultAndRevealsThePuzzle(): void
    {
        $puzzleId = $this->newSecretPuzzle();
        $until = $this->inDays(1);
        $id = $this->saveOwning($puzzleId, $until);

        $this->moveClockTo($until->releaseAt->modify('+15 minutes'));
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('myspeedpuzzling:release-hidden-results'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertNotNull($this->resultRow($id));
        self::assertNull($this->hideUntil($puzzleId));
    }

    public function testASecondWaitingRowShownFirstTakesThePuzzleAlong(): void
    {
        $puzzleId = $this->newSecretPuzzle();
        $owner = $this->saveOwning($puzzleId, $this->inDays(5));
        $sooner = $this->inDays(1);
        $other = $this->saveOwning($puzzleId, $sooner, keepsPuzzleSecret: false);

        $this->moveClockTo($sooner->releaseAt->modify('+15 minutes'));
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('myspeedpuzzling:release-hidden-results'));
        $tester->execute([]);

        self::assertNotNull($this->resultRow($other));
        self::assertNull($this->hideUntil($puzzleId));
        // The row still waiting owns nothing any more: deleting it later hides nothing again
        self::assertFalse($this->keepsSecret($owner));
        $this->bus()->dispatch(new DeleteHiddenResult($owner, PlayerFixture::PLAYER_REGULAR));
        self::assertNull($this->hideUntil($puzzleId));
    }

    public function testDeletingTheOwningRowHandsTheSecrecyToTheOtherWaitingRow(): void
    {
        $puzzleId = $this->newSecretPuzzle();
        $owner = $this->saveOwning($puzzleId, $this->inDays(1));
        $other = $this->saveOwning($puzzleId, $this->inDays(5), keepsPuzzleSecret: false);

        $this->bus()->dispatch(new DeleteHiddenResult($owner, PlayerFixture::PLAYER_REGULAR));

        self::assertTrue($this->keepsSecret($other));
        self::assertSame(self::SENTINEL, $this->hideUntil($puzzleId));
    }

    public function testDeletingTheAccountKeepsThePuzzleSecretToItsDate(): void
    {
        $puzzleId = $this->newSecretPuzzle();
        $this->saveOwning($puzzleId, $this->inDays(1));

        $this->bus()->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        // Created at the suite's 2026-10-14 12:00 + the longest wait (90 days), later than its moment
        self::assertSame('2027-01-12 12:00:00', $this->hideUntil($puzzleId));
    }

    public function testARefusedSaveCorrectedWithTheSwitchOffMakesItTheNormalNewPuzzle(): void
    {
        $puzzleId = $this->newSecretPuzzle();
        self::assertNotNull($this->hideUntil($puzzleId));

        // The save was refused (nothing owns the puzzle); the corrected form arrives without the switch
        $this->addPuzzle($puzzleId, keepSecret: false, piecesCount: 1000);

        self::assertNull($this->hideUntil($puzzleId));
        $image = $this->db()->fetchOne('SELECT image FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        self::assertIsString($image);
        self::assertFalse(PuzzleImageNamer::isSecretFilename($image));
        self::assertSame(1000, $this->db()->fetchOne('SELECT pieces_count FROM puzzle WHERE id = :id', ['id' => $puzzleId]));
    }

    public function testARefusedSaveCorrectedWithTheSwitchOnStaysSecret(): void
    {
        $puzzleId = $this->newSecretPuzzle();

        $this->addPuzzle($puzzleId, keepSecret: true, piecesCount: 1000);

        self::assertNotNull($this->hideUntil($puzzleId));
        $image = $this->db()->fetchOne('SELECT image FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        self::assertIsString($image);
        self::assertTrue(PuzzleImageNamer::isSecretFilename($image));
        self::assertSame(1000, $this->db()->fetchOne('SELECT pieces_count FROM puzzle WHERE id = :id', ['id' => $puzzleId]));
    }

    public function testAResendNeverRevealsACompetitionsPuzzleThatLooksTheSame(): void
    {
        // The organiser's own puzzle a competition keeps secret, removed from its round: unapproved, hidden, no round
        // row - but with the competition's date, never the one AddPuzzle gives
        $puzzleId = $this->newSecretPuzzle();
        $this->db()->executeStatement("UPDATE puzzle SET hide_until = '2026-11-20 09:00:00', hide_image_until = '2026-11-20 09:00:00' WHERE id = :id", ['id' => $puzzleId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        try {
            $this->addPuzzle($puzzleId, keepSecret: false, piecesCount: 1000);
            self::fail('A crafted resend must not take the puzzle');
        } catch (HandlerFailedException) {
        }

        self::assertSame('2026-11-20 09:00:00', $this->hideUntil($puzzleId));
        self::assertSame(500, $this->db()->fetchOne('SELECT pieces_count FROM puzzle WHERE id = :id', ['id' => $puzzleId]));
    }

    private function newSecretPuzzle(): string
    {
        $puzzleId = Uuid::uuid7()->toString();
        $this->addPuzzle($puzzleId, keepSecret: true, piecesCount: 500);

        return $puzzleId;
    }

    private function addPuzzle(string $puzzleId, bool $keepSecret, int $piecesCount): void
    {
        $this->bus()->dispatch(new AddPuzzle(
            puzzleId: Uuid::fromString($puzzleId),
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleName: 'Spoiler Of The Final',
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            piecesCount: $piecesCount,
            puzzlePhoto: $this->jpeg(),
            eans: EanList::fromInputs(['4005556199990']),
            brandCodes: BrandCodeList::fromStored(null),
            keepSecret: $keepSecret,
        ));
    }

    private function saveOwning(string $puzzleId, HiddenUntil $until, bool $keepsPuzzleSecret = true): string
    {
        $id = Uuid::uuid7()->toString();

        $this->bus()->dispatch(new SaveHiddenResult(
            hiddenResultId: Uuid::fromString($id),
            playerId: PlayerFixture::PLAYER_REGULAR,
            puzzleId: $puzzleId,
            hiddenUntil: $until,
            payload: new HiddenResultPayload(
                kind: HiddenResultKind::Finished,
                time: '00:41:13',
                comment: null,
                groupPlayers: [],
                finishedAt: null,
            ),
            keepsPuzzleSecret: $keepsPuzzleSecret,
        ));

        return $id;
    }

    private function hideUntil(string $puzzleId): null|string
    {
        $value = $this->db()->fetchOne('SELECT hide_until FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        self::assertTrue($value === null || is_string($value));

        return $value;
    }

    private function keepsSecret(string $hiddenResultId): bool
    {
        return $this->db()->fetchOne('SELECT keeps_puzzle_secret FROM hidden_result WHERE id = :id', ['id' => $hiddenResultId]) === true;
    }
}
