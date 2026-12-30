<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleBoxContent;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleNames;

/**
 * The rules of a box, the same for a new and a changed one (docs/features/multi-box/README.md "Rules"). Nothing is
 * changed here - a handler asks first and writes only what passed.
 */
readonly final class PuzzleBoxContents
{
    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
    ) {
    }

    /**
     * @param list<PuzzleBoxPlace> $places
     * @param null|int $puzzlesCount Null = as many as are given
     * @param null|list<null|string> $eans Null = the codes at least two of the puzzles share
     * @param null|PuzzleNames $alternativeNames Null = not asked, they stay as they are with the language
     *
     * @throws InvalidPuzzleBox
     * @throws PuzzleNotFound
     * @throws PuzzleIsStillSecret
     */
    public function check(string $name, array $places, null|int $puzzlesCount, null|array $eans, null|PuzzleNames $alternativeNames = null, null|string $nameLanguage = null): PuzzleBoxContent
    {
        $name = $this->checkedName($name);
        self::checkOtherNames($alternativeNames);
        $puzzles = $this->lockedPuzzles(array_map(static fn (PuzzleBoxPlace $place): string => $place->puzzleId, $places));
        $inside = PuzzleBoxPlace::countInside($places);

        self::checkLabels($places);
        $puzzlesCount ??= max(2, $inside);
        self::checkNumber($puzzlesCount);

        if ($puzzlesCount < $inside) {
            throw new InvalidPuzzleBox(sprintf('%d puzzles are listed but the box should hold only %d.', $inside, $puzzlesCount));
        }

        $eans = $eans === null ? self::sharedEans($puzzles) : EanList::fromInputs($eans);

        if ($eans->junk() !== []) {
            throw new InvalidPuzzleBox(sprintf('"%s" is not a barcode.', $eans->junk()[0]));
        }

        if ($eans->fitsColumn() === false) {
            throw new InvalidPuzzleBox('That is too many barcodes for one box.');
        }

        return new PuzzleBoxContent($name, $places, $puzzles, $puzzlesCount, $eans, $alternativeNames, $nameLanguage);
    }

    /**
     * @throws InvalidPuzzleBox
     */
    public function checkedName(string $name): string
    {
        $name = PuzzleNames::cleanName($name);

        if ($name === '') {
            throw new InvalidPuzzleBox('The box needs a name.');
        }

        if (mb_strlen($name) > PuzzleBox::NAME_MAX_LENGTH) {
            throw new InvalidPuzzleBox(sprintf('The name of the box is too long, %d characters at most.', PuzzleBox::NAME_MAX_LENGTH));
        }

        return $name;
    }

    /**
     * @throws InvalidPuzzleBox
     */
    public static function checkOtherNames(null|PuzzleNames $names): void
    {
        if ($names === null) {
            return;
        }

        if (count($names) > PuzzleNames::FORM_MAX_NAMES) {
            throw new InvalidPuzzleBox(sprintf('A box can have at most %d other names.', PuzzleNames::FORM_MAX_NAMES));
        }

        foreach ($names->all() as $name) {
            if (mb_strlen($name->name) > PuzzleBox::NAME_MAX_LENGTH) {
                throw new InvalidPuzzleBox(sprintf('A name of the box is too long, %d characters at most.', PuzzleBox::NAME_MAX_LENGTH));
            }
        }
    }

    /**
     * @param list<PuzzleBoxPlace> $places
     *
     * @throws InvalidPuzzleBox
     */
    public static function checkLabels(array $places): void
    {
        foreach ($places as $place) {
            if (mb_strlen($place->label ?? '') > PuzzleBoxItem::LABEL_MAX_LENGTH) {
                throw new InvalidPuzzleBox(sprintf('The label "%s" is too long, %d characters at most.', $place->label, PuzzleBoxItem::LABEL_MAX_LENGTH));
            }
        }
    }

    /**
     * @throws InvalidPuzzleBox
     */
    public static function checkNumber(int $puzzlesCount): void
    {
        if ($puzzlesCount < 2 || $puzzlesCount > PuzzleBox::MAX_PUZZLES) {
            throw new InvalidPuzzleBox(sprintf('A box holds 2 to %d puzzles.', PuzzleBox::MAX_PUZZLES));
        }
    }

    /**
     * A merge locks the puzzles it joins, its revert the one that stayed: whoever changes a box locks its puzzles first
     * and reads the box and its places after.
     *
     * @param list<string> $newPuzzleIds Puzzles about to come into the box
     */
    public function lock(PuzzleBox $box, array $newPuzzleIds = []): void
    {
        $this->puzzleRepository->findByIdsForUpdate([...$this->puzzleBoxRepository->puzzleIdsOf($box), ...$newPuzzleIds]);
        $this->puzzleBoxRepository->refresh($box);
    }

    /**
     * The puzzles with their rows locked, so none is merged away before the box is saved.
     *
     * @param list<string> $puzzleIds
     * @return array<string, Puzzle> By lower-case id
     *
     * @throws InvalidPuzzleBox a puzzle is named twice
     * @throws PuzzleNotFound
     * @throws PuzzleIsStillSecret
     */
    public function lockedPuzzles(array $puzzleIds): array
    {
        $puzzleIds = array_map(strtolower(...), $puzzleIds);

        if (count(array_unique($puzzleIds)) !== count($puzzleIds)) {
            throw new InvalidPuzzleBox('The same puzzle is listed twice.');
        }

        $puzzles = [];

        foreach ($this->puzzleRepository->findByIdsForUpdate($puzzleIds) as $puzzle) {
            $puzzles[strtolower($puzzle->id->toString())] = $puzzle;
        }

        if (count($puzzles) !== count($puzzleIds)) {
            throw new PuzzleNotFound();
        }

        // Like an approval, an edit or a merge: a puzzle a competition keeps secret waits for its reveal
        foreach ($puzzles as $puzzle) {
            if ($this->isPuzzleKeptSecret->byId($puzzle->id->toString())) {
                throw new PuzzleIsStillSecret($puzzle->id->toString());
            }
        }

        return $puzzles;
    }

    /**
     * A code only one of the puzzles has is its own - from when it was sold alone.
     *
     * @param array<string, Puzzle> $puzzles
     */
    private static function sharedEans(array $puzzles): EanList
    {
        $carriers = [];

        foreach ($puzzles as $puzzle) {
            foreach (EanList::fromStored($puzzle->ean)->codes() as $code) {
                // A numeric code becomes an int key
                $carriers[$code] = ($carriers[$code] ?? 0) + 1;
            }
        }

        return EanList::fromInputs(array_map(
            strval(...),
            array_keys(array_filter($carriers, static fn (int $count): bool => $count > 1)),
        ));
    }
}
