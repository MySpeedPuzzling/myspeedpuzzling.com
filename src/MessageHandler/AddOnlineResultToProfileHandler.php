<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineEntry;
use SpeedPuzzling\Web\Entity\OnlineProfileResult;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Exceptions\CanNotAssembleEmptyGroup;
use SpeedPuzzling\Web\Exceptions\CanNotModifyOtherPlayersTime;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\FirstTryAlreadyTaken;
use SpeedPuzzling\Web\Exceptions\HiddenResultAlreadySaved;
use SpeedPuzzling\Web\Exceptions\HiddenResultRefused;
use SpeedPuzzling\Web\Exceptions\InvalidHiddenUntil;
use SpeedPuzzling\Web\Exceptions\InvalidPiecesPlaced;
use SpeedPuzzling\Web\Exceptions\OnlineResultRefused;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\SolvingTimeAlreadySaved;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdReused;
use SpeedPuzzling\Web\Exceptions\SolvingTimeIdTaken;
use SpeedPuzzling\Web\Exceptions\SuspiciousPpm;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTypedTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultRoundNotIdentified;
use SpeedPuzzling\Web\Exceptions\UnfinishedTotalTimeWithinLimit;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\ArrangeResultPhotos;
use SpeedPuzzling\Web\Message\DeleteHiddenResult;
use SpeedPuzzling\Web\Message\DeletePuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\RecordOnlineProfileResult;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\Message\SetResultPhotosPublic;
use SpeedPuzzling\Web\Query\GetOnlineProfileFacts;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundPuzzleRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineProfileResultRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultConfirmation;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultPhotos;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;
use SpeedPuzzling\Web\Value\OnlineResultPhotoChoice;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\SolvingTimeDeletedVia;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The profile follows an online round's official result (docs/features/online-competitions/venue-parts.md §1 "The
 * result goes to the profile", "As built: B"). Everything is read again here; every write is an existing message:
 *
 * - **Who adds it**: a member of the entry (a pair's/team's captain first) whose row is proven to be theirs
 *   (CompetitionParticipant::isProvenToBeThePlayers()), who has an account and whose switch is on (null = never asked
 *   = nothing). Guests and names merely picked get nothing. The others of a pair/team are filled in as the round page's
 *   "Add to my profile" fills them in: by their code when the adder may see them (GetOnlineProfileFacts::codesShownTo())
 *   and their own switch is not off, else by the name on the list.
 * - **When**: an official result (finished or unfinished, never "did not start"; a pair/team whose result says somebody
 *   was missing or stood in gets nothing - nobody knows whose it is), the event public (a draft adds when it is
 *   published - QueueOnlineResultsToProfileWhenPublished), a round with exactly one puzzle (no pick round), and the
 *   adder has no result of the round yet (added by hand = theirs).
 * - **A secret puzzle**: saved hidden (SaveHiddenResult), shown at the reveal (or 1 minute from now, whichever is later
 *   - the release waits for the reveal anyway); the proof for the save is the confirmed result, read there.
 * - **First try** only when the person answered Yes in the window - never by itself. A first try taken elsewhere: the
 *   result goes without it (reason `first_try_taken`).
 * - **The photo**: OnlineResultPhotos (the sharpest still after Done; none when removed or the consent withdrawn).
 * - **Afterwards**, while the result is untouched (its tracker, time and pieces as added): a corrected official result
 *   replaces it (a new id, deterministic), no official result any more / the switch off takes it off, Yes to first try
 *   edits it, Remove takes the cover off (only while it is the one added and the result has no other photo), "Show to
 *   others" follows. A result the player changed or deleted is theirs - never touched or added again.
 *
 * Idempotent: the result's id is a name-based UUID of the entry, the adder, the result and the id it replaces, so two
 * messages at once (two members, a resend) meet in SolvingTimeAlreadySaved. A final refusal of the add is recorded
 * (status `refused` + reason) and never fails anything; anything else is thrown (the transport tries again).
 */
