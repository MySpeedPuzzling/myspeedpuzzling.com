<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\NotAMemberOfPuzzlingTeam;
use SpeedPuzzling\Web\Exceptions\PuzzlingTeamNotFound;
use SpeedPuzzling\Web\Message\ChangeEstimatesLineUp;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Estimates for" (docs/features/pair-team-predictions/README.md D4): only a team the player is in, null = solo, and a
 * deleted team falls back to solo by itself (ON DELETE SET NULL).
 */
final class ChangeEstimatesLineUpHandlerTest extends KernelTestCase
{
    use ComparisonSeeding;

    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testItStoresATeamOfThePlayerAndClearsItBack(): void
    {
        self::bootKernel();
        $team = $this->seedTeam([self::PLAYER, PlayerFixture::PLAYER_ADMIN]);

        $this->bus()->dispatch(new ChangeEstimatesLineUp(self::PLAYER, $team));
        self::assertSame($team, $this->stored());

        $this->bus()->dispatch(new ChangeEstimatesLineUp(self::PLAYER, null));
        self::assertNull($this->stored());
    }

    public function testATeamThePlayerIsNotInIsRefusedAndChangesNothing(): void
    {
        self::bootKernel();
        $own = $this->seedTeam([self::PLAYER, PlayerFixture::PLAYER_ADMIN]);
        $foreign = $this->seedTeam([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN]);
        $this->bus()->dispatch(new ChangeEstimatesLineUp(self::PLAYER, $own));

        foreach ([$foreign => NotAMemberOfPuzzlingTeam::class, Uuid::uuid7()->toString() => PuzzlingTeamNotFound::class] as $teamId => $expected) {
            try {
                $this->bus()->dispatch(new ChangeEstimatesLineUp(self::PLAYER, $teamId));
                self::fail('A team the player is not in was stored.');
            } catch (NotAMemberOfPuzzlingTeam | PuzzlingTeamNotFound $refused) {
                // Both carry an HTTP status - UnwrapHttpExceptionMiddleware hands them over as they are
                self::assertSame($expected, $refused::class);
            } catch (HandlerFailedException $failed) {
                self::assertInstanceOf($expected, $failed->getPrevious());
            }

            self::assertSame($own, $this->stored(), 'the setting is unchanged');
        }
    }

    public function testADeletedTeamFallsBackToSolo(): void
    {
        self::bootKernel();
        $team = $this->seedTeam([self::PLAYER, PlayerFixture::PLAYER_ADMIN]);
        $this->bus()->dispatch(new ChangeEstimatesLineUp(self::PLAYER, $team));

        $this->connection()->executeStatement('DELETE FROM puzzling_team_member WHERE team_id = :team', ['team' => $team]);
        $this->connection()->executeStatement('DELETE FROM puzzling_team WHERE id = :team', ['team' => $team]);

        self::assertNull($this->stored());
    }

    private function stored(): null|string
    {
        $value = $this->connection()->fetchOne('SELECT estimates_line_up_team_id FROM player WHERE id = :id', ['id' => self::PLAYER]);

        return is_string($value) ? $value : null;
    }

    private function bus(): MessageBusInterface
    {
        /** @var MessageBusInterface $bus */
        $bus = self::getContainer()->get(MessageBusInterface::class);

        return $bus;
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
