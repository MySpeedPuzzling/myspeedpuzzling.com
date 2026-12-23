<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetPlayerBestSoloTimes;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetScannedBarcodeMeaning;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\PuzzleInBox;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\ScannedBoxes;
use SpeedPuzzling\Web\Results\ScannedBoxTile;
use SpeedPuzzling\Web\Results\ScannedBoxChoice;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The boxes a barcode scanned in the add form is printed on (docs/features/multi-box/README.md "The add form"), as the
 * form's script draws them. Beside the lookup: switched off or failed, the scan answers as if there were no boxes.
 */
readonly final class ScannedBoxesForForm
{
    public function __construct(
        private GetScannedBarcodeMeaning $getScannedBarcodeMeaning,
        private GetPuzzleOverview $getPuzzleOverview,
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private GetPlayerBestSoloTimes $getPlayerBestSoloTimes,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private PuzzlingTimeFormatter $timeFormatter,
        private ImageThumbnailTwigExtension $imageThumbnail,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
        #[Autowire(param: 'boxesInAddForm')]
        private bool $enabled,
    ) {
    }

    /**
     * @param list<PuzzleOverview> $found What the catalogue has under the barcode
     */
    public function of(string $ean, array $found): ScannedBoxes
    {
        if ($this->enabled === false) {
            return new ScannedBoxes($found);
        }

        try {
            $meaning = $this->getScannedBarcodeMeaning->of($ean, $found);

            if ($meaning->boxes === []) {
                return new ScannedBoxes($found, toldApart: $meaning->toldApart);
            }

            $ids = [];

            foreach ($meaning->boxes as $box) {
                $ids = [...$ids, ...$box->puzzleIds(), ...array_map(static fn (PuzzleInBox $whole): string => $whole->puzzleId, $box->wholes)];
            }

            // A puzzle of the box may have no barcode in the catalogue: the scan did not find it, the box does
            $overviews = $this->getPuzzleOverview->byIds($ids);
            $puzzles = [];

            foreach ($ids as $id) {
                if (isset($overviews[$id])) {
                    $puzzles[$id] = $overviews[$id];
                }
            }

            foreach ($meaning->singles as $single) {
                $puzzles[$single->puzzleId] = $single;
            }

            $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;
            $statuses = $this->getUserPuzzleStatuses->byPlayerId($playerId);
            $times = $playerId === null ? [] : $this->getPlayerBestSoloTimes->forPuzzles($playerId, $ids);
            $tile = fn (PuzzleInBox $puzzle): ScannedBoxTile => new ScannedBoxTile(
                id: $puzzle->puzzleId,
                name: $puzzle->puzzleName,
                label: $puzzle->label,
                number: $puzzle->tileText(),
                image: $puzzle->puzzleImage === null ? null : $this->imageThumbnail->thumbnailUrl($puzzle->puzzleImage, 'puzzle_small'),
                solved: $statuses->isSolved($puzzle->puzzleId),
                time: isset($times[$puzzle->puzzleId]) ? $this->timeFormatter->formatTime($times[$puzzle->puzzleId]) : null,
            );
            $boxes = [];

            foreach ($meaning->boxes as $box) {
                $boxes[] = new ScannedBoxChoice(
                    id: $box->boxId,
                    name: $box->name,
                    count: $this->translator->trans('puzzle_box.count', ['%count%' => $box->count()]),
                    pictures: $box->showsPictures(),
                    puzzles: array_map($tile, $box->puzzles),
                    wholes: array_map($tile, $box->wholes),
                );
            }

            return new ScannedBoxes(array_values($puzzles), $boxes);
        } catch (\Throwable $exception) {
            $this->logger->warning('The boxes of a scanned barcode could not be read - the add form shows the puzzles alone', [
                'exception' => $exception,
            ]);

            return new ScannedBoxes($found);
        }
    }
}
