<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\RoundUnofficialResult;
use SpeedPuzzling\Web\Exceptions\UnofficialResultRefused;
use SpeedPuzzling\Web\Message\DeleteUnofficialResultPhotos;
use SpeedPuzzling\Web\Message\RecordUnofficialResult;
use SpeedPuzzling\Web\Query\IsCompetitionPubliclyVisible;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\RoundUnofficialResultRepository;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultPhotos;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultRules;
use SpeedPuzzling\Web\Value\UnofficialResultRefusal;
use SpeedPuzzling\Web\Value\UnofficialResultSenderKey;
use SpeedPuzzling\Web\Value\UnofficialResultSource;
use SpeedPuzzling\Web\Value\UnofficialResultStatus;
use SpeedPuzzling\Web\Value\UnofficialResultWindow;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * "Send your time" from the venue's page, the write (docs/features/online-competitions/venue-parts.md §5 "Steps of the
 * absent one", "Rules") - SendUnofficialResultHandler stored the photo before. Every check before the first write, in
 * this order:
 * 1. the round is one of the venue's organisation's public events and takes unofficial results now
 *    (UnofficialResultWindow) - else `closed`, said the same for every round;
 * 2. the passcode right - else `door` (the caller counted the attempt, OnlineVenueAttempts::attemptLateTime()); whether
 *    check-in is open does not matter (venue-parts.md §5 "As built: late times"); a guest at an event whose door wants
 *    an account - `account_required`;
 * 3. the names and the result (UnofficialResultRules);
 * 4. the sender's own earlier one (their account, or their browser's secret on a row of no account or of theirs):
 *    accepted = it no longer changes, else this changes it and it waits for a host again; a guest's row sent again by
 *    the same browser signed in becomes the account's (notifications, account deletion);
 * 5. one per person and round - no name of it on another row, a signed-in player on no other row (refused rows left out);
 * 6. nobody of it took part (an official result or a finish): the signed-in player's own entries and every participant
 *    whose name is exactly one of the names.
 * The row links the event's one participant whose name is exactly the first name (`onTheList` = anybody has it) - for
 * the host only; a typed name never links an account: `player` is the signed-in sender alone. A new photo replaces the
 * old one, whose object goes after the commit.
 */
