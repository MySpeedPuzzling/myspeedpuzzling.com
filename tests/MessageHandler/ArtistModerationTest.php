<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistSlugRedirect;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Message\DeleteArtist;
use SpeedPuzzling\Web\Message\EditPuzzle;
use SpeedPuzzling\Web\Message\MergeArtists;
use SpeedPuzzling\Web\Message\RenameArtist;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The moderators' artist tools (docs/features/artists/README.md "Moderator tools"): rename, merge, delete.
 */
final class ArtistModerationTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testARenameMovesTheSlugAndTheOldOneRedirects(): void
    {
        $this->messageBus->dispatch(new RenameArtist(ArtistFixture::ARTIST_CLARA, '  Clara   Brushwood-Lee ', PlayerFixture::PLAYER_ADMIN));

        $artist = $this->artist(ArtistFixture::ARTIST_CLARA);
        self::assertSame('Clara Brushwood-Lee', $artist->name);
        self::assertSame('clara brushwood-lee', $artist->nameKey);
        self::assertSame('clara-brushwood-lee', $artist->slug);
        self::assertSame(ArtistFixture::ARTIST_CLARA, $this->redirect(ArtistFixture::ARTIST_CLARA_SLUG)?->artist->id->toString());

        $decision = $this->decision(PuzzleModerationAction::ArtistRenamed);
        self::assertSame(['Clara Brushwood', 'Clara Brushwood-Lee'], [$decision->details['previousName'] ?? null, $decision->details['name'] ?? null]);
        self::assertNull($decision->puzzleId);

        // Renamed back: the old slug is the artist's own again, the other one redirects
        $this->messageBus->dispatch(new RenameArtist(ArtistFixture::ARTIST_CLARA, 'Clara Brushwood', PlayerFixture::PLAYER_ADMIN));

        $artist = $this->artist(ArtistFixture::ARTIST_CLARA);
        self::assertSame(ArtistFixture::ARTIST_CLARA_SLUG, $artist->slug);
        self::assertNull($this->redirect(ArtistFixture::ARTIST_CLARA_SLUG));
        self::assertNotNull($this->redirect('clara-brushwood-lee'));
    }

    public function testARenameToAnotherArtistsNameIsRefused(): void
    {
        $this->expectException(InvalidArtistChange::class);

        $this->messageBus->dispatch(new RenameArtist(ArtistFixture::ARTIST_ONDREJ, 'MILO  inkwell', PlayerFixture::PLAYER_ADMIN));
    }

    public function testAChangeOfLetterCaseKeepsTheSlug(): void
    {
        $this->messageBus->dispatch(new RenameArtist(ArtistFixture::ARTIST_MILO, 'Milo INKWELL', PlayerFixture::PLAYER_ADMIN));

        $artist = $this->artist(ArtistFixture::ARTIST_MILO);
        self::assertSame('Milo INKWELL', $artist->name);
        self::assertSame('milo-inkwell', $artist->slug);
        self::assertNull($this->redirect('milo-inkwell'));
    }

    public function testAMergeMovesThePuzzlesAndRedirectsTheSlug(): void
    {
        // PUZZLE_500_01 has Ondřej only, PUZZLE_4000 has Clara + Milo
        $this->giveArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_ONDREJ]);

        $this->merge(ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_CLARA);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Artist::class, ArtistFixture::ARTIST_ONDREJ));
        self::assertSame([ArtistFixture::ARTIST_CLARA], $this->puzzle(PuzzleFixture::PUZZLE_500_01)->artistIds());
        self::assertSame(ArtistFixture::ARTIST_CLARA, $this->redirect('ondrej-paletka')?->artist->id->toString());

        $decision = $this->decision(PuzzleModerationAction::ArtistMerged);
        self::assertSame(1, $decision->details['movedPuzzles'] ?? null);
        self::assertSame(ArtistFixture::ARTIST_ONDREJ_NAME, $decision->details['mergedArtistName'] ?? null);
    }

    public function testAMergeIntoAnArtistThePuzzleHasAlreadyKeepsItOnce(): void
    {
        // PUZZLE_4000 has [Clara, Milo] - Clara merged into Milo leaves Milo, once
        $this->merge(ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO);

        $this->entityManager->clear();
        self::assertSame([ArtistFixture::ARTIST_MILO], $this->puzzle(PuzzleFixture::PUZZLE_4000)->artistIds());
        self::assertSame(ArtistFixture::ARTIST_MILO, $this->redirect(ArtistFixture::ARTIST_CLARA_SLUG)?->artist->id->toString());
    }

    public function testRedirectsOfAMergedArtistPointStraightAtTheSurvivor(): void
    {
        $this->messageBus->dispatch(new RenameArtist(ArtistFixture::ARTIST_ONDREJ, 'Ondrej Paletka Jr', PlayerFixture::PLAYER_ADMIN));
        $this->merge(ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_MILO);

        $this->entityManager->clear();
        self::assertSame(ArtistFixture::ARTIST_MILO, $this->redirect('ondrej-paletka')?->artist->id->toString());
        self::assertSame(ArtistFixture::ARTIST_MILO, $this->redirect('ondrej-paletka-jr')?->artist->id->toString());
    }

    public function testAnArtistCannotBeMergedIntoItself(): void
    {
        $this->expectException(InvalidArtistChange::class);

        $this->merge(ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_MILO);
    }

    public function testAMergeRefusesAPuzzleWhoseLockItDoesNotHold(): void
    {
        // Asked for before PUZZLE_4000 had Clara: no lock of that puzzle - refused, nothing changed
        try {
            $this->messageBus->dispatch(new MergeArtists(ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_ONDREJ, PlayerFixture::PLAYER_ADMIN, puzzleIds: []));
            self::fail('A merge changed a puzzle it held no lock of.');
        } catch (InvalidArtistChange) {
        }

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(Artist::class, ArtistFixture::ARTIST_CLARA));
        self::assertSame([ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO], $this->puzzle(PuzzleFixture::PUZZLE_4000)->artistIds());
    }

    public function testAMergeHoldsTheLockOfEveryPuzzleItChanges(): void
    {
        $message = new MergeArtists(ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_ONDREJ, PlayerFixture::PLAYER_ADMIN, puzzleIds: [PuzzleFixture::PUZZLE_4000]);

        self::assertSame(ArtistName::LOCK_KEY, $message->lockKey());
        self::assertSame([PuzzleRecordVersion::lockKey(PuzzleFixture::PUZZLE_4000)], $message->moreLockKeys());
    }

    public function testAnArtistWithoutPuzzlesIsDeleted(): void
    {
        $this->messageBus->dispatch(new DeleteArtist(ArtistFixture::ARTIST_ONDREJ, PlayerFixture::PLAYER_ADMIN));

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(Artist::class, ArtistFixture::ARTIST_ONDREJ));
        self::assertSame(ArtistFixture::ARTIST_ONDREJ_NAME, $this->decision(PuzzleModerationAction::ArtistDeleted)->details['artistName'] ?? null);
    }

    public function testAnArtistWithPuzzlesIsNotDeleted(): void
    {
        try {
            $this->messageBus->dispatch(new DeleteArtist(ArtistFixture::ARTIST_CLARA, PlayerFixture::PLAYER_ADMIN));
            self::fail('An artist with puzzles was deleted.');
        } catch (InvalidArtistChange) {
        }

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(Artist::class, ArtistFixture::ARTIST_CLARA));
    }

    private function merge(string $artistId, string $intoArtistId): void
    {
        $this->messageBus->dispatch(new MergeArtists(
            $artistId,
            $intoArtistId,
            PlayerFixture::PLAYER_ADMIN,
            puzzleIds: self::getContainer()->get(GetArtists::class)->puzzleIdsOf($artistId),
        ));
    }

    /**
     * @param list<string> $artistIds
     */
    private function giveArtists(string $puzzleId, array $artistIds): void
    {
        $puzzle = $this->puzzle($puzzleId);

        $this->messageBus->dispatch(new EditPuzzle(
            puzzleId: $puzzleId,
            editorId: PlayerFixture::PLAYER_ADMIN,
            values: new PuzzleRecordValues(
                name: $puzzle->name,
                nameLanguage: $puzzle->nameLanguage,
                alternativeNames: $puzzle->alternativeNames(),
                manufacturerId: $puzzle->manufacturer?->id->toString(),
                piecesCount: $puzzle->piecesCount,
                eans: $puzzle->eans(),
                brandCodes: $puzzle->brandCodes(),
                artists: ArtistChoices::fromSubmitted($artistIds),
            ),
        ));
    }

    private function puzzle(string $puzzleId): Puzzle
    {
        return self::getContainer()->get(PuzzleRepository::class)->get($puzzleId);
    }

    private function artist(string $artistId): Artist
    {
        $this->entityManager->clear();

        return $this->entityManager->find(Artist::class, $artistId) ?? throw new \LogicException('No such artist.');
    }

    private function redirect(string $slug): null|ArtistSlugRedirect
    {
        $this->entityManager->clear();

        return $this->entityManager->find(ArtistSlugRedirect::class, $slug);
    }

    private function decision(PuzzleModerationAction $action): PuzzleModerationDecision
    {
        $decisions = $this->entityManager->getRepository(PuzzleModerationDecision::class)->findBy(['action' => $action], ['decidedAt' => 'DESC']);
        self::assertCount(1, $decisions);
        self::assertIsArray($decisions[0]->details);

        return $decisions[0];
    }
}
