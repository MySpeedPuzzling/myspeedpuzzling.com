<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetResultStoryFacts;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The story card leaves the site as an image (docs/features/home-feed/phase-3-reactions-share.md "The story share
 * card"): a pair/team member is named on it only while public by their OWN setting - whoever is looking, nobody's allow
 * list decides what is drawn into a picture that travels.
 */
final class GetResultStoryFactsTest extends KernelTestCase
{
    // PLAYER_REGULAR's pair time with PLAYER_PRIVATE (Jane Smith)
    private const string PAIR_TIME = PuzzleSolvingTimeFixture::TIME_12;
    private const string MEMBER_NAME = 'Jane Smith';

    public function testAPrivatePairMemberIsNeverNamedOnTheCard(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $query = self::getContainer()->get(GetResultStoryFacts::class);

        // Control: the member public - named
        $connection->executeStatement('UPDATE player SET is_private = false WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        $facts = $query->byTimeId(self::PAIR_TIME);
        self::assertNotNull($facts);
        self::assertSame([self::MEMBER_NAME], $facts->withNames, 'A public member is not named - it is no canary.');

        $connection->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_PRIVATE]);
        $facts = $query->byTimeId(self::PAIR_TIME);
        self::assertNotNull($facts);
        self::assertSame([], $facts->withNames);
        $drawn = json_encode(get_object_vars($facts), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::MEMBER_NAME, $drawn);
        self::assertStringNotContainsStringIgnoringCase('player2', $drawn);
    }

    public function testOnlyAPublicPlayersAddressIsOnTheCard(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $query = self::getContainer()->get(GetResultStoryFacts::class);
        $address = static function () use ($query): null|string {
            $facts = $query->byTimeId(self::PAIR_TIME);
            self::assertNotNull($facts);

            return $facts->address;
        };
        $owner = $connection->fetchOne('SELECT player_id FROM puzzle_solving_time WHERE id = :id', ['id' => self::PAIR_TIME]);

        $connection->executeStatement("UPDATE player SET is_private = false, code = 'Simonka' WHERE id = :id", ['id' => $owner]);
        self::assertSame('myspeedpuzzling.com/@simonka', $address());

        // From before the rule of 3-8 letters and digits: the short link does not take it
        $connection->executeStatement("UPDATE player SET code = 'simonka-cz' WHERE id = :id", ['id' => $owner]);
        self::assertNull($address());

        $connection->executeStatement("UPDATE player SET is_private = true, code = 'simonka' WHERE id = :id", ['id' => $owner]);
        self::assertNull($address());
    }
}
