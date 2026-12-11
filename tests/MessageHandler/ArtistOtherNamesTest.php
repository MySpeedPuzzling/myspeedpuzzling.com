<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistSlugRedirect;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Exceptions\InvalidArtistChange;
use SpeedPuzzling\Web\Message\ChangeArtistOtherNames;
use SpeedPuzzling\Web\Message\MergeArtists;
use SpeedPuzzling\Web\Message\RenameArtist;
use SpeedPuzzling\Web\Query\GetArtistPages;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Services\ArtistResolver;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\ChangeRequestArtists;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An artist's other names (docs/features/artists/other-names.md): set by moderators, kept by merges and "Make main",
 * one person per name across artists, found by every search.
 */
final class ArtistOtherNamesTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testOtherNamesAreCleanedAndRecorded(): void
    {
        $this->setOtherNames(ArtistFixture::ARTIST_CLARA, ['  C.   Brushwood ', 'clara brushwood', 'c. brushwood', '', 'Klára Štětec']);

        $artist = $this->artist(ArtistFixture::ARTIST_CLARA);
        // The main name typed again and the same name twice are dropped
        self::assertSame(['C. Brushwood', 'Klára Štětec'], $artist->otherNames);
        self::assertSame("\nc. brushwood\nklara stetec\n", $artist->otherNameKeys);

        $decision = $this->decision(PuzzleModerationAction::ArtistOtherNamesChanged);
        self::assertSame(['C. Brushwood', 'Klára Štětec'], $decision->details['otherNames'] ?? null);
        self::assertNull($decision->puzzleId);

        $this->setOtherNames(ArtistFixture::ARTIST_CLARA, []);
        self::assertSame([], $this->artist(ArtistFixture::ARTIST_CLARA)->otherNames);
        self::assertSame('', $this->artist(ArtistFixture::ARTIST_CLARA)->otherNameKeys);
    }

    public function testAnotherArtistsNameIsRefusedAsAnOtherName(): void
    {
        $this->setOtherNames(ArtistFixture::ARTIST_MILO, ['M. Inkwell']);

        foreach (['milo INKWELL', 'm. inkwell'] as $name) {
            try {
                $this->setOtherNames(ArtistFixture::ARTIST_CLARA, ['Clara B.', $name]);
                self::fail(sprintf('"%s" became an other name of a second artist.', $name));
            } catch (InvalidArtistChange $exception) {
                self::assertStringContainsString(ArtistFixture::ARTIST_MILO_NAME, $exception->getMessage());
            }
        }

        self::assertSame([], $this->artist(ArtistFixture::ARTIST_CLARA)->otherNames);
    }

    public function testATypedOtherNameIsThatArtistNeverANewOne(): void
    {
        $this->setOtherNames(ArtistFixture::ARTIST_CLARA, ['Tom Shifter Wood']);

        $resolver = self::getContainer()->get(ArtistResolver::class);
        $artists = $resolver->resolve(ArtistChoices::fromSubmitted(['new:tom  shifter wood']), null, TestClock::now());

        self::assertSame([ArtistFixture::ARTIST_CLARA], array_map(static fn (Artist $artist): string => $artist->id->toString(), $artists));
        self::assertSame(ArtistFixture::ARTIST_CLARA, $resolver->findExisting('TOM SHIFTER WOOD')?->id->toString());
        // A proposal naming the artist by an other name is no change
        self::assertTrue(ChangeRequestArtists::fromArray([['id' => null, 'name' => 'Tom Shifter Wood']])->sameAs([$artists[0]]));
    }

    public function testEverySearchFindsTheArtistByAnOtherName(): void
    {
        $this->setOtherNames(ArtistFixture::ARTIST_CLARA, ['Tom Shifter Wood']);
        $getArtists = self::getContainer()->get(GetArtists::class);

        $picker = $getArtists->autocomplete('shifter');
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME], array_map(static fn ($option): string => $option->name, $picker));
        self::assertSame('Tom Shifter Wood', $picker[0]->matchedOtherName);
        self::assertSame(['Tom Shifter Wood'], $picker[0]->toJson()['otherNames']);

        // Found by the main name: nothing to say
        $byMainName = $getArtists->autocomplete('brushwood');
        self::assertCount(1, $byMainName);
        self::assertNull($byMainName[0]->matchedOtherName);

        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME], array_map(static fn ($option): string => $option->name, $getArtists->forFilter('shifter')));
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME], array_map(static fn ($option): string => $option->name, $getArtists->forModerators('shifter')));
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME], array_map(static fn ($entry): string => $entry->name, self::getContainer()->get(GetArtistPages::class)->directory('shifter')));

        // The puzzle text search finds the artist's puzzle by it
        self::assertSame(1, self::getContainer()->get(SearchPuzzle::class)->countByUserInput(null, 'shifter wood', PiecesRange::any(), null));

        // The lists' text filter and the profile's search lines carry it
        $batch = $getArtists->ofPuzzles([PuzzleFixture::PUZZLE_4000]);
        self::assertStringContainsString("tom shifter wood\n", $batch[PuzzleFixture::PUZZLE_4000]->searchLines());
    }

    public function testMakeMainSwapsTheNamesAndBackKeepsTheSlug(): void
    {
        $this->setOtherNames(ArtistFixture::ARTIST_CLARA, ['Clara B. Wood']);

        $this->rename(ArtistFixture::ARTIST_CLARA, 'Clara B. Wood');
        $artist = $this->artist(ArtistFixture::ARTIST_CLARA);
        self::assertSame('Clara B. Wood', $artist->name);
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME], $artist->otherNames);
        self::assertSame(ArtistFixture::ARTIST_CLARA, $this->redirect(ArtistFixture::ARTIST_CLARA_SLUG)?->artist->id->toString());

        $this->rename(ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_CLARA_NAME);
        $artist = $this->artist(ArtistFixture::ARTIST_CLARA);
        self::assertSame(ArtistFixture::ARTIST_CLARA_NAME, $artist->name);
        self::assertSame(['Clara B. Wood'], $artist->otherNames);
        self::assertSame(ArtistFixture::ARTIST_CLARA_SLUG, $artist->slug);
    }

    public function testARenameToAnotherArtistsOtherNameIsRefused(): void
    {
        $this->setOtherNames(ArtistFixture::ARTIST_MILO, ['M. Inkwell']);

        $this->expectException(InvalidArtistChange::class);

        $this->rename(ArtistFixture::ARTIST_ONDREJ, 'M. Inkwell');
    }

    public function testAMergeKeepsTheMergedArtistsNamesUnlessItWasATypo(): void
    {
        $this->setOtherNames(ArtistFixture::ARTIST_CLARA, ['C. Brushwood']);
        $this->merge(ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO, keepNames: true);

        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME, 'C. Brushwood'], $this->artist(ArtistFixture::ARTIST_MILO)->otherNames);

        $this->merge(ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_MILO, keepNames: false);

        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME, 'C. Brushwood'], $this->artist(ArtistFixture::ARTIST_MILO)->otherNames);
    }

    public function testTooManyOtherNamesAreRefused(): void
    {
        $this->expectException(InvalidArtistChange::class);

        $this->setOtherNames(ArtistFixture::ARTIST_CLARA, array_map(static fn (int $number): string => 'Name ' . $number, range(1, Artist::MAX_OTHER_NAMES + 1)));
    }

    /**
     * @param list<string> $names
     */
    private function setOtherNames(string $artistId, array $names): void
    {
        $this->messageBus->dispatch(new ChangeArtistOtherNames($artistId, $names, PlayerFixture::PLAYER_ADMIN));
        $this->entityManager->clear();
    }

    private function rename(string $artistId, string $name): void
    {
        $this->messageBus->dispatch(new RenameArtist($artistId, $name, PlayerFixture::PLAYER_ADMIN));
        $this->entityManager->clear();
    }

    private function merge(string $artistId, string $intoArtistId, bool $keepNames): void
    {
        $this->messageBus->dispatch(new MergeArtists(
            $artistId,
            $intoArtistId,
            PlayerFixture::PLAYER_ADMIN,
            puzzleIds: self::getContainer()->get(GetArtists::class)->puzzleIdsOf($artistId),
            keepNames: $keepNames,
        ));
        $this->entityManager->clear();
    }

    private function artist(string $artistId): Artist
    {
        $artist = $this->entityManager->find(Artist::class, $artistId);
        self::assertNotNull($artist);

        return $artist;
    }

    private function redirect(string $slug): null|ArtistSlugRedirect
    {
        return $this->entityManager->find(ArtistSlugRedirect::class, $slug);
    }

    private function decision(PuzzleModerationAction $action): PuzzleModerationDecision
    {
        $decision = $this->entityManager->getRepository(PuzzleModerationDecision::class)->findOneBy(['action' => $action], ['decidedAt' => 'DESC']);
        self::assertNotNull($decision);

        return $decision;
    }
}