#[AsMessageHandler]
readonly final class RecordUnofficialResultHandler
{
    public function __construct(
        private OnlineVenueRepository $venueRepository,
        private CompetitionRoundRepository $roundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionParticipantRepository $participantRepository,
        private PlayerRepository $playerRepository,
        private RoundUnofficialResultRepository $repository,
        private IsCompetitionPubliclyVisible $isCompetitionPubliclyVisible,
        private UnofficialResultRules $rules,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws UnofficialResultRefused
     */
    public function __invoke(RecordUnofficialResult $message): void
    {
        $now = $this->clock->now();
        $venue = $this->venueRepository->get($message->venueId);
        $round = $this->roundRepository->get($message->roundId);
        $competition = $round->competition;
        $competitionId = $competition->id->toString();
        $organization = $competition->organization ?? $competition->series?->organization;
        $onlineRound = $this->onlineRoundRepository->ofRound($round->id->toString());

        if (
            $competitionId !== strtolower($message->competitionId)
            || $organization === null
            || $organization->id->toString() !== $venue->organization->id->toString()
            || $onlineRound === null
            || UnofficialResultWindow::closesAt($round, $onlineRound, $now) === null
            || $this->isCompetitionPubliclyVisible->check($competitionId) === false
        ) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::Closed);
        }

        // Closing check-in stops only new arrivals - a late time follows its round's setting (the window above)
        if ($venue->passcodeMatches($message->passcode) === false) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::Door);
        }

        // A door for accounts only (venue.md §3 "As built: the door"): no guest sends a time either
        if ($message->playerId === null && $venue->doorOf($competition)->takesGuests() === false) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::AccountRequired);
        }

        $names = UnofficialResultRules::names($message->names, $round);
        UnofficialResultRules::checkResult($message->seconds, $message->piecesPlaced, $round);

        $playerId = $message->playerId !== null ? strtolower($message->playerId) : null;
        $keyHash = UnofficialResultSenderKey::hash($message->senderKey);
        $mine = null;
        $others = [];

        foreach ($this->repository->ofRound($round->id->toString()) as $row) {
            $rowPlayerId = $row->player?->id->toString();
            // The browser's secret finds a row of no account, or of the account signed in - never another account's
            $isMine = $row->source === UnofficialResultSource::Sent
                && (
                    ($playerId !== null && $rowPlayerId === $playerId)
                    || ($row->senderKeyHash !== null && hash_equals($row->senderKeyHash, $keyHash) && ($rowPlayerId === null || $rowPlayerId === $playerId))
                );

            if ($isMine && $mine === null) {
                $mine = $row;
            } else {
                $others[] = $row;
            }
        }

        if ($mine !== null && $mine->isAccepted()) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::AlreadyAccepted);
        }

        foreach ($others as $other) {
            if ($playerId !== null && $other->status !== UnofficialResultStatus::Refused && $other->player?->id->toString() === $playerId) {
                throw new UnofficialResultRefused(UnofficialResultRefusal::AlreadySent);
            }
        }

        if (UnofficialResultRules::nameIsTaken($names, $others)) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::AlreadySent);
        }

        $own = $playerId !== null ? $this->rules->participantsOfPlayer($competitionId, $playerId) : [];
        $firstExact = $this->rules->exactParticipants($competitionId, $names[0]);
        $listed = [...$own, ...$firstExact];

        foreach (array_slice($names, 1) as $name) {
            $listed = [...$listed, ...$this->rules->exactParticipants($competitionId, $name)];
        }

        if ($this->rules->anyTookPart($round->id->toString(), array_values(array_unique($listed)))) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::HasResult);
        }

        $participantId = count($own) === 1 ? $own[0] : (count($firstExact) === 1 && $own === [] ? $firstExact[0] : null);
        $participant = $participantId !== null ? $this->participantRepository->get($participantId) : null;
        $onTheList = $own !== [] || $firstExact !== [];
        $note = $message->note !== null ? trim($message->note) : '';
        $note = $note !== '' ? mb_substr($note, 0, RoundUnofficialResult::MAX_NOTE_LENGTH) : null;

        $photoPath = $message->photoPath;

        if ($photoPath !== null && str_starts_with($photoPath, UnofficialResultPhotos::DIRECTORY . $round->id->toString() . '/') === false) {
            throw new UnofficialResultRefused(UnofficialResultRefusal::PhotoUnreadable);
        }

        if ($mine !== null) {
            $replaced = $photoPath !== null ? $mine->photoPath : null;
            $mine->changeBySender($names, $participant, $onTheList, $message->seconds, $message->piecesPlaced, $note, $photoPath, $now);

            if ($playerId !== null && $mine->player === null) {
                $mine->becomeTheSendersOwn($this->playerRepository->get($playerId));
            }

            if ($replaced !== null) {
                $this->messageBus->dispatch(new DeleteUnofficialResultPhotos([$replaced]), [new DispatchAfterCurrentBusStamp()]);
            }

            return;
        }

        $this->repository->save(new RoundUnofficialResult(
            id: Uuid::fromString($message->resultId),
            competition: $competition,
            round: $round,
            participant: $participant,
            player: $playerId !== null ? $this->playerRepository->get($playerId) : null,
            names: $names,
            seconds: $message->seconds,
            piecesPlaced: $message->piecesPlaced,
            missingPieces: null,
            note: $note,
            photoPath: $photoPath,
            source: UnofficialResultSource::Sent,
            status: UnofficialResultStatus::Waiting,
            onTheList: $onTheList,
            senderKeyHash: $keyHash,
            createdAt: $now,
            updatedAt: $now,
        ));
    }
}
