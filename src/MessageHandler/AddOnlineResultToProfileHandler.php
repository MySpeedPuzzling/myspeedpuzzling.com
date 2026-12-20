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
use SpeedPuzzling\Web\Entity\OnlineRound;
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
use SpeedPuzzling\Web\Repository\ResultMediaRepository;
use SpeedPuzzling\Web\Repository\ResultPhotoRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineProfileFingerprint;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultConfirmation;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultPhotos;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;
use SpeedPuzzling\Web\Value\OnlineResultPhotoChoice;
use SpeedPuzzling\Web\Value\OnlineReviewStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\SolvingTime;
use SpeedPuzzling\Web\Value\SolvingTimeDeletedVia;
use SpeedPuzzling\Web\Value\SolvingTimeSource;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * The profile follows an online round's official result (docs/features/online-competitions/venue-parts.md §1 "The
 * result goes to the profile", "As built: B"). Everything is read again here; every write is an existing message:
 *
 * - **Who adds it**: a member of the entry (a pair's/team's captain first) whose row is proven to be theirs
 *   (CompetitionParticipant::isProvenToBeThePlayers()), who has an account and whose switch is not off (never answered =
 *   on - Jan, 2026-12-18: "on at first, it goes to my profile by itself"). Guests and names merely picked get nothing.
 *   The others of a pair/team are filled in by their code only when proven, their own switch is not off, no block stands
 *   either way and the adder may see them (GetOnlineProfileFacts::codesShownTo()) - else by the name on the list.
 * - **When**: an official result (finished or unfinished, never "did not start"; a pair/team whose result says somebody
 *   was missing or stood in gets nothing - nobody knows whose it is), the event public (a draft adds when it is
 *   published - QueueOnlineResultsToProfileWhenPublished), a round with exactly one puzzle (no pick round), and the
 *   adder has no result of the round yet (added by hand = theirs).
 * - **A host's result waits for the publishing** (venue.md §4): while the results are not published, a value typed at the desk
 *   (OnlineResultConfirmation::isConfirmedResult() says no) is neither added nor put in place of the own one on the
 *   profile - publishing brings it. Only its removal ("did not start" too) takes the result off at once.
 * - **The own time is about to come back** (a host took back what they had typed over it, OnlineHostResultTakenBack): the
 *   result stays and is asked about again a few seconds after the confirmation - with the same time it is the same result
 *   (its photo, reactions, place in the feed), without one it goes then.
 * - **A secret puzzle**: saved hidden (SaveHiddenResult), shown at the reveal (or 1 minute from now, whichever is later
 *   - the release waits for the reveal anyway); the proof for the save is the confirmed result, read there. What the
 *   hidden save refuses only for now (twenty waiting, a first try of the puzzle waiting - WAITING_REFUSALS; the add form
 *   refuses the same and adds nothing) is recorded with its reason and tried again at the reveal (one delayed message)
 *   and on any change before.
 * - **First try** only when the person answered Yes in the window - never by itself. A first try taken elsewhere: the
 *   result goes without it (reason `first_try_taken`).
 * - **The photo**: OnlineResultPhotos (the sharpest still after Done; none when removed or the consent withdrawn). The add
 *   leaves it private (no switch = private); "Show to others" is set right after it, then only when the window's answer
 *   changes (OnlineProfileResult::$photosPublic) - a choice made on the result page stays.
 * - **Afterwards**, while the result is untouched - exactly as our last write left it (OnlineProfileFingerprint: time,
 *   pieces, comment, day, unboxed, team, event link, photos, own fields): a corrected official result replaces it (a new
 *   id, deterministic), no official result any more / the switch off takes it off, Yes to first try edits first try only
 *   (the row's own team kept), Remove takes the cover off (only while it is the one added and the result has no other
 *   photo). A result anybody changed or deleted is theirs - never touched, taken off or added again.
 *
 * Idempotent: the result's id is a name-based UUID of the entry, the adder, the result and the id it replaces, so two
 * messages at once (two members, a resend) meet in SolvingTimeAlreadySaved / HiddenResultAlreadySaved. A row with our id
 * and no record (the record after the add lost) is adopted, never refused; a twin the player saved by hand is theirs. A
 * final refusal of the add is recorded (status `refused` + reason) and never fails anything; anything else is thrown
 * (the transport tries again).
 */
