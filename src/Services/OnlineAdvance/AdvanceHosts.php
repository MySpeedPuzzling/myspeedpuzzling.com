<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Security\OnlineRoundsVoter;
use SpeedPuzzling\Web\Value\OnlineAdvanceReleaseProblem;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The hosts' side of "Solve in advance" (docs/features/online-competitions/venue-parts.md §7): whose round it is, and
 * which runs wait for them. Everything of a run that is not official yet is read here and nowhere else - the pages of this
 * service ask OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE first (OnlineEntryMediaReadersTest).
 */
final readonly class AdvanceHosts
{
    public const string TO_CHECK = 'to_check';
    public const string ACCEPTED = 'accepted';
    public const string GOING = 'going';
    public const string NOT_SENT = 'not_sent';
    public const string OFFICIAL = 'official';
    public const string REFUSED = 'refused';
    public const string DROPPED = 'dropped';

    public const array LISTS = [self::TO_CHECK, self::ACCEPTED, self::GOING, self::NOT_SENT, self::OFFICIAL, self::REFUSED, self::DROPPED];

    public function __construct(
        private CompetitionRoundRepository $competitionRoundRepository,
        private OnlineRoundRepository $onlineRoundRepository,
        private OnlineAdvanceRunRepository $runRepository,
        private AdvanceRunResult $advanceRunResult,
        private AdvanceRunGoing $advanceRunGoing,
        private CompetitionParticipantRoundRepository $participantRoundRepository,
        private AuthorizationCheckerInterface $authorizationChecker,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws CompetitionRoundNotFound
     * @throws OnlineRoundNotFound
     * @throws AccessDeniedException
     */
    public function onlineRound(string $roundId): OnlineRound
    {
        $round = $this->competitionRoundRepository->get($roundId);

        if ($this->authorizationChecker->isGranted(OnlineRoundsVoter::ONLINE_ROUNDS_MANAGE, $round->competition->id->toString()) === false) {
            throw new AccessDeniedException();
        }

        return $this->onlineRoundRepository->ofRound($round->id->toString()) ?? throw new OnlineRoundNotFound();
    }

    /**
     * Every run of the round, broken ones too - a run that was only prepared has nothing to show yet
     *
     * @return array<string, list<array{run: OnlineAdvanceRun, name: string, result: null|string, sent: null|string, try: int, tries: int}>> list => the newest first
     */
    public function lists(string $roundId): array
    {
        $runs = array_values(array_filter($this->runRepository->ofRound($roundId), static fn (OnlineAdvanceRun $run): bool => $run->startedAtMs !== null));
        $tries = [];

        foreach ($runs as $run) {
            $tries[$run->onlineEntry->id->toString()][] = $run;
        }

        $lists = array_fill_keys(self::LISTS, []);

        foreach ($runs as $run) {
            $own = $tries[$run->onlineEntry->id->toString()];
            $lists[$this->listOf($run)][] = [
                'run' => $run,
                'name' => $this->nameOf($run),
                'result' => $this->advanceRunResult->of($run)['text'] ?? null,
                'sent' => $this->advanceRunResult->beforeTheCorrection($run),
                'try' => count($own) - (int) array_search($run, $own, true),
                'tries' => count($own),
            ];
        }

        // Who waits longest is checked first - since the sending, however early they solved it
        usort($lists[self::TO_CHECK], static fn (array $a, array $b): int => [$a['run']->sentAt, $a['run']->id->toString()] <=> [$b['run']->sentAt, $b['run']->id->toString()]);

        return $lists;
    }

    /**
     * Accepted, the round over, and still not official: what stands in the way (release_problem) - for the results desk, where
     * the host waits for them
     *
     * @return list<array{name: string, problem: OnlineAdvanceReleaseProblem}>
     */
    public function couldNotComeIn(string $roundId): array
    {
        $problems = [];

        foreach ($this->runRepository->heldOfRound($roundId) as $run) {
            if ($run->releaseProblem !== null) {
                $problems[] = ['name' => $this->nameOf($run), 'problem' => $run->releaseProblem];
            }
        }

        return $problems;
    }

    public function listOf(OnlineAdvanceRun $run): string
    {
        // Left behind on the clock and another try given: nobody solves it any more, whatever its time says - unless they came back
        if ($run->status === OnlineAdvanceRunStatus::Running && $run->anotherTryAt !== null) {
            return $this->advanceRunGoing->isGoing($run) ? self::GOING : self::DROPPED;
        }

        return match ($run->status) {
            OnlineAdvanceRunStatus::Sent => self::TO_CHECK,
            OnlineAdvanceRunStatus::Accepted => $run->releasedAt === null ? self::ACCEPTED : self::OFFICIAL,
            OnlineAdvanceRunStatus::Refused => self::REFUSED,
            OnlineAdvanceRunStatus::Dropped => self::DROPPED,
            // Closing the page does not stop the clock; after its end nobody can finish it any more, only send it
            default => $run->hasRunOut(RoundClock::milliseconds($this->clock->now())) ? self::NOT_SENT : self::GOING,
        };
    }

    /**
     * The event's own name of the person, or of the pair/team - hosts see it on every page of theirs
     */
    public function nameOf(OnlineAdvanceRun $run): string
    {
        $entry = $run->onlineEntry->entry;

        if ($entry->team === null) {
            return $entry->participant->name;
        }

        return $entry->team->name ?? implode(', ', array_map(
            static fn (CompetitionParticipantRound $member): string => $member->participant->name,
            $this->participantRoundRepository->findByTeam($entry->team),
        ));
    }
}
