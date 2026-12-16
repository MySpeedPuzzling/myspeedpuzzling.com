<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\RoundPeopleNotCopied;
use SpeedPuzzling\Web\Message\ApplyParticipantSheetChanges;
use SpeedPuzzling\Web\Message\CopyRoundPeople;
use SpeedPuzzling\Web\Query\GetParticipantsSheetVersion;
use SpeedPuzzling\Web\Results\AppliedParticipantSheetChanges;
use SpeedPuzzling\Web\Results\RoundPeople\AddedRoundPerson;
use SpeedPuzzling\Web\Results\RoundPeople\CopiedRoundPeople;
use SpeedPuzzling\Web\Results\RoundPeople\RoundPeopleOfRound;
use SpeedPuzzling\Web\Results\RoundPeople\SkippedRoundPeople;
use SpeedPuzzling\Web\Results\SheetGroupOutcome;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\SiteSnapshot;
use SpeedPuzzling\Web\Services\ParticipantImport\SiteSnapshotReader;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Plan\RoundPeopleCopyPlanner;
use SpeedPuzzling\Web\Services\ParticipantsSheet\RoundPeopleLeagueGuard;
use SpeedPuzzling\Web\Value\ParticipantImportRound;
use SpeedPuzzling\Web\Value\RoundPeopleSkipReason;
use SpeedPuzzling\Web\Value\SheetChange;
use SpeedPuzzling\Web\Value\SheetChangeGroup;
use SpeedPuzzling\Web\Value\SheetChangeStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Plans under the event's lock (RoundPeopleCopyPlanner, RoundPeopleLeagueGuard - reads only) and hands the additions to
 * the participants sheet's one write message, nested in this transaction and under the same lock: a `place` change
 * from `out` / `in` into the pair/team per person, one group per pair/team - so one that is refused leaves the others
 * alone and is answered as left out (NotSaved). A dry run goes the same way as a dry run of that message, so its answer
 * is what the real one would do.
 */
#[AsMessageHandler]
readonly final class CopyRoundPeopleHandler
{
    public function __construct(
        private GetParticipantsSheetVersion $getVersion,
        private SiteSnapshotReader $siteSnapshotReader,
        private RoundPeopleLeagueGuard $leagueGuard,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws RoundPeopleNotCopied
     */
    public function __invoke(CopyRoundPeople $message): CopiedRoundPeople
    {
        $competitionId = strtolower($message->competitionId);
        $site = $this->siteSnapshotReader->read($competitionId, [], $this->getVersion->ofCompetition($competitionId));
        $source = $this->round($site, $message->roundId);
        $targets = $this->targets($site, $source, $message->targetRoundIds);
        $only = $message->onlyParticipantIds !== null ? array_map(strtolower(...), $message->onlyParticipantIds) : null;
        $planner = new RoundPeopleCopyPlanner($site);

        $rounds = $this->leagueGuard->keepLeagueTeams(
            array_map(static fn (ParticipantImportRound $target): RoundPeopleOfRound => $planner->plan($source, $target, $only), $targets),
            $site,
        );

        $groups = [];
        foreach ($rounds as $round) {
            /** @var array<string, non-empty-list<SheetChange>> $changes */
            $changes = [];
            foreach ($round->added as $person) {
                $changes[$person->teamId][] = SheetChange::place($person->participantId, $round->roundId, $person->from, SheetChange::teamPlace($person->teamId));
            }

            foreach ($changes as $teamId => $ofTeam) {
                // A pair/team belongs to one round - its id names the group
                $groups[] = new SheetChangeGroup($teamId, $ofTeam);
            }
        }

        if ($groups === []) {
            return new CopiedRoundPeople($message->dryRun, $competitionId, $source->id, $rounds);
        }

        $applied = $this->messageBus->dispatch(new ApplyParticipantSheetChanges(
            competitionId: $competitionId,
            actingPlayerId: $message->actingPlayerId,
            changesetId: $message->dryRun ? null : Uuid::uuid7()->toString(),
            groups: $groups,
            dryRun: $message->dryRun,
        ))->last(HandledStamp::class)?->getResult();
        assert($applied instanceof AppliedParticipantSheetChanges);

        return new CopiedRoundPeople(
            $message->dryRun,
            $competitionId,
            $source->id,
            self::asAnswered($rounds, $applied),
            $applied->changedTheSheet() ? $applied->versionAfter : null,
        );
    }

    /**
     * @param null|list<string> $roundIds
     * @return list<ParticipantImportRound> in the event's round order
     *
     * @throws RoundPeopleNotCopied
     */
    private function targets(SiteSnapshot $site, ParticipantImportRound $source, null|array $roundIds): array
    {
        if ($source->hasTeams() === false) {
            throw RoundPeopleNotCopied::soloRound($source->name);
        }

        if ($roundIds === null) {
            return array_values(array_filter(
                $site->rounds,
                static fn (ParticipantImportRound $round): bool => $round->id !== $source->id && $round->category === $source->category,
            ));
        }

        $wanted = [];
        foreach ($roundIds as $roundId) {
            $round = $this->round($site, $roundId);

            if ($round->id === $source->id) {
                throw RoundPeopleNotCopied::sameRound();
            }

            if ($round->category !== $source->category) {
                throw RoundPeopleNotCopied::otherCategory($round->name);
            }

            $wanted[$round->id] = true;
        }

        return array_values(array_filter($site->rounds, static fn (ParticipantImportRound $round): bool => isset($wanted[$round->id])));
    }

    private function round(SiteSnapshot $site, string $roundId): ParticipantImportRound
    {
        return $site->round(strtolower($roundId)) ?? throw RoundPeopleNotCopied::unknownRound($roundId);
    }

    /**
     * The plan as the sheet's message answered it - somebody whose group did not go through was not added.
     *
     * @param list<RoundPeopleOfRound> $rounds
     * @return list<RoundPeopleOfRound>
     */
    private static function asAnswered(array $rounds, AppliedParticipantSheetChanges $applied): array
    {
        /** @var array<string, SheetGroupOutcome> $refused team id => outcome */
        $refused = [];
        foreach ($applied->groups as $group) {
            if ($group->status !== SheetChangeStatus::Applied) {
                $refused[$group->id] = $group;
            }
        }

        if ($refused === []) {
            return $rounds;
        }

        return array_map(static fn (RoundPeopleOfRound $round): RoundPeopleOfRound => new RoundPeopleOfRound(
            $round->roundId,
            $round->name,
            array_values(array_filter($round->added, static fn (AddedRoundPerson $person): bool => !isset($refused[$person->teamId]))),
            [
                ...$round->skipped,
                ...array_values(array_map(
                    static fn (AddedRoundPerson $person): SkippedRoundPeople => new SkippedRoundPeople(
                        RoundPeopleSkipReason::NotSaved,
                        $person->sourceTeamId,
                        $person->teamLabel,
                        [['participantId' => $person->participantId, 'name' => $person->name]],
                        $person->teamId,
                        self::reasonOf($refused[$person->teamId]),
                    ),
                    array_filter($round->added, static fn (AddedRoundPerson $person): bool => isset($refused[$person->teamId])),
                )),
            ],
        ), $rounds);
    }

    private static function reasonOf(SheetGroupOutcome $group): null|string
    {
        foreach ($group->changes as $change) {
            if ($change->reason !== null) {
                return $change->reason;
            }
        }

        return null;
    }
}