#[AsMessageHandler]
readonly final class AddOnlineResultToProfileHandler
{
    // How long after the own time's confirmation the profile is looked at again
    public const int AFTER_CONFIRMATION_MS = 5_000;

    // The cover of a hidden result - its path is known once it is shown
    public const string HIDDEN_PHOTO = 'hidden';

    private const string ID_NAMESPACE = 'b4a1f3a2-7d0e-5a8c-9a51-6f2f0e6d1c33';

    /** The result went without the first try the person said it was (OnlineProfileResult::$reason) */
    public const string FIRST_TRY_TAKEN = 'first_try_taken';

    /**
     * What the hidden save refuses for now, not for good - the reason recorded meanwhile (the window says "on its way")
     */
    public const array WAITING_REFUSALS = [
        HiddenResultRefused::FIRST_TRY_WAITING => 'hidden_waiting',
        HiddenResultRefused::TOO_MANY => 'hidden_too_many',
    ];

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
        private ResultMediaRepository $resultMediaRepository,
        private GetOnlineProfileFacts $facts,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private OnlineResultPhotos $photos,
        private AdvanceSolving $advanceSolving,
        private OnlineProfileFingerprint $fingerprint,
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

    /**
     * @param null|bool $keptPhotosPublic "Show to others" of a result being replaced - the new one keeps it
     */
    private function reconcile(AddOnlineResultToProfile $message, null|bool $keptPhotosPublic = null): void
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
        $waitsForPublishing = $this->waitsForPublishing($entry, $onlineEntry, $round);
        $link = $this->profileResultRepository->ofEntry($round->id->toString(), $entryRef);

        if ($link !== null && $link->status->standsOnProfile()) {
            $this->follow($message, $link, $round, $members, $onlineEntry, $result, $waitsForPublishing, $this->ownTimeComesBackInMs($onlineRound, $entry, $onlineEntry));

            return;
        }

        if ($waitsForPublishing) {
            return;
        }

        $adder = self::adderOf($members);

        if ($result === null || $adder === null) {
            return;
        }

        $this->add($round, $entryRef, $adder, $members, $onlineEntry, $holder, $result, $entry, $link, $keptPhotosPublic);
    }

    /**
     * A host's value nobody was told yet - a solve recorded in advance is the player's own result, confirmed by a host
     * (venue-parts.md §7), and goes at once, unless the host corrected it
     */
    private function waitsForPublishing(CompetitionParticipantRound|CompetitionTeam $entry, null|OnlineEntry $onlineEntry, CompetitionRound $round): bool
    {
        $official = $entry->officialResult();

        return $round->areResultsPublished() === false
            && ($official->isFinished() || $official->isUnfinished())
            && OnlineResultConfirmation::isConfirmedResult($entry, $onlineEntry, $round, $this->clock->now()) === false
            && ($onlineEntry === null || $this->advanceSolving->isOwnReleasedResult($onlineEntry->id->toString(), $official) === false);
    }

    /**
     * A host took back their result and the own one's confirmation is queued (OnlineHostResultTakenBack): in how long it is
     * done - null: none is to come. Counted from the take-back, so it ends whatever the confirmation did.
     */
    private function ownTimeComesBackInMs(OnlineRound $onlineRound, CompetitionParticipantRound|CompetitionTeam $entry, null|OnlineEntry $onlineEntry): null|int
    {
        if (
            $entry->officialResult()->isNone() === false
            || $entry->resultEnteredBy === null
            || $entry->resultEnteredAt === null
            || $onlineEntry === null
            || $onlineEntry->reviewStatus !== OnlineReviewStatus::Pending
            || $onlineRound->confirmsAutomatically() === false
            || $onlineRound->round->areResultsPublished()
        ) {
            return null;
        }

        $leftMs = RoundClock::milliseconds($entry->resultEnteredAt) + OnlineAutoConfirmTiming::DELAY_MS + self::AFTER_CONFIRMATION_MS - RoundClock::milliseconds($this->clock->now());

        return $leftMs > 0 ? $leftMs : null;
    }

    /**
     * The result already on the profile: follow the official one while the player has not touched it
     *
     * @param bool $waitsForPublishing the official result is a host's nobody was told yet: the one on the profile stays
     * @param null|int $ownTimeComesBackInMs ownTimeComesBackInMs()
     * @param list<CompetitionParticipantRound> $members
     */
    private function follow(
        AddOnlineResultToProfile $message,
        OnlineProfileResult $link,
        CompetitionRound $round,
        array $members,
        null|OnlineEntry $onlineEntry,
        null|RoundEntryResult $result,
        bool $waitsForPublishing,
        null|int $ownTimeComesBackInMs,
    ): void {
        $player = $link->player;
        $timeId = $link->timeId->toString();
        $time = $this->solvingTimeRepository->findById($link->timeId);
        $hidden = $time === null ? $this->hiddenResultRepository->find($timeId) : null;

        if ($time === null && $hidden === null) {
            // Deleted by the player (or never shown and deleted) - theirs, never added again
            return;
        }

        // Untouched = exactly as our last write left it (OnlineProfileFingerprint). A hidden one shown meanwhile is a row
        // new to us: ours while it holds what we saved hidden - from then on its own fingerprint counts
        $untouched = match (true) {
            $time === null => $hidden->isTrackedBy($player->id->toString())
                && $link->fingerprint !== null
                && OnlineProfileFingerprint::ofHidden($hidden) === $link->fingerprint,
            $link->status === OnlineProfileResultStatus::Hidden => $this->fingerprint->looksAsAdded($time, $player, $link->seconds, $link->piecesPlaced, self::roundDay($round), count($members)),
            default => $link->fingerprint !== null && $this->fingerprint->ofTime($time) === $link->fingerprint,
        };

        if ($untouched === false) {
            return;
        }

        $adderStillWants = false;

        foreach ($members as $member) {
            if ($member->participant->player?->id->equals($player->id) === true) {
                // Never answered (null) = on (Jan, 2026-12-18)
                $adderStillWants = $member->participant->onlineResultToProfile !== false && $member->participant->isGoing();
            }
        }

        if ($waitsForPublishing) {
            // The answers to the window still reach it
            $result = $link->seconds !== null ? RoundEntryResult::finished($link->seconds) : RoundEntryResult::unfinished((int) $link->piecesPlaced);
        }

        if ($result === null && $adderStillWants && $ownTimeComesBackInMs !== null) {
            $this->messageBus->dispatch($message, [new DelayStamp($ownTimeComesBackInMs)]);

            return;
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
        // added again from what is read anew (its id follows from the one taken off) - not while a host's value waits: it
        // would be added only with the publishing
        if ($sameResult === false || ($time === null && $waitsForPublishing === false && ($wantsFirstTry !== $link->firstTry || $removesPhoto))) {
            // "Show to others" as the result has it now (hidden on the result page = stays hidden), unless the window's
            // answer changed since it was applied
            $answer = $onlineEntry?->resultPhotoPublic;
            $keptPhotosPublic = $answer !== null && $answer !== $link->photosPublic
                ? $answer
                : ($time !== null && $time->finishedPuzzlePhoto !== null ? $this->resultMediaRepository->photosPublicOf($time) ?? false : null);

            $this->takeOff($link, $time !== null);
            $this->record($link->round->id->toString(), $link->entryRef, $player, $timeId, OnlineProfileResultStatus::Removed, 'replaced', $link);
            $this->reconcile($message, $keptPhotosPublic);

            return;
        }

        if ($time === null) {
            return;
        }

        // A hidden one shown meanwhile: its cover is the one the release gave it
        $firstTry = $link->firstTry;
        $linkPhoto = $link->photoPath === self::HIDDEN_PHOTO ? $time->finishedPuzzlePhoto : $link->photoPath;
        $photoPath = $linkPhoto;

        $roundId = $link->round->id->toString();
        $playerId = $player->id->toString();

        if ($wantsFirstTry && $link->firstTry === false && $time->firstAttempt === false && $time->piecesPlaced === null) {
            $firstTry = $this->editFirstTry($time, $player);
        }

        if ($removesPhoto && $linkPhoto !== null && $time->finishedPuzzlePhoto === $linkPhoto && $this->resultPhotoRepository->ofSolvingTime($time) === []) {
            $this->messageBus->dispatch(new ArrangeResultPhotos($timeId, $playerId, []));
            $photoPath = null;
        }

        // "Show to others" is set again only when the window's answer changed since it was last applied - a choice made
        // on the result page meanwhile stays
        $photosPublic = $link->photosPublic;
        $answer = $onlineEntry?->resultPhotoPublic;

        if ($photoPath !== null && $answer !== null && $answer !== $link->photosPublic) {
            $this->messageBus->dispatch(new SetResultPhotosPublic($timeId, $playerId, $answer));
            $photosPublic = $answer;
        }

        // What our writes left is the new untouched state
        $this->freshEntityManager();
        $after = $this->solvingTimeRepository->findById($link->timeId);
        $fingerprint = $after !== null ? $this->fingerprint->ofTime($after) : null;

        if ($firstTry !== $link->firstTry || $photoPath !== $link->photoPath || $link->status !== OnlineProfileResultStatus::Added || $fingerprint !== $link->fingerprint || $photosPublic !== $link->photosPublic) {
            $this->messageBus->dispatch(new RecordOnlineProfileResult(
                roundId: $roundId,
                entryRef: $link->entryRef,
                playerId: $playerId,
                timeId: $timeId,
                status: OnlineProfileResultStatus::Added,
                reason: $link->reason,
                seconds: $link->seconds,
                piecesPlaced: $link->piecesPlaced,
                firstTry: $firstTry,
                photoPath: $photoPath,
                revealsAt: null,
                fingerprint: $fingerprint,
                photosPublic: $photosPublic,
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
        null|bool $keptPhotosPublic,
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

        // Ours already (the record after the add never made it - a crash, a lost connection): adopted, never refused
        if ($this->adopted($roundId, $entryRef, $player, $timeId->toString(), $result, $round, count($members), $onlineEntry)) {
            return;
        }

        if ($this->facts->hasTimeInRound($playerId, $roundId)) {
            $this->record($roundId, $entryRef, $player, $timeId->toString(), OnlineProfileResultStatus::Refused, 'already_there', null, $result);

            return;
        }

        $groupPlayers = $this->groupPlayersFor($player, $members);
        $teamName = $entry instanceof CompetitionTeam ? CompetitionTeam::cleanName($entry->name) : null;
        $firstTry = $onlineEntry?->resultFirstTry === true;
        $still = $onlineEntry !== null && $holder !== null ? $this->photos->stillOf($onlineEntry, $holder->participant) : null;
        $photo = $still !== null ? $this->photos->fileOf($still) : null;
        $photosPublic = $keptPhotosPublic ?? $onlineEntry->resultPhotoPublic ?? $player->showNewResultPhotos;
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
                    $reason = self::FIRST_TRY_TAKEN;
                    $this->dispatchAdd($addMessage(false), $pending !== null, $revealsAt, $round, $playerId, $puzzleId, $photosPublic);
                } else {
                    throw $exception;
                }
            }
        } catch (\Throwable $exception) {
            $refusal = self::refusalOf($exception);

            if ($refusal instanceof SolvingTimeAlreadySaved || $refusal instanceof HiddenResultAlreadySaved) {
                // Ours (a resend, another member's message first) = adopted; a twin with another id the player saved
                // by hand = theirs, never followed
                $this->freshEntityManager();
                $savedId = $refusal instanceof SolvingTimeAlreadySaved ? $refusal->timeId : $refusal->hiddenResultId;

                if (strtolower($savedId) !== $timeId->toString() || $this->adopted($roundId, $entryRef, $player, $savedId, $result, $round, count($members), $onlineEntry) === false) {
                    $this->record($roundId, $entryRef, $player, $timeId->toString(), OnlineProfileResultStatus::Refused, 'already_there', null, $result);
                }

                return;
            }

            // Waiting results the hidden save refuses for now (twenty waiting, a first try of this puzzle waiting - the
            // add form refuses the same and adds nothing): tried again at the reveal, when the plain add takes it, and on
            // any change before
            $waitingReason = $refusal instanceof HiddenResultRefused ? self::WAITING_REFUSALS[$refusal->reason] ?? null : null;

            if ($waitingReason !== null) {
                $this->freshEntityManager();
                $this->record($roundId, $entryRef, $player, $timeId->toString(), OnlineProfileResultStatus::Refused, $waitingReason, null, $result);

                // Only for a reveal still ahead - one that passed is the next reconcile's (never a loop)
                if ($pending?->revealsAt !== null && $pending->revealsAt > $now) {
                    $delayMs = ($pending->revealsAt->getTimestamp() - $now->getTimestamp() + 1) * 1_000;
                    $this->messageBus->dispatch(new AddOnlineResultToProfile($roundId, $adder->participant->id->toString()), [new DelayStamp($delayMs)]);
                }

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

        if ($pending === null) {
            $photoPath = $this->solvingTimeRepository->findById($timeId)?->finishedPuzzlePhoto;

            // The add leaves the photo private (no switch = private, ResultPhotosVisibility): it is shown only from here,
            // and only with the answer / the player's default "Show new photos to others"
            if ($photoPath !== null) {
                $this->messageBus->dispatch(new SetResultPhotosPublic($timeId->toString(), $playerId, $photosPublic));
                $this->freshEntityManager();
            }

            $saved = $this->solvingTimeRepository->findById($timeId);
            $fingerprint = $saved !== null ? $this->fingerprint->ofTime($saved) : null;
        } else {
            $photoPath = $photo !== null ? self::HIDDEN_PHOTO : null;
            $saved = $this->hiddenResultRepository->find($timeId->toString());
            $fingerprint = $saved !== null ? OnlineProfileFingerprint::ofHidden($saved) : null;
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
            fingerprint: $fingerprint,
            photosPublic: $onlineEntry?->resultPhotoPublic,
        ));
    }

    /**
     * The result with our id is there already - ours when its tracker is the adder and it came from the online round
     * (a shown one) or is the adder's (a waiting one). Recorded as it stands: followed only while it looks exactly as
     * the add leaves it (else a fingerprint of null - ours, never followed). False = not ours, nothing recorded.
     */
    private function adopted(
        string $roundId,
        string $entryRef,
        Player $player,
        string $timeId,
        RoundEntryResult $result,
        CompetitionRound $round,
        int $memberCount,
        null|OnlineEntry $onlineEntry,
    ): bool {
        $time = $this->solvingTimeRepository->findById(Uuid::fromString($timeId));

        if ($time !== null) {
            if ($time->player?->id->equals($player->id) !== true || $time->createdVia !== SolvingTimeSource::OnlineRound) {
                return false;
            }

            $untouched = $this->fingerprint->looksAsAdded($time, $player, $result->seconds, $result->piecesPlaced, self::roundDay($round), $memberCount);

            $this->messageBus->dispatch(new RecordOnlineProfileResult(
                roundId: $roundId,
                entryRef: $entryRef,
                playerId: $player->id->toString(),
                timeId: $time->id->toString(),
                status: OnlineProfileResultStatus::Added,
                seconds: $result->seconds,
                piecesPlaced: $result->piecesPlaced,
                firstTry: $time->firstAttempt,
                photoPath: $time->finishedPuzzlePhoto,
                fingerprint: $untouched ? $this->fingerprint->ofTime($time) : null,
                photosPublic: $onlineEntry?->resultPhotoPublic,
            ));

            return true;
        }

        $hidden = $this->hiddenResultRepository->find($timeId);

        if ($hidden === null || $hidden->isTrackedBy($player->id->toString()) === false) {
            return false;
        }

        $payload = $hidden->readablePayload();

        $this->messageBus->dispatch(new RecordOnlineProfileResult(
            roundId: $roundId,
            entryRef: $entryRef,
            playerId: $player->id->toString(),
            timeId: $hidden->id->toString(),
            status: OnlineProfileResultStatus::Hidden,
            seconds: $result->seconds,
            piecesPlaced: $result->piecesPlaced,
            firstTry: $payload?->firstAttempt === true,
            photoPath: $payload?->cover !== null ? self::HIDDEN_PHOTO : null,
            revealsAt: $hidden->releaseAt,
            fingerprint: OnlineProfileFingerprint::ofHidden($hidden),
            photosPublic: $onlineEntry?->resultPhotoPublic,
        ));

        return true;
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
     * First try only - every other value as the row holds it, its people by the row's own team (a teammate's code read
     * again, a guest by the name stored), never the list's again. Anything it can not say as it stands = left alone.
     */
    private function editFirstTry(PuzzleSolvingTime $time, Player $player): bool
    {
        $userId = $player->userId;

        if ($userId === null || $time->secondsToSolve === null) {
            return false;
        }

        $groupPlayers = [];

        foreach ($time->team->puzzlers ?? [] as $puzzler) {
            if ($puzzler->playerId !== null && strtolower($puzzler->playerId) === $player->id->toString()) {
                continue;
            }

            $code = $puzzler->playerId !== null ? $this->doctrine->getManager()->find(Player::class, $puzzler->playerId)?->code : null;
            $input = $code !== null ? '#' . $code : ($puzzler->playerId === null && $puzzler->anonymousSlot === null ? $puzzler->playerName : null);

            if ($input === null) {
                return false;
            }

            $groupPlayers[] = $input;
        }

        try {
            $this->messageBus->dispatch(new EditPuzzleSolvingTime(
                currentUserId: $userId,
                puzzleSolvingTimeId: $time->id->toString(),
                competitionId: $time->competition?->id->toString(),
                time: (string) (new SolvingTime($time->secondsToSolve))->toTimeString(),
                comment: $time->comment,
                groupPlayers: $groupPlayers,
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

            // Never answered (null) = on (Jan, 2026-12-18)
            if ($participant->onlineResultToProfile !== false && $participant->isProvenToBeThePlayers() && $participant->player?->userId !== null) {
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
