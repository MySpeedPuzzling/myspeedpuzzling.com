<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Exceptions\CanNotChooseEstimatesPeople;
use SpeedPuzzling\Web\Message\ChangeEstimatesLineUp;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Tests\ComparisonSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\LineUpMember;
use SpeedPuzzling\Web\Value\TeamComposition;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Estimates for" people who have never solved together (docs/features/pair-team-predictions/README.md D4,
 * Value\EstimatesLineUpPeople): kept on the player's own row, checked again on every read, and the real pair or team as soon
 * as there is one with a result.
 */
final class ChooseEstimatesPeopleTest extends KernelTestCase
{
    use ComparisonSeeding;

    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;

    private string $anna;
    private string $tom;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->anna = $this->seedPlayer('Anna Chosen', code: 'chosenanna');
        $this->tom = $this->seedPlayer('Tom Chosen', code: 'chosentom');
        $this->seedBaseline($this->anna, 500, 3000);
        $this->seedBaseline($this->tom, 500, 3600);
        $this->connection()->executeStatement('UPDATE player SET favorite_players = :people WHERE id = :id', ['people' => json_encode([$this->anna, $this->tom]), 'id' => self::PLAYER]);
    }

    public function testThePeopleAreKeptInsteadOfATeamAndNeverNextToOne(): void
    {
        $team = $this->seedTeam([self::PLAYER, PlayerFixture::PLAYER_ADMIN]);
        $this->choose($team);

        $this->choose(null, ['#CHOSENTOM', 'chosenanna']);
        $others = [$this->anna, $this->tom];
        sort($others);
        self::assertSame(['team' => null, 'people' => ['player_ids' => $others, 'team_key' => TeamComposition::keyFromMemberKeys([self::PLAYER, ...$others])]], $this->stored());
        self::assertSame(0, $this->connection()->fetchOne('SELECT COUNT(*) FROM puzzling_team_member WHERE player_id = :id', ['id' => $this->anna]), 'no team: Anna would see that she was chosen');

        $lineUp = $this->read();
        self::assertNotNull($lineUp);
        self::assertTrue($lineUp->isNew());
        self::assertSame(3, $lineUp->size);
        self::assertSame(['Anna Chosen', 'Tom Chosen'], self::labels($lineUp));
        $all = [self::PLAYER, ...$others];
        sort($all);
        self::assertSame($all, $lineUp->playerIds);

        $this->choose($team);
        self::assertSame(['team' => $team, 'people' => null], $this->stored());

        $this->choose(null, ['CHOSENANNA']);
        $this->choose(null);
        self::assertSame(['team' => null, 'people' => null], $this->stored());
        self::assertNull($this->read());
    }

    public function testSomebodyNotOnOfferChangesNothing(): void
    {
        $stranger = $this->seedPlayer('Stranger', code: 'chosenstranger');
        $this->seedBaseline($stranger, 500, 3000);
        $this->choose(null, ['CHOSENANNA']);
        $before = $this->stored();

        foreach ([['CHOSENSTRANGER'], ['CHOSENANNA', 'CHOSENSTRANGER'], ['NOBODY'], ['A', 'B', 'C', 'D', 'E', 'F']] as $codes) {
            try {
                $this->choose(null, $codes);
                self::fail('Chosen: ' . implode(', ', $codes));
            } catch (HandlerFailedException $failed) {
                self::assertInstanceOf(CanNotChooseEstimatesPeople::class, $failed->getPrevious());
            }

            self::assertSame($before, $this->stored());
        }
    }

    public function testTheSamePeopleAsAPairOfTheirsAreThatPair(): void
    {
        $pair = $this->seedTeam([self::PLAYER, $this->anna]);
        $this->seedTime(self::PLAYER, PuzzleFixture::PUZZLE_500_01, 2400, TestClock::now()->modify('-3 days'), teamId: $pair);

        $this->choose(null, ['CHOSENANNA']);

        self::assertSame(['team' => $pair, 'people' => null], $this->stored());
    }

    public function testTheFirstResultTogetherMakesItTheRealPair(): void
    {
        $this->choose(null, ['CHOSENANNA']);

        $pair = $this->seedTeam([self::PLAYER, $this->anna], name: 'Night Owls');
        $this->connection()->executeStatement('UPDATE puzzling_team SET composition_key = :key WHERE id = :id', ['key' => TeamComposition::keyFromMemberKeys([self::PLAYER, $this->anna]), 'id' => $pair]);
        self::assertNull($this->read()?->teamId, 'a pair without a result is not one yet');

        $this->seedTime(self::PLAYER, PuzzleFixture::PUZZLE_500_01, 2400, TestClock::now()->modify('-3 days'), teamId: $pair);
        $lineUp = $this->read();
        self::assertSame([$pair, 'Night Owls', 1], [$lineUp?->teamId, $lineUp?->name, $lineUp?->resultsTogether]);
    }

    public function testSomebodyWhoTurnsPrivateLeadsBackToSoloUnlessTheyShareTheirProfile(): void
    {
        $this->choose(null, ['CHOSENANNA', 'CHOSENTOM']);
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => $this->anna]);
        self::assertNull($this->read());
        self::assertTrue($this->profile()->hasLineUps, 'the way back to "Just me" stays');

        $this->seedAllowList($this->anna, self::PLAYER);
        $lineUp = $this->read();
        self::assertNotNull($lineUp);
        self::assertSame(['Anna Chosen', 'Tom Chosen'], self::labels($lineUp));
    }

    public function testABlockEitherWayLeadsBackToSolo(): void
    {
        $this->choose(null, ['CHOSENANNA', 'CHOSENTOM']);

        foreach ([[self::PLAYER, $this->anna], [$this->tom, self::PLAYER]] as [$blocker, $blocked]) {
            $this->seedBlock($blocker, $blocked);
            self::assertNull($this->read());
            $this->connection()->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker AND blocked_id = :blocked', ['blocker' => $blocker, 'blocked' => $blocked]);
            self::assertNotNull($this->read());
        }
    }

    public function testADeletedAccountTakesTheWholeChoiceWithIt(): void
    {
        $this->choose(null, ['CHOSENANNA', 'CHOSENTOM']);

        $this->bus()->dispatch(new DeletePlayer($this->anna));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame(['team' => null, 'people' => null], $this->stored(), 'never a pair with Tom that nobody chose');
        self::assertNull($this->read());
    }

    public function testSomebodyMissingIsNeverASmallerGroup(): void
    {
        $this->choose(null, ['CHOSENANNA', 'CHOSENTOM']);
        $this->connection()->executeStatement('DELETE FROM player_baseline WHERE player_id = :id', ['id' => $this->anna]);
        $this->connection()->executeStatement('DELETE FROM player WHERE id = :id', ['id' => $this->anna]);

        self::assertNull($this->read());
    }

    /**
     * @param list<string> $codes
     */
    private function choose(null|string $teamId, array $codes = []): void
    {
        $this->bus()->dispatch(new ChangeEstimatesLineUp(self::PLAYER, $teamId, $codes));
    }

    private function read(): null|LineUp
    {
        return $this->profile()->estimatesLineUp;
    }

    private function profile(): PlayerProfile
    {
        return self::getContainer()->get(GetPlayerProfile::class)->byUserId(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID);
    }

    /**
     * @return array{team: mixed, people: mixed}
     */
    private function stored(): array
    {
        $row = $this->connection()->fetchAssociative('SELECT estimates_line_up_team_id AS team, estimates_line_up_people AS people FROM player WHERE id = :id', ['id' => self::PLAYER]);
        self::assertIsArray($row);
        $people = is_string($row['people']) ? json_decode($row['people'], true) : null;

        return ['team' => $row['team'], 'people' => is_array($people) ? ['player_ids' => $people['player_ids'] ?? null, 'team_key' => $people['team_key'] ?? null] : null];
    }

    /**
     * @return list<string>
     */
    private static function labels(LineUp $lineUp): array
    {
        return array_map(static fn (LineUpMember $member): string => $member->label, $lineUp->members);
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
