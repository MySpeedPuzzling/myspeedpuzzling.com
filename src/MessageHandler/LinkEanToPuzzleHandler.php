<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\EanAlreadyAssigned;
use SpeedPuzzling\Web\Exceptions\InvalidEan;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingSuggestions;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Query\FindPuzzlesByExactEan;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Value\Ean;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Linking policy (docs/features/multiscan/README.md §6):
 *  - puzzle has no code yet      → written immediately, plus an already-approved change request as the audit row
 *  - puzzle has a different code → nothing written, a pending change request proposes the union for a moderator
 *  - puzzle already carries it   → no-op
 *  - another puzzle carries it   → refused (hidden puzzles included; the user gets a generic message) - unless the player
 *                                  said the box is a different puzzle (`alsoOnOtherPuzzles`): then a pending change
 *                                  request proposes the shared code, never written at once (a wrong pick would send
 *                                  everybody's scans of that box to a chooser)
 *  - `proposeOnly`               → always a pending change request, whatever the puzzle or another one carries; nothing
 *                                  once as many of the player's suggestions wait as may (TooManyWaitingSuggestions)
 *  - to be proposed, but the code waits for a moderator already → nothing more is filed, whoever suggested it
 */
#[AsMessageHandler]
readonly final class LinkEanToPuzzleHandler
{
    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private PuzzleChangeRequestRepository $puzzleChangeRequestRepository,
        private FindPuzzlesByExactEan $findPuzzlesByExactEan,
        private ClockInterface $clock,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws InvalidEan
     * @throws EanAlreadyAssigned
     * @throws PuzzleNotFound
     * @throws PlayerNotFound
     */
    public function __invoke(LinkEanToPuzzle $message): void
    {
        $ean = Ean::from($message->ean);

        // The rule of every form (EanList::invalidCodes()): the Ravensburger misread keeps a valid check digit
        if (EanList::isAcceptedNewCode($message->ean) === false) {
            throw new InvalidEan();
        }
        $puzzle = $this->puzzleRepository->get($message->puzzleId);
        // A puzzle a competition keeps secret is nobody's to use but its organisers' (SecretPuzzleAccess) - also while
        // only its picture is hidden: its codes would give the box away
        $this->secretPuzzleAccess->assertPuzzleUsableBy($puzzle, $message->playerId, alsoWhileImageHidden: true);
        $player = $this->playerRepository->get($message->playerId);

        $owners = $this->findPuzzlesByExactEan->ids($ean);

        if (in_array($puzzle->id->toString(), $owners, true)) {
            return;
        }

        $now = $this->clock->now();
        $currentEans = $puzzle->eans();
        $scanned = EanList::fromStored($ean->normalized());

        if ($owners !== []) {
            $visibleOwner = false;

            foreach ($owners as $ownerId) {
                if ($this->secretPuzzleAccess->isHiddenFromPlayer($ownerId, $message->playerId, alsoWhileImageHidden: true) === false) {
                    $visibleOwner = true;
                }
            }

            // Only puzzles a competition keeps secret from this player carry the code: "already assigned" would tell
            // that a secret box has it - answered like any other failure
            if ($visibleOwner === false) {
                throw new PuzzleNotFound();
            }

            if ($message->alsoOnOtherPuzzles === false && $message->proposeOnly === false) {
                throw new EanAlreadyAssigned();
            }

            // A code the player says two different puzzles share: a moderator decides, nothing is written now
            $this->proposeEan($puzzle, $player, $now, $scanned, $message->proposeOnly);

            return;
        }

        if ($currentEans->isEmpty() && $message->proposeOnly === false) {
            // The audit keeps what was stored - a placeholder like "-" too
            $storedEan = $puzzle->ean;
            $puzzle->updateProductIdentifiers($scanned, $puzzle->brandCodes());

            $audit = $this->changeRequest($puzzle, $player, $now, $ean->normalized(), originalEan: $storedEan);
            $audit->approve($player, $now);
            $this->puzzleChangeRequestRepository->save($audit);

            // Karma (docs/features/karma.md): the scan approves itself, and the puzzle now has an EAN for its adder
            $this->messageBus->dispatch(RecalculateKarma::forPlayers($player, $puzzle->addedByUser));

            return;
        }

        $this->proposeEan($puzzle, $player, $now, $scanned, $message->proposeOnly);
    }

    private function proposeEan(Puzzle $puzzle, Player $player, DateTimeImmutable $now, EanList $scanned, bool $limited): void
    {
        $pending = $this->puzzleChangeRequestRepository->findPendingForPuzzles([$puzzle]);

        // The code waits for a moderator already, whoever suggested it and next to whatever else - nothing to add
        foreach ($pending as $request) {
            if ($scanned->without($request->proposedChanges()->addedEans())->isEmpty()) {
                return;
            }
        }

        // The add form sends the code along without asking, so nobody is told either - nobody can fill the queue with codes
        if ($limited && TooManyWaitingSuggestions::hasRoomFor($player, $pending) === false) {
            return;
        }

        $this->puzzleChangeRequestRepository->save(
            $this->changeRequest($puzzle, $player, $now, (string) $puzzle->eans()->union($scanned)->toStored(), originalEan: $puzzle->ean),
        );
    }

    private function changeRequest(
        Puzzle $puzzle,
        Player $player,
        DateTimeImmutable $now,
        string $proposedEan,
        null|string $originalEan,
    ): PuzzleChangeRequest {
        return new PuzzleChangeRequest(
            id: Uuid::uuid7(),
            puzzle: $puzzle,
            reporter: $player,
            submittedAt: $now,
            proposedEan: $proposedEan,
            originalName: $puzzle->name,
            originalManufacturerId: $puzzle->manufacturer?->id,
            originalPiecesCount: $puzzle->piecesCount,
            originalEan: $originalEan,
            originalIdentificationNumber: $puzzle->identificationNumber,
            originalImage: $puzzle->image,
            originalAlternativeNames: $puzzle->alternativeNames,
            originalNameLanguage: $puzzle->nameLanguage,
        );
    }
}
