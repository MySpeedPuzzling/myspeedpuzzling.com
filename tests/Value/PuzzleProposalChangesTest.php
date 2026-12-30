<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\ProposedPicturePlace;
use SpeedPuzzling\Web\Value\PuzzleProposalChanges;
use SpeedPuzzling\Web\Value\PuzzleProposalField;

/**
 * What of a suggestion waits for a moderator already (alreadyWaiting()) - the puzzle has 500 pieces, the code
 * 4005555011897 and the brand code RB-1.
 */
final class PuzzleProposalChangesTest extends TestCase
{
    /**
     * @return iterable<string, array{PuzzleProposalChanges, list<PuzzleProposalChanges>, list<PuzzleProposalField>}>
     */
    public static function suggestions(): iterable
    {
        yield 'the same number of pieces' => [self::changes(pieces: 1500), [self::changes(pieces: 1500)], [PuzzleProposalField::PiecesCount]];
        yield 'another number of pieces' => [self::changes(pieces: 2000), [self::changes(pieces: 1500)], []];
        yield 'the same value, among several waiting' => [self::changes(pieces: 2000), [self::changes(pieces: 1500), self::changes(pieces: 2000)], [PuzzleProposalField::PiecesCount]];
        yield 'one of two fields' => [self::changes(pieces: 1500, brandCodes: 'RB-1, RB-2'), [self::changes(pieces: 1500)], [PuzzleProposalField::PiecesCount]];
        yield 'a waiting request that leaves the field alone' => [self::changes(pieces: 1500), [self::changes(ean: '')], []];

        yield 'the same code' => [self::changes(ean: '4005555011897, 4005556123452'), [self::changes(ean: '4005555011897, 4005556123452')], [PuzzleProposalField::Ean]];
        yield 'the same code, filed before the puzzle had one' => [
            self::changes(ean: '4005555011897, 4005556123452'),
            [self::changes(ean: '4005556123452', originalEan: null)],
            [PuzzleProposalField::Ean],
        ];
        yield 'two codes, each waiting in another request' => [
            self::changes(ean: '4005555011897, 4005556123452, 4005556777761'),
            [self::changes(ean: '4005555011897, 4005556123452'), self::changes(ean: '4005555011897, 4005556777761')],
            [PuzzleProposalField::Ean],
        ];
        yield 'one new code beside a waiting one' => [
            self::changes(ean: '4005555011897, 4005556123452, 4005556777761'),
            [self::changes(ean: '4005555011897, 4005556123452')],
            [],
        ];
        yield 'the waiting code instead of the old one' => [self::changes(ean: '4005556123452'), [self::changes(ean: '4005555011897, 4005556123452')], []];
        yield 'the same brand code taken away' => [self::changes(brandCodes: ''), [self::changes(brandCodes: '')], [PuzzleProposalField::IdentificationNumber]];

        // Never the same: nobody compares two photos
        yield 'a photo' => [self::changes(image: ''), [self::changes(image: 'proposal-1.jpg')], []];
        yield 'a photo of the box' => [self::changes(image: '', place: ProposedPicturePlace::Box), [self::changes(image: 'proposal-1.jpg', place: ProposedPicturePlace::Box)], []];

        yield 'the same other name' => [self::changes(names: [new PuzzleName('Jardín', 'es')]), [self::changes(names: [new PuzzleName('Jardín', 'es')])], [PuzzleProposalField::AlternativeNames]];
        yield 'the same name in another language' => [self::changes(names: [new PuzzleName('Jardín', 'es')]), [self::changes(names: [new PuzzleName('Jardín', 'pt')])], []];
        yield 'the box picture is wrong' => [self::changes(boxWrong: true), [self::changes(boxWrong: true)], [PuzzleProposalField::BoxImageWrong]];
        // The names belong together: with one of them new, all of them are sent
        yield 'the same other name with a new main title' => [
            self::changes(name: 'The garden', names: [new PuzzleName('Jardín', 'es')], pieces: 1500),
            [self::changes(names: [new PuzzleName('Jardín', 'es')], pieces: 1500)],
            [PuzzleProposalField::PiecesCount],
        ];
    }

    /**
     * @param list<PuzzleProposalChanges> $waiting
     * @param list<PuzzleProposalField> $expected
     */
    #[DataProvider('suggestions')]
    public function testWhatWaitsAlready(PuzzleProposalChanges $suggested, array $waiting, array $expected): void
    {
        self::assertSame($expected, $suggested->alreadyWaiting($waiting));
    }

    public function testAPictureIsTheOneItIsMeantToBeAndNeverBoth(): void
    {
        self::assertSame([PuzzleProposalField::Image], self::changes(image: 'proposal-1.jpg')->changedFields());
        self::assertSame([PuzzleProposalField::BoxImage], self::changes(image: 'proposal-1.jpg', place: ProposedPicturePlace::Box)->changedFields());
        self::assertSame(ProposedPicturePlace::Main, ProposedPicturePlace::fromStored(null), 'every row of before');
    }

    /**
     * @param null|list<PuzzleName> $names
     */
    private static function changes(
        null|string $name = null,
        null|int $pieces = null,
        null|string $ean = null,
        null|string $originalEan = '4005555011897',
        null|string $brandCodes = null,
        null|string $image = null,
        null|array $names = null,
        ProposedPicturePlace $place = ProposedPicturePlace::Main,
        bool $boxWrong = false,
    ): PuzzleProposalChanges {
        return new PuzzleProposalChanges(
            proposedName: $name ?? 'Garden',
            originalName: 'Garden',
            proposedManufacturerId: null,
            originalManufacturerId: null,
            proposedPiecesCount: $pieces ?? 500,
            originalPiecesCount: 500,
            proposedEan: $ean,
            originalEan: $originalEan,
            proposedIdentificationNumber: $brandCodes,
            originalIdentificationNumber: 'RB-1',
            proposedImage: $image,
            proposedImagePlace: $place,
            saysBoxPictureWrong: $boxWrong,
            proposedAlternativeNames: $names !== null ? new PuzzleNames($names) : null,
            originalAlternativeNames: new PuzzleNames(),
            proposedNameLanguage: null,
            originalNameLanguage: null,
            proposedEanAbsent: null,
            originalEanAbsent: false,
            proposedArtists: null,
            originalArtists: null,
        );
    }
}
