<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Query\GetLeaguePlacesOfEvent;
use SpeedPuzzling\Web\Results\LeagueManage\EventLeaguePlaces;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * "These are the Old Mill nights of …" (creation-wizard.md "A league", J5): a league whose places are events of their
 * own - the wizard makes one per place - looks like one event to whoever opens one of them, and its details (location,
 * registration link, logo) get typed for the whole league. Said on the event's Overview and its edit form whenever the
 * league's regular nights span more than one event and this event's nights have a place; an event holding every place
 * of the league (places as sides, J16) or nights without a place says nothing. The league's data only - no storage.
 * Other events are named and linked only when the viewer may edit them, else counted; the league is linked only with
 * LEAGUE_EDIT.
 */
readonly final class EventLeaguePlacesNotes
{
    public function __construct(
        private GetLeaguePlacesOfEvent $getLeaguePlacesOfEvent,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @return list<EventLeaguePlaces>
     */
    public function of(string $competitionId): array
    {
        $leagues = [];

        foreach ($this->getLeaguePlacesOfEvent->of($competitionId) as $row) {
            $leagues[$row['league_id']]['name'] = $row['league_name'];
            $leagues[$row['league_id']]['events'][$row['competition_id']]['name'] = $row['competition_name'];
            $leagues[$row['league_id']]['events'][$row['competition_id']]['places'][] = LeaguePlaceName::normalize($row['place']);
        }

        $notes = [];

        foreach ($leagues as $leagueId => $league) {
            $own = $league['events'][$competitionId] ?? null;

            if ($own === null || count($league['events']) < 2 || in_array(null, $own['places'], true)) {
                continue;
            }

            /** @var non-empty-list<string> $places */
            $places = self::unique($own['places']);
            $ownKeys = array_map(LeaguePlaceName::key(...), $places);
            $otherEvents = [];
            $hidden = 0;

            foreach ($league['events'] as $otherId => $event) {
                if ($otherId === $competitionId) {
                    continue;
                }

                $otherPlaces = array_values(array_filter(
                    self::unique(array_values(array_filter($event['places'], static fn (null|string $place): bool => $place !== null))),
                    static fn (string $place): bool => in_array(LeaguePlaceName::key($place), $ownKeys, true) === false,
                ));

                if ($this->authorizationChecker->isGranted(CompetitionEditVoter::COMPETITION_EDIT, (string) $otherId)) {
                    $otherEvents[] = ['competitionId' => (string) $otherId, 'name' => $otherPlaces !== [] ? implode(', ', $otherPlaces) : $event['name']];
                } else {
                    $hidden += max(1, count($otherPlaces));
                }
            }

            $notes[] = new EventLeaguePlaces(
                leagueId: (string) $leagueId,
                leagueName: $league['name'],
                leagueEditable: $this->authorizationChecker->isGranted(LeagueEditVoter::LEAGUE_EDIT, (string) $leagueId),
                places: $places,
                otherEvents: $otherEvents,
                otherPlacesHidden: $hidden,
            );
        }

        return $notes;
    }

    /**
     * @param list<null|string> $places
     *
     * @return list<string> each place once (compared as LeaguePlaceName does), in order
     */
    private static function unique(array $places): array
    {
        $unique = [];

        foreach ($places as $place) {
            if ($place !== null) {
                $unique[LeaguePlaceName::key($place)] ??= $place;
            }
        }

        return array_values($unique);
    }
}
