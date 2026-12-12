<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIdTaken;
use SpeedPuzzling\Web\Message\AddPuzzle;
use SpeedPuzzling\Web\Query\IsPuzzleInUse;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Services\ManufacturerResolver;
use SpeedPuzzling\Web\Services\PuzzleImageNamer;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class AddPuzzleHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlayerRepository $playerRepository,
        private ManufacturerResolver $manufacturerResolver,
        private Filesystem $filesystem,
        private ImageOptimizer $imageOptimizer,
        private PuzzleImageNamer $puzzleImageNamer,
        private PuzzleRepository $puzzleRepository,
        private IsPuzzleInUse $isPuzzleInUse,
        private IdLock $idLock,
        private ClockInterface $clock,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private SecretPuzzleHides $secretPuzzleHides,
        private HiddenResultRepository $hiddenResultRepository,
    ) {
    }

    /**
     * @throws ManufacturerNotFound
     * @throws PuzzleIdTaken
     */
    public function __invoke(AddPuzzle $message): void
    {
        // First: a second request with the same id waits here until this one commits, then finds the puzzle below
        $this->idLock->lockUntilCommit($message->puzzleId);

        $player = $this->playerRepository->getByUserIdCreateIfNotExists($message->userId);

        // The add form sends the new puzzle's id along: a puzzle with it means the same form arrived again and
        // the puzzle is already there (docs/features/duplicate-results.md, Layer 1)
        $existingPuzzle = $this->puzzleRepository->findById($message->puzzleId);

        if ($existingPuzzle !== null) {
            // Created by this form with "Don't show this result yet" and the save refused since (docs/features/
            // hidden-results.md §18): the player's own unapproved puzzle that no round and no waiting hidden result
            // keeps, nothing uses it yet - the corrected form decides. With the switch still on it stays (or becomes)
            // secret under a secret file name; switched off it becomes the normal new puzzle the form now asks for
            if (
                $existingPuzzle->addedByUser?->id->equals($player->id) === true
                && $existingPuzzle->approved === false
                && ($message->keepSecret || $existingPuzzle->isHiddenAt($this->clock->now()))
                && $this->secretPuzzleHides->rowsOf($existingPuzzle) === []
                && $this->hiddenResultRepository->isPuzzleSecrecyKept($existingPuzzle->id->toString()) === false
            ) {
                if ($this->isPuzzleInUse->check($existingPuzzle->id->toString()) === false) {
                    $this->correct($existingPuzzle, $message, $player, secret: $message->keepSecret);

                    if ($message->keepSecret) {
                        $until = HiddenUntil::latestAllowed($this->clock->now())->modify('+1 day');
                        $existingPuzzle->keepSecretUntil($until, $until);
                    } else {
                        $existingPuzzle->stopKeepingSecretForRefusedHiddenResult();
                    }
                }

                return;
            }

            // Somebody else's puzzle - or a secret competition puzzle, even the player's own: its record changes only
            // through PuzzleRecordUpdater (admins), and a corrected photo would get a guessable name
            if (
                $existingPuzzle->addedByUser?->id->equals($player->id) !== true
                || $this->isPuzzleKeptSecret->byId($existingPuzzle->id->toString())
            ) {
                throw new PuzzleIdTaken();
            }

            // The result saved with it was refused (e.g. a mistyped piece count made the time impossible), so the
            // form came back with what the player corrected. Once anything uses the puzzle it stays as it is
            if ($existingPuzzle->approved === false && $this->isPuzzleInUse->check($existingPuzzle->id->toString()) === false) {
                $this->correct($existingPuzzle, $message, $player);
            }

            return;
        }

        $now = $this->clock->now();
        $manufacturer = $this->manufacturerResolver->resolve($message->brand, $player, $now);
        [$puzzlePhotoPath, $puzzleImageRatio, $uploadMetadata] = $this->storePhoto($message, $manufacturer, $message->keepSecret);

        $puzzle = new Puzzle(
            $message->puzzleId,
            $message->piecesCount,
            $message->puzzleName,
            approved: false,
            image: $puzzlePhotoPath,
            imageRatio: $puzzleImageRatio,
            manufacturer: $manufacturer,
            alternativeNames: $message->alternativeNames,
            addedByUser: $player,
            addedAt: $now,
            brandCodes: $message->brandCodes,
            eans: $message->eans,
            imageUploadMetadata: $uploadMetadata,
        );

        // Secret from its first moment (docs/features/hidden-results.md §18): an orphan - the hidden save refused after
        // this - comes out by itself after the longest wait a hidden result may have, never earlier; the save moves
        // the dates to the far future while its row owns the puzzle
        if ($message->keepSecret) {
            $until = HiddenUntil::latestAllowed($now)->modify('+1 day');
            $puzzle->keepSecretUntil($until, $until);
        }

        $this->entityManager->persist($puzzle);
    }

    /**
     * @throws ManufacturerNotFound
     */
    private function correct(Puzzle $puzzle, AddPuzzle $message, Player $player, bool $secret = false): void
    {
        $now = $this->clock->now();

        // The brand typed again finds the one this form created the first time - not a second new brand
        $manufacturer = $this->manufacturerResolver->resolve($message->brand, $player, $now);

        [$puzzlePhotoPath, $puzzleImageRatio, $uploadMetadata] = $this->storePhoto($message, $manufacturer, $secret);

        $puzzle->correctNewlyAdded(
            name: $message->puzzleName,
            alternativeNames: $message->alternativeNames,
            piecesCount: $message->piecesCount,
            manufacturer: $manufacturer,
            image: $puzzlePhotoPath,
            imageRatio: $puzzleImageRatio,
            eans: $message->eans,
            brandCodes: $message->brandCodes,
            now: $now,
            imageUploadMetadata: $uploadMetadata,
        );
    }

    /**
     * @return array{string, float, null|UploadedImageMetadata}
     */
    private function storePhoto(AddPuzzle $message, Manufacturer $manufacturer, bool $secret = false): array
    {
        $extension = $message->puzzlePhoto->guessExtension() ?? 'jpg';
        // A secret puzzle's picture must not be found by guessing its file name from the public name and id
        $puzzlePhotoPath = $secret
            ? $this->puzzleImageNamer->secretFilename($extension)
            : $this->puzzleImageNamer->generateFilename(
                $manufacturer->name,
                $message->puzzleName,
                $message->piecesCount,
                $message->puzzleId->toString(),
                $extension,
            );

        // The browser's reading of a photo it shrank (no EXIF left in the file) - docs/features/upload-image-metadata.md
        $uploadMetadata = UploadedImageMetadata::preferring(
            $this->imageOptimizer->optimize($message->puzzlePhoto->getPathname()),
            $message->puzzlePhotoBrowserMetadata,
        );
        $puzzleImageRatio = $this->imageOptimizer->getImageRatio($message->puzzlePhoto->getPathname());

        // Stream is better because it is memory safe
        $stream = fopen($message->puzzlePhoto->getPathname(), 'rb');
        $this->filesystem->writeStream($puzzlePhotoPath, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        return [$puzzlePhotoPath, $puzzleImageRatio, $uploadMetadata];
    }
}
