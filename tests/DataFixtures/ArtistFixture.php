<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\DataFixtures;

use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\Persistence\ObjectManager;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Value\ArtistName;

/**
 * Made-up artists (docs/features/artists/README.md) - never real people: PUZZLE_4000 is by Clara Brushwood and Milo
 * Inkwell (in that order); Ondřej Paletka has no puzzle (the delete, the folding of accents).
 */
final class ArtistFixture extends Fixture implements DependentFixtureInterface
{
    public const string ARTIST_CLARA = '018d0080-0000-0000-0000-000000000001';
    public const string ARTIST_CLARA_NAME = 'Clara Brushwood';
    public const string ARTIST_CLARA_SLUG = 'clara-brushwood';
    public const string ARTIST_MILO = '018d0080-0000-0000-0000-000000000002';
    public const string ARTIST_MILO_NAME = 'Milo Inkwell';
    public const string ARTIST_ONDREJ = '018d0080-0000-0000-0000-000000000003';
    public const string ARTIST_ONDREJ_NAME = 'Ondřej Paletka';

    public function load(ObjectManager $manager): void
    {
        $addedBy = $this->getReference(PlayerFixture::PLAYER_ADMIN, Player::class);

        $clara = $this->createArtist(self::ARTIST_CLARA, self::ARTIST_CLARA_NAME, self::ARTIST_CLARA_SLUG, $addedBy);
        $milo = $this->createArtist(self::ARTIST_MILO, self::ARTIST_MILO_NAME, 'milo-inkwell', $addedBy);
        $ondrej = $this->createArtist(self::ARTIST_ONDREJ, self::ARTIST_ONDREJ_NAME, 'ondrej-paletka', null);

        foreach ([$clara, $milo, $ondrej] as $artist) {
            $manager->persist($artist);
            $this->addReference($artist->id->toString(), $artist);
        }

        $puzzle = $this->getReference(PuzzleFixture::PUZZLE_4000, Puzzle::class);
        $puzzle->changeArtists([$clara, $milo]);

        $manager->flush();
    }

    public function getDependencies(): array
    {
        return [
            PlayerFixture::class,
            PuzzleFixture::class,
        ];
    }

    private function createArtist(string $id, string $name, string $slug, null|Player $addedBy): Artist
    {
        $createdAt = new DateTimeImmutable('2026-11-01 10:00:00');

        return new Artist(
            id: Uuid::fromString($id),
            name: $name,
            nameKey: ArtistName::key($name),
            slug: $slug,
            createdAt: $createdAt,
            updatedAt: $createdAt,
            addedByPlayer: $addedBy,
        );
    }
}
