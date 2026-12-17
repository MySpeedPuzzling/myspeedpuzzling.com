<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineCheckInRequest;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineCheckInRequestNotFound;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Message\AnswerVenueCheckInRequest;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Services\CompetitionSelfJoin;
use SpeedPuzzling\Web\Services\ParticipantLinking\ParticipantLinks;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantLinkMethod;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A host's answer to a check-in waiting at the online venue (docs/features/online-competitions/venue.md §3). Under the
 * event's participants lock, every check before the first write:
 * - **No**: the request is declined - the waiting page says the organiser could not let them in this way (never why).
 *   A participant it named needs a host the next time too (GetVenueNameCandidates counts a declined check-in as used).
 * - **Yes, as a participant** of the event: a guest is never let in as a participant linked to an account (the join
 *   link's rule - results go to profiles), a signed-in player never as somebody else's; a player let in as a row linked
 *   to nobody is linked to it (ParticipantLinks, the host vouches = `organiser`; the record remembers it - a take-back
 *   unlinks again). A waitlisted participant leaves the
 *   waitlist (the host let them in).
 * - **Yes, as a new person**: a new row (a guest: source `manual` - the host added them; a player: their own row,
 *   CompetitionSelfJoin) entered in every solo round with online timing whose clock has not ended.
 * - **Yes to "I'm playing instead of …"**: a **new** participant takes the original's place in every online round that
 *   has not started for the original (no online entry, no official data, the clock not ended - the entry with its team,
 *   captaincy, division and table becomes theirs); the original keeps their row and account link but gets a new personal
 *   link - their old one stops. Nothing to hand over = refused; the host may still let them in as a new person
 *   ($asNewPerson - also when the name they replace matched nobody).
 * A yes hands over the personal link (given when missing), sets `checkedInAt` and records who decided. Returns the
 * links it replaced: the caller forgets their cached heartbeat lookups once committed.
 */
#[AsMessageHandler]
readonly final class AnswerVenueCheckInRequestHandler
{
    public function __construct(
        private OnlineCheckInRequestRepository $requestRepository,
        private CompetitionParticipantRepository $participantRepository,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private PlayerRepository $playerRepository,
        private CompetitionSelfJoin $competitionSelfJoin,
        private ParticipantLinks $participantLinks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineCheckInRequestNotFound
     * @throws CompetitionParticipantNotFound
     * @throws VenueAnswerRefused
     */
    public function __invoke(AnswerVenueCheckInRequest $message): VenueCheckInAnswer
    {
        $now = $this->clock->now();
        $request = $this->requestRepository->getOfCompetition($message->competitionId, $message->requestId);

        if ($request->isPending() === false) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NotPending);
        }

        $host = $this->playerRepository->get($message->actingPlayerId);

        if ($message->accept === false) {
            $request->decline($host, $now);

            return new VenueCheckInAnswer(null);
        }

        if ($request->isSubstitution() && $message->asNewPerson === false) {
            return $this->substitute($request, $message->participantId ?? $request->replaces?->id->toString(), $host, $now);
        }

        if ($message->asNewPerson || $message->participantId === null) {
            $participant = $this->newPerson($request);
            $this->enterOpenSoloRounds($request->competition, $participant, $now);
            $this->letIn($request, $participant, $host, $now, created: true);

            return new VenueCheckInAnswer($participant->id->toString());
        }

        $participant = $this->participantRepository->getActiveOfCompetition($message->competitionId, $message->participantId);
        $this->participantRepository->refresh($participant);
        $player = $request->player;

        if ($player === null && $participant->player !== null) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::LinkedToAccount);
        }

        if ($player !== null && $participant->player !== null && $participant->isConnectedTo($player) === false) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::LinkedToAccount);
        }

        $linkedAccount = false;

        if ($player !== null && $participant->player === null) {
            $this->competitionSelfJoin->releaseOtherParticipants($request->competition->id->toString(), $player, keep: $participant, keepRowsInUse: true);
            $this->participantLinks->link($participant, $player, ParticipantLinkMethod::Organiser, $host, $now);
            $linkedAccount = true;
        }

        if ($player !== null) {
            $participant->confirmOnlineLink($now);
        }

        if ($participant->effectiveRegistrationStatus() === RegistrationStatus::Waitlisted) {
            $participant->promoteFromWaitlist();
        }

        $this->letIn($request, $participant, $host, $now, created: false, linkedAccount: $linkedAccount);

        return new VenueCheckInAnswer($participant->id->toString());
    }

    /**
     * @throws CompetitionParticipantNotFound
     * @throws VenueAnswerRefused
     */
    private function substitute(OnlineCheckInRequest $request, null|string $originalId, Player $host, DateTimeImmutable $now): VenueCheckInAnswer
    {
        if ($originalId === null) {
            throw new CompetitionParticipantNotFound();
        }

        $competition = $request->competition;
        $original = $this->participantRepository->getActiveOfCompetition($competition->id->toString(), $originalId);
        $this->participantRepository->refresh($original);

        if ($request->player !== null && $original->isConnectedTo($request->player)) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::SamePerson);
        }

        $entries = $this->entriesToHandOver($competition, $original, $now);

        if ($entries === []) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NothingToHandOver);
        }

        // Nothing has changed so far - from here on, the writes
        $substitute = $this->newPerson($request);

        foreach ($entries as $entry) {
            if ($this->participantRoundRepository->findOfParticipantInRound($substitute->id->toString(), $entry->round->id->toString()) === null) {
                $entry->handOverTo($substitute);
            }
        }

        // The original keeps their row and account link; their link no longer opens the round they gave away
        $replaced = [];

        if ($original->onlineToken !== null) {
            $replaced[] = $original->onlineToken;
            $original->assignOnlineToken(OnlineToken::generate(), $now);
        }

        $this->letIn($request, $substitute, $host, $now, created: true, replaced: $original);

        return new VenueCheckInAnswer($substitute->id->toString(), $replaced);
    }

    /**
     * The original's entries a substitute may take: rounds with online timing whose clock has not ended, where the
     * original's entry holds nothing yet (no online entry, no official data on it or its pair/team)
     *
     * @return list<CompetitionParticipantRound>
     */
    private function entriesToHandOver(Competition $competition, CompetitionParticipant $original, DateTimeImmutable $now): array
    {
        $onlineRoundIds = array_map(
            static fn (OnlineRound $onlineRound): string => $onlineRound->round->id->toString(),
            $this->onlineRoundRepository->ofCompetition($competition->id->toString()),
        );
        $entries = [];

        foreach ($this->participantRoundRepository->ofParticipant($original->id->toString()) as $entry) {
            if (in_array($entry->round->id->toString(), $onlineRoundIds, true) === false || RoundClock::fromRound($entry->round, $now)->hasEnded()) {
                continue;
            }

            if ($entry->hasOfficialData() || ($entry->team !== null && $entry->team->hasOfficialData())) {
                continue;
            }

            if ($this->onlineEntryRepository->ofEntry($entry->id->toString()) !== null) {
                continue;
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * The person behind the request as a new row: a guest's own (the host added them), or the player's own
     */
    private function newPerson(OnlineCheckInRequest $request): CompetitionParticipant
    {
        $competition = $request->competition;
        $now = $this->clock->now();

        if ($request->player !== null) {
            $participant = $this->competitionSelfJoin->takeOwnRow($competition, $request->player, ParticipantLinkMethod::JoinLink);
        } else {
            $participant = new CompetitionParticipant(
                id: Uuid::uuid7(),
                name: $request->typedName,
                country: null,
                competition: $competition,
                source: ParticipantSource::Manual,
            );
            $this->participantRepository->save($participant);
        }

        if ($competition->registrationManaged && $participant->registrationStatus === null) {
            $participant->register(RegistrationStatus::Reserved, $now);
        }

        if ($participant->effectiveRegistrationStatus() === RegistrationStatus::Waitlisted) {
            $participant->promoteFromWaitlist();
        }

        if ($request->player !== null) {
            $participant->confirmOnlineLink($now);
        }

        return $participant;
    }

    private function enterOpenSoloRounds(Competition $competition, CompetitionParticipant $participant, DateTimeImmutable $now): void
    {
        foreach ($this->onlineRoundRepository->ofCompetition($competition->id->toString()) as $onlineRound) {
            $round = $onlineRound->round;

            if ($round->category !== RoundCategory::Solo || RoundClock::fromRound($round, $now)->hasEnded()) {
                continue;
            }

            if ($this->participantRoundRepository->findOfParticipantInRound($participant->id->toString(), $round->id->toString()) === null) {
                $this->participantRoundRepository->save(new CompetitionParticipantRound(Uuid::uuid7(), $participant, $round));
            }
        }
    }

    private function letIn(
        OnlineCheckInRequest $request,
        CompetitionParticipant $participant,
        Player $host,
        DateTimeImmutable $now,
        bool $created,
        null|CompetitionParticipant $replaced = null,
        bool $linkedAccount = false,
    ): void {
        if ($participant->onlineToken === null) {
            $participant->assignOnlineToken(OnlineToken::generate(), $now);
        }

        if ($participant->checkedInAt === null) {
            $participant->checkIn($now);
        }

        $request->accept($participant, $host, $now, $created, $replaced, $linkedAccount);
    }
}
