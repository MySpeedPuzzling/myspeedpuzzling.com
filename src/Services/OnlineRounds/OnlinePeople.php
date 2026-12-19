<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Query\GetPublicParticipantNames;
use SpeedPuzzling\Web\Query\OfficialEntrantsView;
use SpeedPuzzling\Web\Query\GetLoungeMessages;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Value\LiveKitIdentity;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * Who is who in an online event - the one place that decides what a viewer may know of the people in it
 * (docs/features/online-competitions/venue-parts.md §1 "The card's data"). Every shared answer and every video room
 * carries ids only; names, flags and pictures come from here, decided on the server for the one who asks:
 *
 * - forParticipant(): the holder of a personal link. The viewer is the player linked to the LINK's participant, never the
 *   session's; a guest sees what a signed-out visitor sees. Only whom the page may meet (venue.md §2.7): themselves, their
 *   own pair or team, the guests on air in the round's studio, whoever a host let speak in the hall, whose camera the
 *   lounge of the day shows to this viewer while they may be in it (LoungeVenue::forViewer() `cameras`, F2), and - when the round's "Participants see each other" is on
 *   - the participants of the rounds the link's participant is entered in. `self` names the link's participant, so a
 *   second screen does not count its own camera among the others. Besides them, with `video` null, everybody entered in
 *   the link's round, marked `boardOnly`: the live board names them (venue-parts.md §2) - a page shows or plays nobody by that.
 *   And, marked `loungeOnly` with `video` null, the people of the lounge of the link's day (venue-parts.md §4): everybody
 *   entered in one of the day's online rounds and whoever wrote in its chat - the chat, the hands and the voices carry ids
 *   only. Blocked missing, private masked, as everywhere here.
 * - forOrganiser(): everybody, by the organiser's names - as in the control room.
 * - forPublic(): the public watch page, what a signed-out visitor may see - only the guests of this round's studio.
 *
 * A person is `{id, name, country, avatar, video}`: `id` the participant, `video` the id they carry in the live video
 * rooms of the round's day (null before their first key) - a page knows a camera or a voice by it. Three cases:
 * - shown: name, flag, avatar;
 * - a private player the viewer may not see: the name the official results show (OfficialEntrantsView::entrant()) and the
 *   organiser's flag, nothing of the profile - no player id, no code, no avatar address;
 * - blocked by the viewer, with the rest of their pair or team in the round (one camera shows both), never the viewer's
 *   own line-up: missing. **A page draws nobody who is missing here.**
 *
 * `hosts` are the moderators by their video id (RealtimeKit only: LiveKit, our own server, carries a host's name
 * itself): `{video, name}`, the name null for a private one, a blocked one missing - the page keeps a missing host's
 * voice (the instructions of the round) without a name or a camera.
 *
 * A player's own switches count at the next read: no cache holds a decision (OnlinePeopleDirectory keeps the raw rows
 * for 3 s and forgets them when a change is signalled).
 *
 * @phpstan-import-type OnlinePersonRow from GetOnlinePeople
 * @phpstan-import-type OnlineDirectory from GetOnlinePeople
 * @phpstan-type OnlinePerson array{id: string, name: string, country: null|string, avatar: null|string, video: null|string, boardOnly?: true, loungeOnly?: true}
 * @phpstan-type OnlineHost array{video: string, name: null|string}
 * @phpstan-type OnlinePeopleAnswer array{people: list<OnlinePerson>, hosts: list<OnlineHost>}
 */