#[AsMessageHandler]
readonly final class AddOnlineResultToProfileHandler
{
    // The cover of a hidden result - its path is known once it is shown
    public const string HIDDEN_PHOTO = 'hidden';

    private const string ID_NAMESPACE = 'b4a1f3a2-7d0e-5a8c-9a51-6f2f0e6d1c33';

    /**
     * What the add handlers refuse for good (ReleaseHiddenResultHandler::PERMANENT_REFUSALS + the hidden save's own)
     */
    private const array FINAL_REFUSALS = [
        CanNotAssembleEmptyGroup::class => 'group',
        PlayerNotFound::class => 'player',
        PuzzleNotFound::class => 'puzzle',
        CompetitionRoundNotFound::class => 'round',
        SuspiciousPpm::class => 'too_fast',
        SolvingTimeIdTaken::class => 'id_taken',
        SolvingTimeIdReused::class => 'id_reused',
        InvalidPiecesPlaced::class => 'pieces',
        UnfinishedTotalTimeWithinLimit::class => 'unfinished',
        UnfinishedResultNeedsTimeLimit::class => 'no_time_limit',
        UnfinishedResultNeedsTypedTimeLimit::class => 'no_time_limit',
        UnfinishedResultRoundNotIdentified::class => 'round',
        HiddenResultRefused::class => 'hidden_refused',
        InvalidHiddenUntil::class => 'hidden_refused',
        CanNotModifyOtherPlayersTime::class => 'not_theirs',
    ];

    public function __construct(
        private CompetitionRoundRepository $roundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private CompetitionRoundPuzzleRepository $roundPuzzleRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineProfileResultRepository $profileResultRepository,
        private PuzzleSolvingTimeRepository $solvingTimeRepository,
        private HiddenResultRepository $hiddenResultRepository,
        private ResultPhotoRepository $resultPhotoRepository,
        private GetOnlineProfileFacts $facts,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private OnlineResultPhotos $photos,
        private MessageBusInterface $messageBus,
        private ManagerRegistry $doctrine,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(AddOnlineResultToProfile $message): void
    {
        try {
            $this->reconcile($message);
        } finally {
            $this->photos->forget();
        }
    }

    private function reconcile(AddOnlineResultToProfile $message): void
    {
        try {
            $round = $this->roundRepository->get($message->roundId);
        } catch (CompetitionRoundNotFound) {
            return;
        }

        $onlineRound = $this->onlineRoundRepository->ofRound($message->roundId);
        $memberRound = $this->participantRoundRepository->findOfParticipantInRound($message->participantId, $message->roundId);

        if ($onlineRound === null || $memberRound === null) {
            return;
        }

        try {
            $entry = OnlineResultConfirmation::entryOf($memberRound);
        } catch (OnlineResultRefused) {
            return;
        }

        $entryRef = $entry->entryRef()->toString();
        $members = $this->membersOf($memberRound);
        $holder = OnlineEntryHolder::rowOf($memberRound);
        $onlineEntry = $holder !== null ? $this->onlineEntryRepository->ofEntry($holder->id->toString()) : null;
        $result = self::resultToAdd($entry);
        $link = $this->profileResultRepository->ofEntry($round->id->toString(), $entryRef);

        if ($link !== null && $link->status->standsOnProfile()) {
            $this->follow($message, $link, $round, $members, $onlineEntry, $result);

            return;
        }

        $adder = self::adderOf($members);

        if ($result === null || $adder === null) {
            return;
        }

        $this->add($round, $entryRef, $adder, $members, $onlineEntry, $holder, $result, $entry, $link);
    }

    /**
     * The result already on the profile: follow the official one while the player has not touched it
     *
     * @param list<CompetitionParticipantRound> $members
     */
    private function follow(
        AddOnlineResultToProfile $message,
        OnlineProfileResult $link,
        CompetitionRound $round,
        array $members,
        null|OnlineEntry $onlineEntry,
        null|RoundEntryResult $result,
    ): void {
        $player = $link->player;
        $timeId = $link->timeId->toString();
        $time = $this->solvingTimeRepository->findById($link->timeId);
        $hidden = $time === null ? $this->hiddenResultRepository->find($timeId) : null;

        if ($time === null && $hidden === null) {
            // Deleted by the player (or never shown and deleted) - theirs, never added again
            return;
        }

        $untouched = $time !== null
            ? $time->player?->id->equals($player->id) === true && $time->secondsToSolve === $link->seconds && $time->piecesPlaced === $link->piecesPlaced
            : $hidden->isTrackedBy($player->id->toString()) && self::hiddenHolds($hidden->readablePayload(), $link);

        if ($untouched === false) {
            return;
        }

        $adderStillWants = false;

        foreach ($members as $member) {
            if ($member->participant->player?->id->equals($player->id) === true) {
                $adderStillWants = $member->participant->onlineResultToProfile === true && $member->participant->isGoing();
            }
        }

        if ($result === null || $adderStillWants === false) {
            $this->takeOff($link, $time !== null);
            $this->record($link->round->id->toString(), $link->entryRef, $player, $timeId, OnlineProfileResultStatus::Removed, null, $link);

            return;
        }

        $sameResult = $result->seconds === $link->seconds && $result->piecesPlaced === $link->piecesPlaced;
        $wantsFirstTry = $onlineEntry?->resultFirstTry === true;
        $removesPhoto = $onlineEntry?->resultPhotoChoice === OnlineResultPhotoChoice::None && $link->photoPath !== null;

        // A hidden one is replaced for any change - nobody saw it, nobody is told twice. Replaced = taken off, then
        // added again from what is read anew (its id follows from the one taken off)
        if ($sameResult === false || ($time === null && ($wantsFirstTry !== $link->firstTry || $removesPhoto))) {
            $this->takeOff($link, $time !== null);
            $this->record($link->round->id->toString(), $link->entryRef, $player, $timeId, OnlineProfileResultStatus::Removed, 'replaced', $link);
            $this->reconcile($message);

            return;
        }

        if ($time === null) {
            return;
        }

        // A hidden one shown meanwhile: its cover is the one the release gave it
        $firstTry = $link->firstTry;
        $linkPhoto = $link->photoPath === self::HIDDEN_PHOTO ? $time->finishedPuzzlePhoto : $link->photoPath;
        $photoPath = $linkPhoto;

        if ($wantsFirstTry && $link->firstTry === false && $time->firstAttempt === false && $time->piecesPlaced === null) {
            $firstTry = $this->editFirstTry($time, $player, $round, $members);
        }

        if ($removesPhoto && $linkPhoto !== null && $time->finishedPuzzlePhoto === $linkPhoto && $this->resultPhotoRepository->ofSolvingTime($time) === []) {
            $this->messageBus->dispatch(new ArrangeResultPhotos($timeId, $player->id->toString(), []));
            $photoPath = null;
        }

        if ($photoPath !== null && $onlineEntry?->resultPhotoPublic !== null) {
            $this->messageBus->dispatch(new SetResultPhotosPublic($timeId, $player->id->toString(), $onlineEntry->resultPhotoPublic));
        }

        if ($firstTry !== $link->firstTry || $photoPath !== $link->photoPath || $link->status !== OnlineProfileResultStatus::Added) {
            $this->messageBus->dispatch(new RecordOnlineProfileResult(
                roundId: $link->round->id->toString(),
                entryRef: $link->entryRef,
                playerId: $player->id->toString(),
                timeId: $timeId,
                status: OnlineProfileResultStatus::Added,
                reason: $link->reason,
                seconds: $link->seconds,
                piecesPlaced: $link->piecesPlaced,
                firstTry: $firstTry,
                photoPath: $photoPath,
                revealsAt: null,
            ));
        }
    }

    /**
     * @param list<CompetitionParticipantRound> $members
     */
    private function add(
        CompetitionRound $round,
        string $entryRef,
        CompetitionParticipantRound $adder,
        array $members,
        null|OnlineEntry $onlineEntry,
        null|CompetitionParticipantRound $holder,
        RoundEntryResult $result,
        CompetitionParticipantRound|CompetitionTeam $entry,
        null|OnlineProfileResult $link,
    ): void {
        $player = $adder->participant->player;
        $userId = $player?->userId;

        if ($player === null || $userId === null) {
            return;
        }

        $roundId = $round->id->toString();
        $playerId = $player->id->toString();

        // A draft (or an event waiting for approval) adds nothing yet - publishing it catches up
        if ($round->competition->isPubliclyVisible() === false) {
            return;
        }

        $puzzleIds = $this->roundPuzzleRepository->puzzleIdsOfRound($round);

        if (count($puzzleIds) !== 1 || $round->puzzlesToSolveCount() !== null) {
            $this->record($roundId, $entryRef, $player, $link?->timeId->toString() ?? Uuid::uuid7()->toString(), OnlineProfileResultStatus::Refused, 'puzzles', null, $result);

            return;
        }

        $puzzleId = $puzzleIds[0];
        // A result taken off before (Keep puzzling, the switch, a correction): the new one gets another id - the old id
        // lies in the graveyard
        $previousTimeId = $link !== null && $link->status === OnlineProfileResultStatus::Removed ? $link->timeId->toString() : '';
        $timeId = Uuid::uuid5(self::ID_NAMESPACE, implode('|', [
            'online-profile',
            $entryRef,
            $playerId,
            $result->seconds ?? 'p' . $result->piecesPlaced,
            $previousTimeId,
        ]));

        if ($this->facts->hasTimeInRound($playerId, $roundId)) {
            $this->record($roundId, $entryRef, $player, $timeId->toString(), OnlineProfileResultStatus::Refused, 'already_there', null, $result);

            return;
        }

        $groupPlayers = $this->groupPlayersFor($player, $members);
        $teamName = $entry instanceof CompetitionTeam ? CompetitionTeam::cleanName($entry->name) : null;
        $firstTry = $onlineEntry?->resultFirstTry === true;
        $still = $onlineEntry !== null && $holder !== null ? $this->photos->stillOf($onlineEntry, $holder->participant) : null;
        $photo = $still !== null ? $this->photos->fileOf($still) : null;
        $photosPublic = $onlineEntry->resultPhotoPublic ?? $player->showNewResultPhotos;
        $pending = $this->secretPuzzleAccess->pendingReveal($puzzleId);
        $now = $this->clock->now();
        $reason = null;

        $addMessage = fn (bool $firstAttempt): AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime => $result->seconds !== null
            ? new AddPuzzleSolvingTime(
                timeId: $timeId,
                userId: $userId,
                puzzleId: $puzzleId,
                competitionId: $round->competition->id->toString(),
                time: (string) (new SolvingTime($result->seconds))->toTimeString(),
                comment: null,
                finishedPuzzlesPhoto: $photo !== null ? self::copyOf($photo) : null,
                groupPlayers: $groupPlayers,
                finishedAt: self::roundDay($round),
                firstAttempt: $firstAttempt,
                unboxed: false,
                roundId: $roundId,
                teamName: $teamName,
                createdVia: SolvingTimeSource::OnlineRound,
            )
            : new AddUnfinishedPuzzleSolvingTime(
                timeId: $timeId,
                userId: $userId,
                puzzleId: $puzzleId,
                competitionId: $round->competition->id->toString(),
                piecesPlaced: (int) $result->piecesPlaced,
                totalTime: null,
                comment: null,
                finishedPuzzlesPhoto: $photo !== null ? self::copyOf($photo) : null,
                groupPlayers: $groupPlayers,
                finishedAt: self::roundDay($round),
                firstAttempt: $firstAttempt,
                unboxed: false,
                roundId: $roundId,
                teamName: $teamName,
                createdVia: SolvingTimeSource::OnlineRound,
            );

        $revealsAt = null;

        if ($pending !== null) {
            $earliest = HiddenUntil::earliestAllowed($now)->modify('+1 second');
            $latest = HiddenUntil::latestAllowed($now)->modify('-1 minute');
            $revealsAt = $pending->revealsAt !== null && $pending->revealsAt > $earliest ? min($pending->revealsAt, $latest) : $earliest;
        }

        $status = $pending !== null ? OnlineProfileResultStatus::Hidden : OnlineProfileResultStatus::Added;

        try {
            try {
                $this->dispatchAdd($addMessage($firstTry), $pending !== null, $revealsAt, $round, $playerId, $puzzleId, $photosPublic);
            } catch (\Throwable $exception) {
                if (self::refusalOf($exception) instanceof FirstTryAlreadyTaken && $firstTry) {
                    $this->freshEntityManager();
                    $firstTry = false;
                    $reason = 'first_try_taken';
                    $this->dispatchAdd($addMessage(false), $pending !== null, $revealsAt, $round, $playerId, $puzzleId, $photosPublic);
                } else {
                    throw $exception;
                }
            }
        } catch (\Throwable $exception) {
            $refusal = self::refusalOf($exception);

            if ($refusal instanceof SolvingTimeAlreadySaved || $refusal instanceof HiddenResultAlreadySaved) {
                // A resend, or another member's message first - the result is there
                $this->freshEntityManager();

                return;
            }

            $finalReason = self::FINAL_REFUSALS[$refusal::class] ?? null;

            if ($finalReason === null) {
                $this->freshEntityManager();

                throw $exception;
            }

            $this->freshEntityManager();
            $this->record($roundId, $entryRef, $player, $timeId->toString(), OnlineProfileResultStatus::Refused, $finalReason, null, $result);

            return;
        }

        $this->freshEntityManager();
        $photoPath = null;

        if ($pending === null) {
            $photoPath = $this->solvingTimeRepository->findById($timeId)?->finishedPuzzlePhoto;

            if ($photoPath !== null) {
                $this->messageBus->dispatch(new SetResultPhotosPublic($timeId->toString(), $playerId, $photosPublic));
            }
        } elseif ($photo !== null) {
            $photoPath = self::HIDDEN_PHOTO;
        }

        $this->messageBus->dispatch(new RecordOnlineProfileResult(
            roundId: $roundId,
            entryRef: $entryRef,
            playerId: $playerId,
            timeId: $timeId->toString(),
            status: $status,
            reason: $reason,
            seconds: $result->seconds,
            piecesPlaced: $result->piecesPlaced,
            firstTry: $firstTry,
            photoPath: $photoPath,
            revealsAt: $revealsAt,
        ));
    }

    private function dispatchAdd(
        AddPuzzleSolvingTime|AddUnfinishedPuzzleSolvingTime $add,
        bool $hidden,
        null|DateTimeImmutable $revealsAt,
        CompetitionRound $round,
        string $playerId,
        string $puzzleId,
        bool $photosPublic,
    ): void {
        if ($hidden === false || $revealsAt === null) {
            $this->messageBus->dispatch($add);

            return;
        }

        $this->messageBus->dispatch(new SaveHiddenResult(
            hiddenResultId: $add->timeId,
            playerId: $playerId,
            puzzleId: $puzzleId,
            hiddenUntil: HiddenUntil::at($revealsAt, $round->displayTimezone(), $this->clock->now()),
            payload: HiddenResultPayload::fromAddMessage($add)->withPhotosPublic($photosPublic),
            cover: $add->finishedPuzzlesPhoto,
            onlineRoundId: $round->id->toString(),
        ));
    }

    /**
     * @param list<CompetitionParticipantRound> $members
     */
    private function editFirstTry(PuzzleSolvingTime $time, Player $player, CompetitionRound $round, array $members): bool
    {
        $userId = $player->userId;

        if ($userId === null || $time->secondsToSolve === null) {
            return false;
        }

        try {
            $this->messageBus->dispatch(new EditPuzzleSolvingTime(
                currentUserId: $userId,
                puzzleSolvingTimeId: $time->id->toString(),
                competitionId: $round->competition->id->toString(),
                time: (string) (new SolvingTime($time->secondsToSolve))->toTimeString(),
                comment: $time->comment,
                groupPlayers: $this->groupPlayersFor($player, $members),
                finishedAt: $time->finishedAt,
                finishedPuzzlesPhoto: null,
                firstAttempt: true,
                unboxed: $time->unboxed,
            ));
        } catch (\Throwable $exception) {
            $this->freshEntityManager();

            if (self::refusalOf($exception) instanceof FirstTryAlreadyTaken) {
                return false;
            }

            throw $exception;
        }

        $this->freshEntityManager();

        return true;
    }

    private function takeOff(OnlineProfileResult $link, bool $shown): void
    {
        $player = $link->player;

        if ($shown) {
            if ($player->userId !== null) {
                $this->messageBus->dispatch(new DeletePuzzleSolvingTime($player->userId, $link->timeId->toString(), SolvingTimeDeletedVia::OnlineRound));
            }
        } else {
            $this->messageBus->dispatch(new DeleteHiddenResult($link->timeId->toString(), $player->id->toString()));
        }

        $this->freshEntityManager();
    }

    private function record(
        string $roundId,
        string $entryRef,
        Player $player,
        string $timeId,
        OnlineProfileResultStatus $status,
        null|string $reason,
        null|OnlineProfileResult $kept,
        null|RoundEntryResult $result = null,
    ): void {
        $this->messageBus->dispatch(new RecordOnlineProfileResult(
            roundId: $roundId,
            entryRef: $entryRef,
            playerId: $player->id->toString(),
            timeId: $timeId,
            status: $status,
            reason: $reason,
            seconds: $result !== null ? $result->seconds : $kept?->seconds,
            piecesPlaced: $result !== null ? $result->piecesPlaced : $kept?->piecesPlaced,
            firstTry: false,
            photoPath: null,
            revealsAt: null,
        ));
    }

    /**
     * The members of the entry, the one holding the online entry first (a pair's/team's captain), then by their row
     *
     * @return list<CompetitionParticipantRound>
     */
    private function membersOf(CompetitionParticipantRound $memberRound): array
    {
        $team = OnlineEntryHolder::teamOf($memberRound);

        if ($team === null) {
            return $memberRound->round->category === RoundCategory::Solo && $memberRound->participant->isGoing() ? [$memberRound] : [];
        }

        $captainId = $team->onlineEntryRow()?->id->toString();
        $members = array_values(array_filter(
            $this->participantRoundRepository->findByTeam($team),
            static fn (CompetitionParticipantRound $member): bool => $member->participant->isGoing(),
        ));

        usort($members, static function (CompetitionParticipantRound $a, CompetitionParticipantRound $b) use ($captainId): int {
            $aFirst = $a->id->toString() === $captainId ? 0 : 1;
            $bFirst = $b->id->toString() === $captainId ? 0 : 1;

            return [$aFirst, $a->id->toString()] <=> [$bFirst, $b->id->toString()];
        });

        return $members;
    }

    /**
     * @param list<CompetitionParticipantRound> $members
     */
    private static function adderOf(array $members): null|CompetitionParticipantRound
    {
        foreach ($members as $member) {
            $participant = $member->participant;

            if ($participant->onlineResultToProfile === true && $participant->isProvenToBeThePlayers() && $participant->player?->userId !== null) {
                return $member;
            }
        }

        return null;
    }

    /**
     * The others of a pair/team as the add form takes them: `#code` or the name on the list
     *
     * @param list<CompetitionParticipantRound> $members
     * @return list<string>
     */
    private function groupPlayersFor(Player $adder, array $members): array
    {
        $others = array_values(array_filter(
            $members,
            static fn (CompetitionParticipantRound $member): bool => $member->participant->player?->id->equals($adder->id) !== true,
        ));

        $candidates = [];

        foreach ($others as $member) {
            $participant = $member->participant;

            if ($participant->player !== null && $participant->isProvenToBeThePlayers() && $participant->onlineResultToProfile !== false) {
                $candidates[] = $participant->player->id->toString();
            }
        }

        $codes = $this->facts->codesShownTo($adder->id->toString(), $candidates);
        $groupPlayers = [];

        foreach ($others as $member) {
            $participant = $member->participant;
            $code = $participant->player !== null ? $codes[strtolower($participant->player->id->toString())] ?? null : null;
            $groupPlayers[] = $code !== null ? '#' . $code : $participant->name;
        }

        return $groupPlayers;
    }

    /**
     * The official result the profile takes - null for none, "did not start", or a pair/team whose result says
     * somebody was missing or stood in
     */
    private static function resultToAdd(CompetitionParticipantRound|CompetitionTeam $entry): null|RoundEntryResult
    {
        $result = $entry->officialResult();

        if ($result->isNone() || $result->didNotStart || ($result->seconds === null && $result->piecesPlaced === null)) {
            return null;
        }

        if ($entry instanceof CompetitionTeam && $entry->resultLineUp !== null) {
            return null;
        }

        return $result;
    }

    private static function hiddenHolds(null|HiddenResultPayload $payload, OnlineProfileResult $link): bool
    {
        if ($payload === null) {
            return false;
        }

        return $link->seconds !== null
            ? HiddenResultPayload::secondsOf($payload->time) === $link->seconds
            : $payload->piecesPlaced === $link->piecesPlaced;
    }

    /**
     * The round's day where it took place - what the round page's "Add to my profile" fills in
     */
    private static function roundDay(CompetitionRound $round): DateTimeImmutable
    {
        return new DateTimeImmutable($round->startsAt->setTimezone(new DateTimeZone($round->displayTimezone()))->format('Y-m-d'));
    }

    /**
     * The add handler moves its photo away - a retry needs a copy of its own
     */
    private static function copyOf(UploadedFile $file): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'online-result-');

        if ($copy === false || copy($file->getPathname(), $copy) === false) {
            return $file;
        }

        register_shutdown_function(static function () use ($copy): void {
            if (is_file($copy)) {
                @unlink($copy);
            }
        });

        return new UploadedFile($copy, $file->getClientOriginalName(), $file->getClientMimeType(), UPLOAD_ERR_OK, test: true);
    }

    private static function refusalOf(\Throwable $exception): \Throwable
    {
        while ($exception instanceof HandlerFailedException) {
            $wrapped = $exception->getWrappedExceptions();
            $first = reset($wrapped);

            if ($first === false) {
                break;
            }

            $exception = $first;
        }

        return $exception;
    }

    private function freshEntityManager(): void
    {
        $manager = $this->doctrine->getManager();

        if ($manager instanceof EntityManagerInterface && $manager->isOpen() === false) {
            $this->doctrine->resetManager();

            return;
        }

        $manager->clear();
    }
}
