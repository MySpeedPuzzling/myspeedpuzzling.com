<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Message\SetNewPuzzleArtists;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The add form's artists of a new puzzle (docs/features/artists/README.md "P3") - applied only while the puzzle waits
 * for approval, is the player's own and has no artists yet; anything else is left as it is, without a word.
 */
final class SetNewPuzzleArtistsHandlerTest extends KernelTestCase
{
    private const string OWN_UNAPPROVED = PuzzleFixture::PUZZLE_UNAPPROVED;
    private const string ADDED_BY = PlayerFixture::PLAYER_REGULAR;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheArtistsOfTheOwnUnapprovedPuzzleAreSetInOrderAndANewNameBecomesAnArtist(): void
    {
        $this->messageBus->dispatch(new SetNewPuzzleArtists(self::OWN_UNAPPROVED, self::ADDED_BY, [
            ArtistFixture::ARTIST_MILO,
            'Hana Watercolour',
            'new:  clara   BRUSHWOOD ',
        ]));

        $names = $this->artistNames(self::OWN_UNAPPROVED);
        self::assertSame([ArtistFixture::ARTIST_MILO_NAME, 'Hana Watercolour', ArtistFixture::ARTIST_CLARA_NAME], $names);
        self::assertSame(
            self::ADDED_BY,
            $this->database->fetchOne("SELECT added_by_player_id FROM artist WHERE name = 'Hana Watercolour'"),
        );
    }

    public function testAnApprovedPuzzleIsLeftAsItIs(): void
    {
        // Added by the admin and approved
        $this->messageBus->dispatch(new SetNewPuzzleArtists(PuzzleFixture::PUZZLE_500_01, PlayerFixture::PLAYER_ADMIN, ['Hana Watercolour']));

        self::assertSame([], $this->artistNames(PuzzleFixture::PUZZLE_500_01));
        self::assertSame(0, $this->artistsNamed('Hana Watercolour'));
    }

    public function testSomebodyElsesPuzzleIsLeftAsItIs(): void
    {
        $this->messageBus->dispatch(new SetNewPuzzleArtists(self::OWN_UNAPPROVED, PlayerFixture::PLAYER_ADMIN, ['Hana Watercolour']));

        self::assertSame([], $this->artistNames(self::OWN_UNAPPROVED));
        self::assertSame(0, $this->artistsNamed('Hana Watercolour'));
    }

    public function testAPuzzleWithArtistsKeepsThem(): void
    {
        $this->messageBus->dispatch(new SetNewPuzzleArtists(self::OWN_UNAPPROVED, self::ADDED_BY, [ArtistFixture::ARTIST_CLARA]));

        // The same form again, or a crafted request with others
        $this->messageBus->dispatch(new SetNewPuzzleArtists(self::OWN_UNAPPROVED, self::ADDED_BY, [ArtistFixture::ARTIST_MILO, 'Hana Watercolour']));

        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME], $this->artistNames(self::OWN_UNAPPROVED));
        self::assertSame(0, $this->artistsNamed('Hana Watercolour'));
    }

    public function testMoreThanFiveArtistsAreRefusedQuietly(): void
    {
        $this->messageBus->dispatch(new SetNewPuzzleArtists(self::OWN_UNAPPROVED, self::ADDED_BY, ['One', 'Two', 'Three', 'Four', 'Five', 'Six']));

        self::assertSame([], $this->artistNames(self::OWN_UNAPPROVED));
        self::assertSame(0, $this->artistsNamed('One'));
    }

    public function testAnUnknownPuzzleOrNothingSentChangesNothing(): void
    {
        $this->messageBus->dispatch(new SetNewPuzzleArtists('018d0003-0000-0000-0000-00000000dead', self::ADDED_BY, ['Hana Watercolour']));
        $this->messageBus->dispatch(new SetNewPuzzleArtists(self::OWN_UNAPPROVED, self::ADDED_BY, ['', '   ', 'new:']));

        self::assertSame([], $this->artistNames(self::OWN_UNAPPROVED));
        self::assertSame(0, $this->artistsNamed('Hana Watercolour'));
    }

    public function testAnIdOfNoArtistIsRefusedBeforeAnythingIsCreated(): void
    {
        try {
            $this->messageBus->dispatch(new SetNewPuzzleArtists(self::OWN_UNAPPROVED, self::ADDED_BY, ['Hana Watercolour', '018d0080-0000-0000-0000-00000000dead']));
            self::fail('An id of no artist must be refused');
        } catch (InvalidPuzzleValues) {
            // Unwrapped by UnwrapHttpExceptionMiddleware - what AddFormArtists catches
        }

        self::assertSame([], $this->artistNames(self::OWN_UNAPPROVED));
        self::assertSame(0, $this->artistsNamed('Hana Watercolour'));
    }

    /**
     * @return list<string>
     */
    private function artistNames(string $puzzleId): array
    {
        /** @var list<string> $names */
        $names = $this->database->fetchFirstColumn(
            'SELECT artist.name FROM puzzle_artist JOIN artist ON artist.id = puzzle_artist.artist_id WHERE puzzle_artist.puzzle_id = :id ORDER BY puzzle_artist.position',
            ['id' => $puzzleId],
        );

        return $names;
    }

    private function artistsNamed(string $name): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM artist WHERE name = :name', ['name' => $name]);
        assert(is_int($count) || is_string($count));

        return (int) $count;
    }
}
