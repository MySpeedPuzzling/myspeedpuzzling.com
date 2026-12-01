<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistSlugRedirect;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Services\ArtistResolver;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\ArtistName;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ArtistResolverTest extends KernelTestCase
{
    private ArtistResolver $resolver;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resolver = self::getContainer()->get(ArtistResolver::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testATypedNameFindsTheArtistWhoseFoldedNameIsTheSame(): void
    {
        $artists = $this->resolver->resolve(
            ArtistChoices::fromSubmitted(['new:  ondrej   PALETKA ', 'Clara brushwood']),
            null,
            TestClock::now(),
        );

        self::assertSame(
            [ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_CLARA],
            array_map(static fn (Artist $artist): string => $artist->id->toString(), $artists),
        );
        self::assertSame(3, $this->artistCount());
    }

    public function testAnIdIsThatArtistAndTheOrderIsKept(): void
    {
        $artists = $this->resolver->resolve(
            ArtistChoices::fromSubmitted([ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO]),
            null,
            TestClock::now(),
        );

        self::assertSame(
            [ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_CLARA],
            array_map(static fn (Artist $artist): string => $artist->id->toString(), $artists),
        );
    }

    public function testANewNameBecomesAnArtistWithAFreshSlug(): void
    {
        $artists = $this->resolver->resolve(ArtistChoices::fromSubmitted(['new:Hana  Watercolour']), null, TestClock::now());

        self::assertCount(1, $artists);
        self::assertSame('Hana Watercolour', $artists[0]->name);
        self::assertSame('hana watercolour', $artists[0]->nameKey);
        self::assertSame('hana-watercolour', $artists[0]->slug);

        $this->entityManager->flush();
        self::assertSame(4, $this->artistCount());
    }

    public function testTwoNewNamesFoldingTheSameAreOneArtistAndASlugTakenGetsASuffix(): void
    {
        $artists = $this->resolver->resolve(
            ArtistChoices::fromSubmitted(['new:Zoë Pencil', 'new:zoe pencil', 'new:Clara-Brushwood!']),
            null,
            TestClock::now(),
        );

        self::assertCount(2, $artists);
        self::assertSame('Zoë Pencil', $artists[0]->name);
        self::assertSame('zoe-pencil', $artists[0]->slug);
        // Folds to another key than Clara Brushwood ("-" and "!" stay), slugs the same - the next free slug
        self::assertSame('clara-brushwood-2', $artists[1]->slug);

        $this->entityManager->flush();
        self::assertSame(5, $this->artistCount());
    }

    public function testASlugOfARenamedArtistIsNeverHandedOutAgain(): void
    {
        $this->entityManager->persist(new ArtistSlugRedirect(
            'paula-sketch',
            $this->entityManager->find(Artist::class, ArtistFixture::ARTIST_MILO) ?? throw new \LogicException(),
            TestClock::now(),
        ));
        $this->entityManager->flush();

        $artists = $this->resolver->resolve(ArtistChoices::fromSubmitted(['new:Paula Sketch']), null, TestClock::now());

        self::assertSame('paula-sketch-2', $artists[0]->slug);
    }

    public function testMoreThanFiveArtistsAreRefusedBeforeAnythingIsCreated(): void
    {
        try {
            $this->resolver->assertResolvable(ArtistChoices::fromSubmitted(['new:A1', 'new:A2', 'new:A3', 'new:A4', 'new:A5', 'new:A6']));
            self::fail('Six artists were accepted.');
        } catch (InvalidPuzzleValues) {
        }

        $this->entityManager->flush();
        self::assertSame(3, $this->artistCount());
    }

    public function testAnIdOfNoArtistIsRefusedNeverCreated(): void
    {
        $this->expectException(InvalidPuzzleValues::class);

        $this->resolver->assertResolvable(ArtistChoices::fromSubmitted(['018d0080-0000-0000-0000-0000000000ff']));
    }

    public function testANameTooLongIsRefused(): void
    {
        $this->expectException(InvalidPuzzleValues::class);

        $this->resolver->assertResolvable(ArtistChoices::fromSubmitted(['new:' . str_repeat('a', Artist::MAX_NAME_LENGTH + 1)]));
    }

    public function testEmptyAndSignOnlyNamesAreDropped(): void
    {
        $choices = ArtistChoices::fromSubmitted(['', '   ', 'new:', "new:\u{200B}", 'Clara Brushwood']);

        self::assertSame(['new:Clara Brushwood'], $choices->toSubmitted());
        self::assertSame('ondrej paletka', ArtistName::key("  Ondřej \t Paletka "));
    }

    private function artistCount(): int
    {
        $count = $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM artist');
        self::assertIsNumeric($count);

        return (int) $count;
    }
}