final readonly class OnlinePeople
{
    public const string AVATAR_PRESET = 'puzzle_small';

    public function __construct(
        private OnlinePeopleDirectory $directory,
        private GetOnlinePeople $getOnlinePeople,
        private GetPublicParticipantNames $getPublicParticipantNames,
        private LiveVideoSettings $liveVideoSettings,
        private ImageThumbnailTwigExtension $imageThumbnail,
        private LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private LoungeDays $loungeDays,
        private GetLoungeMessages $getLoungeMessages,
        private LoungeVenue $loungeVenue,
        private LoungeAccess $loungeAccess,
    ) {
    }

    /**
     * @return array{people: list<OnlinePerson>, hosts: list<OnlineHost>, self: string}
     */
    public function forParticipant(OnlineAccessContext $access): array
    {
        $viewer = $access->participant->player?->id->toString();
        $self = strtolower($access->participant->id->toString());
        $answer = $this->forViewer($access->competition->id->toString(), $access->round, $viewer === null ? null : strtolower($viewer));
        $met = $this->metBy($self, $access);
        $onTheBoard = $this->onTheBoardOf($access);
        $inTheLounge = $this->inTheLoungeOf($access);
        $people = [];

        foreach ($answer['people'] as $person) {
            if (isset($met[$person['id']])) {
                $people[] = $person;
            } elseif (isset($onTheBoard[$person['id']])) {
                // Named on the live board only - no video id: the page neither shows nor plays them (live_session.js)
                $people[] = [...$person, 'video' => null, 'boardOnly' => true];
            } elseif (isset($inTheLounge[$person['id']])) {
                // Named in the lounge's chat and lists only - no video id either
                $people[] = [...$person, 'video' => null, 'loungeOnly' => true];
            }
        }

        return [
            'people' => $people,
            'hosts' => $answer['hosts'],
            'self' => $self,
        ];
    }

    /**
     * Whom the live board of the link's round names (venue-parts.md §2, OnlineBoard): everybody entered in that round -
     * the board is the same answer for everybody in it and carries ids only, the names come from here, decided for this
     * viewer like every other (blocked missing, private masked). Not whom the page may meet: their `video` is null.
     *
     * @return array<string, true> by participant id
     */
    private function onTheBoardOf(OnlineAccessContext $access): array
    {
        if ($access->round === null) {
            return [];
        }

        $roundId = strtolower($access->round->id->toString());
        $named = [];

        foreach ($this->directory->of($access->competition->id->toString())['people'] as $row) {
            if (in_array($roundId, $row['rounds'], true)) {
                $named[$row['id']] = true;
            }
        }

        return $named;
    }

    /**
     * The people of the lounge of the link's day: entered in one of the day's online rounds, or a writer in its chat
     *
     * @return array<string, true> by participant id
     */
    private function inTheLoungeOf(OnlineAccessContext $access): array
    {
        if ($access->round === null) {
            return [];
        }

        $day = $this->loungeDays->ofRound($access->round);

        if ($day === null) {
            return [];
        }

        $roundIds = $day->roundIds();
        $named = [];

        foreach ($this->directory->of($access->competition->id->toString())['people'] as $row) {
            if (array_intersect($roundIds, $row['rounds']) !== []) {
                $named[$row['id']] = true;
            }
        }

        foreach ($this->getLoungeMessages->writersOf($day->scope) as $writer) {
            $named[$writer] = true;
        }

        return $named;
    }

    /**
     * Whom the link's participant may meet in the video of the round: by participant id
     *
     * @return array<string, true>
     */
    private function metBy(string $self, OnlineAccessContext $access): array
    {
        $met = [$self => true];
        $round = $access->round;

        if ($round === null) {
            return $met;
        }

        $roundId = strtolower($round->id->toString());
        $people = $this->directory->of($access->competition->id->toString())['people'];
        $own = null;

        foreach ($people as $row) {
            if ($row['id'] === $self) {
                $own = $row;
            }
        }

        $ownTeam = $own['teams'][$roundId] ?? null;
        $ownRounds = $own['rounds'] ?? [];
        $seeEachOther = $access->onlineRound?->participantsSeeEachOther === true;

        foreach ($this->getOnlinePeople->guestsOnAirOf($roundId) as $guest) {
            $met[$guest] = true;
        }

        // Heard by everybody in the hall (LiveVideoVoices) - by their number of the day (RealtimeKit) or `p:{participant}`
        // (LiveKit, LiveVideoKeys::identityOf())
        $voices = $this->liveVideoVoiceRepository->voicesOf(LiveVideoScope::hall($round)->value);
        $day = LiveVideoScope::day($round);

        foreach ($people as $row) {
            if (
                ($ownTeam !== null && ($row['teams'][$roundId] ?? null) === $ownTeam)
                || in_array('p:' . $row['id'], $voices, true)
                || (isset($row['numbers'][$day]) && in_array($row['numbers'][$day], $voices, true))
                || ($seeEachOther && array_intersect($row['rounds'], $ownRounds) !== [])
            ) {
                $met[$row['id']] = true;
            }
        }

        // A camera the lounge of the link's day shows (F2, LoungeVenue - the cameras this viewer may see: nothing that might
        // show a puzzle they still solve today; their blocks are left out by forViewer() of this class): its picture needs
        // the video id - only for whom may be in the lounge now (somebody still solving meets nobody new by it: their
        // round's strip would show them)
        $loungeDay = $this->loungeDays->ofRound($round);

        if ($loungeDay !== null && $this->loungeAccess->refusal($access, $loungeDay) === null) {
            foreach ($this->loungeVenue->forViewer($loungeDay, [], $self)['cameras'] as $camera) {
                $met[$camera['id']] = true;
            }
        }

        return $met;
    }

    /**
     * Whom the holder of the link does not see, by the ids of LiveKit's rooms - only for pages opened before this answer
     * existed (LiveVideoKey::$hidden, docs/TODO.md: goes with it)
     *
     * @return list<string>
     */
    public function blockedIdentitiesOf(OnlineAccessContext $access): array
    {
        $viewer = $access->participant->player?->id->toString();

        if ($viewer === null) {
            return [];
        }

        $blocked = $this->getOnlinePeople->relationsOf(strtolower($viewer))['blocked'];

        if ($blocked === []) {
            return [];
        }

        $people = $this->directory->of($access->competition->id->toString())['people'];

        return array_map(
            static fn (string $participantId): string => LiveKitIdentity::participant($participantId),
            array_keys(self::hiddenParticipants($people, $access->round, strtolower($viewer), $blocked)),
        );
    }

    /**
     * @return OnlinePeopleAnswer
     */
    public function forPublic(CompetitionRound $round): array
    {
        $guests = $this->getOnlinePeople->guestsOfStudio($round->id->toString());
        $answer = $this->forViewer($round->competition->id->toString(), $round, null);

        return [
            'people' => array_values(array_filter($answer['people'], static fn (array $person): bool => in_array($person['id'], $guests, true))),
            'hosts' => $answer['hosts'],
        ];
    }

    /**
     * The organiser sees everybody by the names they typed; a picture only of a profile everybody may see
     *
     * @return OnlinePeopleAnswer
     */
    public function forOrganiser(CompetitionRound $round): array
    {
        $directory = $this->directory->of($round->competition->id->toString());

        return [
            'people' => array_map(fn (array $row): array => [
                'id' => $row['id'],
                'name' => $row['name'],
                'country' => $row['country'] ?? ($row['isPrivate'] ? null : $row['playerCountry']),
                'avatar' => $this->avatar($row['isPrivate'] ? null : $row['playerAvatar']),
                'video' => $this->videoIdOf($row, $round),
            ], $directory['people']),
            'hosts' => $this->hosts($directory, static fn (): bool => true, []),
        ];
    }

    /**
     * @return OnlinePeopleAnswer
     */
    private function forViewer(string $competitionId, null|CompetitionRound $round, null|string $viewerPlayerId): array
    {
        $directory = $this->directory->of($competitionId);
        $relations = $viewerPlayerId === null ? ['blocked' => [], 'revealed' => []] : $this->getOnlinePeople->relationsOf($viewerPlayerId);
        $names = $this->getPublicParticipantNames->ofEvent($competitionId);
        $hidden = self::hiddenParticipants($directory['people'], $round, $viewerPlayerId, $relations['blocked']);
        $people = [];

        foreach ($directory['people'] as $row) {
            if (isset($hidden[$row['id']])) {
                continue;
            }

            $entrant = OfficialEntrantsView::entrant(
                $row['name'],
                $row['country'],
                $row['playerId'],
                $row['playerCode'],
                $row['playerCountry'],
                $row['playerAvatar'],
                $row['isPrivate'] && in_array($row['playerId'], $relations['revealed'], true) === false,
                $viewerPlayerId,
                $names,
                $row['playerName'],
            );

            $people[] = [
                'id' => $row['id'],
                'name' => $entrant->playerName,
                'country' => $entrant->playerCountry?->name,
                'avatar' => $this->avatar($entrant->playerAvatar),
                'video' => $this->videoIdOf($row, $round),
            ];
        }

        return [
            'people' => $people,
            'hosts' => $this->hosts(
                $directory,
                static fn (string $playerId): bool => $playerId === $viewerPlayerId || in_array($playerId, $relations['revealed'], true),
                $relations['blocked'],
            ),
        ];
    }

    /**
     * The participants the viewer blocked, with everybody in a pair or team with one of them in the round - except the
     * viewer's own line-up
     *
     * @param list<OnlinePersonRow> $people
     * @param list<string> $blocked player ids
     * @return array<string, true> by participant id
     */
    public static function hiddenParticipants(array $people, null|CompetitionRound $round, null|string $viewerPlayerId, array $blocked): array
    {
        if ($blocked === []) {
            return [];
        }

        $roundId = strtolower($round?->id->toString() ?? '');
        $ownTeams = [];
        $blockedTeams = [];

        foreach ($people as $row) {
            $team = $row['teams'][$roundId] ?? null;

            if ($team !== null && $row['playerId'] === $viewerPlayerId) {
                $ownTeams[$team] = true;
            }

            if ($team !== null && in_array($row['playerId'], $blocked, true)) {
                $blockedTeams[$team] = true;
            }
        }

        $hidden = [];

        foreach ($people as $row) {
            $team = $row['teams'][$roundId] ?? null;

            if ($team !== null && isset($ownTeams[$team])) {
                continue;
            }

            if (in_array($row['playerId'], $blocked, true) || ($team !== null && isset($blockedTeams[$team]))) {
                $hidden[$row['id']] = true;
            }
        }

        return $hidden;
    }

    /**
     * @param OnlineDirectory $directory
     * @param callable(string): bool $isRevealed may the viewer see this private player?
     * @param list<string> $blocked player ids
     * @return list<OnlineHost>
     */
    private function hosts(array $directory, callable $isRevealed, array $blocked): array
    {
        if ($this->liveVideoSettings->isRealtimeKit() === false) {
            return [];
        }

        $hosts = [];

        foreach ($directory['hosts'] as $host) {
            if (in_array($host['playerId'], $blocked, true)) {
                continue;
            }

            $hosts[] = [
                'video' => LiveVideoIdentity::host($host['publicId']),
                'name' => $host['isPrivate'] && $isRevealed($host['playerId']) === false
                    ? null
                    : PlayerDisplayName::of($host['playerName'], $host['playerCode']),
            ];
        }

        return $hosts;
    }

    /**
     * @param OnlinePersonRow $row
     */
    private function videoIdOf(array $row, null|CompetitionRound $round): null|string
    {
        if ($this->liveVideoSettings->isRealtimeKit() === false) {
            return LiveKitIdentity::participant($row['id']);
        }

        return $round === null ? null : ($row['numbers'][LiveVideoScope::day($round)] ?? null);
    }

    private function avatar(null|string $path): null|string
    {
        return $path === null ? null : $this->imageThumbnail->thumbnailUrl($path, self::AVATAR_PRESET);
    }
}
