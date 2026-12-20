<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineCheckInRequestNotFound;
use SpeedPuzzling\Web\Exceptions\VenueAnswerRefused;
use SpeedPuzzling\Web\Exceptions\VenueTogetherNotConfirmed;
use SpeedPuzzling\Web\Message\ConfirmVenuePartners;
use SpeedPuzzling\Web\Message\SignalOnlineEventPeopleChanged;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Results\VenueCheckInAnswer;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamPlanner;
use SpeedPuzzling\Web\Services\OnlineVenue\VenueTeamWriter;
use SpeedPuzzling\Web\Value\RegistrationStatus;
use SpeedPuzzling\Web\Value\VenueAnswerRefusal;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * A host's word about the partners of somebody who is in already (docs/features/online-competitions/venue-parts.md §9),
 * under the event's participants lock, every check before the first write:
 * - **Yes**: the pairs/teams are made as the host chose them (VenueTeamPlanner::byHost(), VenueTeamWriter) and become part
 *   of the check-in - a take-back undoes them like those it made itself. A round where the host chose nobody, and a **no**,
 *   leave the person in it as they are, without a partner when they have none ("Without a partner" in the attendance view).
 * - While the round runs the pair is made too and starts on the round's clock (one that plays already only once the host
 *   confirmed what they read, VenueTogetherNotConfirmed); one that is over stays as it is, the
 *   question is closed and the host told.
 * - Whom they name themselves stands above the form that put them into their pair/team: a yes takes them out of it, and who
 *   stays there with nobody is told (VenueTeamPlanner::leaves(), VenueCheckInAnswer::$leftAlone). A no leaves it.
 * - The rounds the host was not asked about (ConfirmVenuePartners::$roundIds) wait on.
 * Refused while there is nothing to confirm (any more): answered by another host, taken back, the person removed. The
 * event's open pages read again whom they play with after the commit - a no, too, changes the person's own page.
 */
#[AsMessageHandler]
readonly final class ConfirmVenuePartnersHandler
{
    public function __construct(
        private OnlineCheckInRequestRepository $requestRepository,
        private CompetitionParticipantRepository $participantRepository,
        private VenueTeamPlanner $teamPlanner,
        private VenueTeamWriter $teamWriter,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineCheckInRequestNotFound
     * @throws CompetitionParticipantNotFound
     * @throws VenueAnswerRefused
     * @throws VenueTogetherNotConfirmed
     */
    public function __invoke(ConfirmVenuePartners $message): VenueCheckInAnswer
    {
        $request = $this->requestRepository->getOfCompetition($message->competitionId, $message->requestId);
        // As it is now: another host may have answered before the lock was ours
        $this->requestRepository->refresh($request);
        $participant = $request->participant;
        $open = $request->teamsToConfirm();
        $teams = $message->roundIds === null ? $open : array_values(array_filter($open, static fn (VenueTeam $team): bool => in_array($team->roundId, $message->roundIds, true)));

        if ($participant === null || $teams === []) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NotPending);
        }

        $this->participantRepository->refresh($participant);

        if ($participant->isDeleted() || $participant->checkedInAt === null) {
            throw new VenueAnswerRefused(VenueAnswerRefusal::NotPending);
        }

        $answered = $message->accept
            ? $this->teamPlanner->byHost($request->competition, $participant, $participant->name, [], null, $request->player, $teams, $message->partners, $message->partnerNames, $this->clock->now(), $message->together)
            : ['plans' => [], 'unchanged' => [], 'alone' => array_map(static fn (VenueTeam $team): string => $team->roundId, $teams)];

        $made = $this->teamWriter->write($answered['plans'], $participant, $request->player, byHost: true, typedAt: $request->createdAt, registration: $request->competition->registrationManaged ? RegistrationStatus::Reserved : null);
        $waitOn = array_map(static fn (VenueTeam $team): string => $team->roundId, array_filter($open, static fn (VenueTeam $team): bool => in_array($team, $teams, true) === false));
        $request->partnersAnswered([...$made->notMade, ...$waitOn], $answered['alone'], $made->cameWith);
        $this->messageBus->dispatch(new SignalOnlineEventPeopleChanged($request->competition->id->toString(), boardToo: $made->leftAlone !== []), [new DispatchAfterCurrentBusStamp()]);

        // A no to their own word: the pair a form made stays, and that is what the host reads
        $stays = $message->accept ? [] : array_intersect_key($this->teamWriter->partnersOf($participant, $this->clock->now()), array_flip(array_map(static fn (VenueTeam $team): string => $team->roundId, $teams)));

        return new VenueCheckInAnswer($participant->id->toString(), $participant->name, changedTokens: array_values(array_unique([...$made->changedTokens, ...($participant->onlineToken !== null ? [$participant->onlineToken] : [])])), partners: $made->partners, endedRounds: $answered['unchanged'], leftAlone: $made->leftAlone, stays: array_values(array_unique(array_merge(...array_column($stays, 'names')))));
    }
}
