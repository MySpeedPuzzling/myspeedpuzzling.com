<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueLinkParticipant;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueUnlinkedPartner;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;
use SpeedPuzzling\Web\Value\League\LeaguePartnerLeftOut;
use SpeedPuzzling\Web\Value\League\LeagueWarningKind;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The reader's `partner_not_linked` warnings (one per entry and night) as people: who plays with a team without being
 * linked to it, once each, and who of them belongs to it clearly. Pure - nobody is linked by a name; a name only joins
 * the participants one person has in the league's events, within one team.
 */
final class LeagueUnlinkedPartners
{
    /**
     * @param array<string, LeagueLinkParticipant> $participants the people of the events the viewer manages, by id
     * @param array<string, array<string, true>> $refused participant id => teams it was told "Not this team" for
     *
     * @return list<LeagueUnlinkedPartner> by team name, then by name
     */
    public static function of(LeagueView $view, LeagueIdentity $identity, array $participants, array $refused): array
    {
        /** @var array<string, array<string, true>> $teamsOf participant id => team ids */
        $teamsOf = [];
        /** @var array<string, array<string, true>> $teamsOfPlayer the same of a MySpeedPuzzling player, over the events */
        $teamsOfPlayer = [];

        foreach ($view->result->warnings as $warning) {
            if ($warning->kind !== LeagueWarningKind::PartnerNotLinked || $warning->entrantId === null) {
                continue;
            }

            foreach ($warning->participantIds as $participantId) {
                $teamsOf[$participantId][$warning->entrantId] = true;
                $playerId = ($participants[$participantId] ?? null)?->playerId;

                if ($playerId !== null) {
                    $teamsOfPlayer[$playerId][$warning->entrantId] = true;
                }
            }
        }

        /** @var array<string, array<string, array{name: string, ids: non-empty-list<string>, events: array<string, true>, leftOut: null|LeaguePartnerLeftOut, others: list<string>}>> $people team id => person */
        $people = [];

        foreach ($teamsOf as $participantId => $teams) {
            $participantId = (string) $participantId;
            $participant = $participants[$participantId] ?? null;

            if ($participant?->playerId !== null) {
                $teams += $teamsOfPlayer[$participant->playerId];
            }

            foreach (array_keys($teamsOf[$participantId]) as $entrantId) {
                $entrantId = (string) $entrantId;
                $others = array_values(array_filter(array_map(strval(...), array_keys($teams)), static fn (string $id): bool => $id !== $entrantId));
                $leftOut = match (true) {
                    $participant === null => LeaguePartnerLeftOut::OtherEvent,
                    isset($refused[$participantId][$entrantId]) => LeaguePartnerLeftOut::Refused,
                    $others !== [] => LeaguePartnerLeftOut::TwoTeams,
                    default => null,
                };
                // Namesakes of one event are two people
                $key = ($leftOut->value ?? '') . '|' . ($participant !== null ? ParticipantNameKey::of($participant->name) : $participantId);

                if (isset($people[$entrantId][$key]['events'][$participant->competitionId ?? ''])) {
                    $key .= '|' . $participantId;
                }

                $person = $people[$entrantId][$key] ?? null;
                $people[$entrantId][$key] = [
                    'name' => $participant->name ?? '',
                    'ids' => [...($person['ids'] ?? []), $participantId],
                    'events' => ($person['events'] ?? []) + [$participant->competitionId ?? '' => true],
                    'leftOut' => $leftOut,
                    'others' => array_values(array_unique([...($person['others'] ?? []), ...$others])),
                ];
            }
        }

        // A pair has two people: with a third one (a stand-in, a partner changed mid-season) the organiser decides
        $regulars = $view->category === RoundCategory::Duo && $people !== [] ? self::regulars($identity, $participants) : null;
        $partners = [];

        foreach ($people as $entrantId => $ofTeam) {
            $entrantId = (string) $entrantId;
            $clear = array_filter($ofTeam, static fn (array $person): bool => $person['leftOut'] === null);
            $clearNames = array_fill_keys(array_map(static fn (array $person): string => ParticipantNameKey::of($person['name']), $clear), true);
            $pairFull = $regulars !== null && count(array_diff_key($regulars[$entrantId] ?? [], $clearNames)) + count($clear) > 2;

            foreach ($ofTeam as $person) {
                $partners[] = new LeagueUnlinkedPartner(
                    $entrantId,
                    $person['ids'],
                    $person['name'],
                    $person['leftOut'] ?? ($pairFull ? LeaguePartnerLeftOut::PairFull : null),
                    $person['others'],
                );
            }
        }

        $teamName = static fn (LeagueUnlinkedPartner $partner): string => ParticipantNameKey::of($view->teams[$partner->entrantId]->name ?? '');
        usort($partners, static fn (LeagueUnlinkedPartner $a, LeagueUnlinkedPartner $b): int => [$teamName($a), $a->entrantId, $a->name] <=> [$teamName($b), $b->entrantId, $b->name]);

        return $partners;
    }

    /**
     * The people linked to each team (stored or derived, stand-ins left out), by name.
     *
     * @param array<string, LeagueLinkParticipant> $participants
     *
     * @return array<string, array<string, true>> team id => name keys
     */
    private static function regulars(LeagueIdentity $identity, array $participants): array
    {
        $regulars = [];

        foreach ($participants as $participant) {
            foreach ($identity->teamsOf($participant->participantId) as $team) {
                if ($team['substitute'] === false) {
                    $regulars[$team['entrantId']][ParticipantNameKey::of($participant->name)] = true;
                }
            }
        }

        return $regulars;
    }
}
