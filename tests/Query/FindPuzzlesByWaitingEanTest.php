<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Query\FindPuzzlesByWaitingEan;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class FindPuzzlesByWaitingEanTest extends KernelTestCase
{
    private const string CODE = PuzzleFixture::EAN_UNKNOWN;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, self::CODE, proposeOnly: true),
        );
    }

    public function testAWaitingPickIsFoundByOtherPlayersOnly(): void
    {
        self::assertSame([PuzzleFixture::PUZZLE_9000], $this->found(PlayerFixture::PLAYER_WITH_STRIPE));
        self::assertSame([], $this->found(null), 'a guest');
        self::assertSame([], $this->found(PlayerFixture::PLAYER_REGULAR));

        self::assertSame([], $this->found(PlayerFixture::PLAYER_WITH_STRIPE, substr(self::CODE, 0, 8)), 'digits inside a longer code are not that code');
        self::assertSame([], $this->found(PlayerFixture::PLAYER_WITH_STRIPE, 'no code'));
    }

    public function testACodeThePuzzleHadWhenItWasFiledIsNotAPick(): void
    {
        $this->change('puzzle_change_request SET original_ean = proposed_ean WHERE puzzle_id');

        self::assertSame([], $this->found(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testADeclinedCodeIsNotOfferedAgain(): void
    {
        $this->database->executeStatement(
            "INSERT INTO puzzle_change_request SELECT (jsonb_populate_record(r, jsonb_build_object('id', gen_uuid_v7(), 'status', 'rejected'))).* FROM puzzle_change_request r WHERE r.puzzle_id = :id AND r.proposed_ean = :ean",
            ['id' => PuzzleFixture::PUZZLE_9000, 'ean' => self::CODE],
        );

        self::assertSame([], $this->found(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testAMachinesProposalIsNoPlayersPick(): void
    {
        $this->change("puzzle_change_request SET source = 'internal_api' WHERE puzzle_id");

        self::assertSame([], $this->found(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testAHiddenPuzzleASecretPictureAndABoxWithoutABarcodeAreNeverSuggested(): void
    {
        foreach (['hide_until', 'hide_image_until', 'ean_absent_confirmed_at'] as $column) {
            $this->change("puzzle SET {$column} = " . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id");
            self::assertSame([], $this->found(PlayerFixture::PLAYER_WITH_STRIPE), $column);

            $this->change("puzzle SET {$column} = NULL WHERE id");
            self::assertSame([PuzzleFixture::PUZZLE_9000], $this->found(PlayerFixture::PLAYER_WITH_STRIPE), $column);
        }
    }

    private function change(string $what): void
    {
        $this->database->executeStatement("UPDATE {$what} = :id", ['id' => PuzzleFixture::PUZZLE_9000]);
    }

    /**
     * @return list<string>
     */
    private function found(null|string $playerId, string $code = self::CODE): array
    {
        return array_map(
            static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId,
            self::getContainer()->get(FindPuzzlesByWaitingEan::class)->byScannedCode($code, $playerId),
        );
    }
}
