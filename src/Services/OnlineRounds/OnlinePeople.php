<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Query\GetPlayerRatingRanking;
use SpeedPuzzling\Web\Query\GetXpProfile;
use SpeedPuzzling\Web\Query\OnlineCallsAnswers;
use SpeedPuzzling\Web\Query\GetPublicParticipantNames;
use SpeedPuzzling\Web\Query\OfficialEntrantsView;
use SpeedPuzzling\Web\Query\GetLoungeMessages;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Twig\ImageThumbnailTwigExtension;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoSettings;
use SpeedPuzzling\Web\Value\LiveVideoIdentity;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\OnlineCallsWhilePuzzling;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who is who in an online event - the one place that decides what a viewer may know of the people in it
 * (docs/features/online-competitions/venue-parts.md §1 "The card's data"). Every shared answer and every video room
 * carries ids only; names, flags and pictures come from here, decided on the server for the one who asks:
 *
 * - forParticipant(): the holder of a personal link. The viewer is the player linked to the LINK's participant, never the
 *   session's; a guest sees what a signed-out visitor sees. Only whom the page may meet (venue.md §2.7): themselves, their
 *   own pair or team, the guests on air in the round's studio, whoever a host let speak in the hall, whose camera the
 *   lounge of the day shows to this viewer while they may be in it (LoungeVenue::forViewer() `cameras`, F2), the others at
 *   the viewer's own lounge table while both sit there (LoungeVenue::tableOf(), F3), and - when the round's "Participants see each other" is on
 *   - the participants of the rounds the link's participant is entered in. `self` names the link's participant, so a
 *   second screen does not count its own camera among the others. `strip: true` marks whom the compete page's strip of
 *   "other participants" may show (stripPeopleOf()): their own pair or team, and - "Participants see each other" - the
 *   others entered in the link's round; nobody met only by a voice or a lounge camera (their camera may show another
 *   round's puzzle - the lounge's own answer decides those, read by read). Besides them, with `video` null, everybody entered in
 *   the link's round, marked `boardOnly`: the live board names them (venue-parts.md §2) - a page shows or plays nobody by that.
 *   And, marked `loungeOnly` with `video` null, the people of the lounge of the link's day (venue-parts.md §4): everybody
 *   entered in one of the day's online rounds and whoever wrote in its chat - the chat, the hands and the voices carry ids
 *   only. Blocked missing, private masked, as everywhere here.
 * - forOrganiser(): everybody, by the organiser's names - as in the control room.
 * - forPublic(): the public watch page, what a signed-out visitor may see - only the guests of this round's studio.
 * - forProgram(): the Broadcast's program page (OBS) - what a signed-out visitor may see of whom the program shows (its
 *   standing guests, its wall, the results' top), no card and no heart.
 *
 * A person is `{id, name, country, avatar, video, following, card}`: `id` the participant, `video` the id they carry in
 * the live video rooms of the round's day (null before their first key) - a page knows a camera or a voice by it,
 * `following` the viewer follows them (a heart, first in lists), `card` a tap opens their card (cardFor(), part B).
 * Three cases:
 * - shown: name, flag, avatar, a card when they take part with an account;
 * - a private player the viewer may not see: the name the official results show (OfficialEntrantsView::entrant()) and the
 *   organiser's flag, nothing of the profile - no player id, no code, no avatar address, no card, never `following`;
 * - blocked by the viewer, with the rest of their pair or team in the round (one camera shows both), never the viewer's
 *   own line-up: missing. **A page draws nobody who is missing here.**
 *
 * `hosts` are the moderators by their video id (none without live video): `{video, name}`, the name null for a
 * private one, a blocked one missing - the page keeps a missing host's voice (the instructions of the round) without a
 * name or a camera.
 *
 * A player's own switches count at the next read: no cache holds a decision (OnlinePeopleDirectory keeps the raw rows
 * for 3 s and forgets them when a change is signalled).
 *
 * @phpstan-import-type OnlinePersonRow from GetOnlinePeople
 * @phpstan-import-type OnlineDirectory from GetOnlinePeople
 * @phpstan-type OnlinePerson array{id: string, name: string, country: null|string, avatar: null|string, video: null|string, following: bool, card: bool, boardOnly?: true, loungeOnly?: true, strip?: true, stripStays?: true, whilePuzzling?: true, cameraConnection?: null|string}
 * @phpstan-type OnlineCard array{id: string, name: string, country: null|string, avatar: null|string, profileUrl: string, level: null|int, rating: null|array{pieces: int, rating: int, rank: int, total: int}}
 * @phpstan-type OnlineHost array{video: string, name: null|string}
 * @phpstan-type OnlinePeopleAnswer array{people: list<OnlinePerson>, hosts: list<OnlineHost>}
 */
final class OnlinePeople implements ResetInterface
{
    public const string AVATAR_PRESET = 'puzzle_small';
    private const array NO_RELATIONS = ['blocked' => [], 'revealed' => [], 'following' => [], 'blockers' => []];

    /**
     * Whose lounge camera a viewer meets and who sits at their table, per lounge and viewer - for the rest of the request
     * only (reset() between requests in worker mode): the venue filter and the refusal are asked once however often the
     * request builds `people`
     *
     * @var array<string, array{cameras: array<string, null|string>, tableMates: list<string>}> "lounge|viewer" => what they meet
     */
    private array $loungeMet = [];

    /**
     * Who blocked a viewer, for the rest of the request only: the strip and the lounge's cameras ask it once together
     *
     * @var array<string, list<string>> viewer player id => blocker ids
     */
    private array $blockersOf = [];

    public function __construct(
        private readonly OnlinePeopleDirectory $directory,
        private readonly GetOnlinePeople $getOnlinePeople,
        private readonly GetPublicParticipantNames $getPublicParticipantNames,
        private readonly LiveVideoSettings $liveVideoSettings,
        private readonly ImageThumbnailTwigExtension $imageThumbnail,
        private readonly LiveVideoVoiceRepository $liveVideoVoiceRepository,
        private readonly LoungeDays $loungeDays,
        private readonly GetLoungeMessages $getLoungeMessages,
        private readonly LoungeVenue $loungeVenue,
        private readonly LoungeAccess $loungeAccess,
        private readonly AdvanceCamera $advanceCamera,
        private readonly GetPlayerRatingRanking $getPlayerRatingRanking,
        private readonly GetXpProfile $getXpProfile,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * The card a tap opens on the compete page (`GET /api/compete/{token}/people/{participantId}/card`, venue-parts.md §1
     * "The card's data"): only of a person this viewer's `people` answer gives `card: true` - anybody else (masked,
     * blocked, a guest, not met, unknown) is null = 404, the same answer for each
     *
     * @return null|OnlineCard
     */
    public function cardFor(OnlineAccessContext $access, string $participantId): null|array
    {
        foreach ($this->forParticipant($access)['people'] as $person) {
            if ($person['id'] === strtolower($participantId) && $person['card']) {
                return $this->card($access->competition->id->toString(), $person);
            }
        }

        return null;
    }

    /**
     * The card for the hosts (`online_live_card`): everybody with an account whose profile everybody may see - a private
     * player's profile stays theirs, the organiser's name is all the hosts have of them
     *
     * @return null|OnlineCard
     */
    public function cardForOrganiser(CompetitionRound $round, string $participantId): null|array
    {
        foreach ($this->forOrganiser($round)['people'] as $person) {
            if ($person['id'] === strtolower($participantId) && $person['card']) {
                return $this->card($round->competition->id->toString(), $person);
            }
        }

        return null;
    }

    /**
     * @param OnlinePerson $person
     * @return null|OnlineCard
     */
    private function card(string $competitionId, array $person): null|array
    {
        $playerId = null;

        foreach ($this->directory->of($competitionId)['people'] as $row) {
            if ($row['id'] === $person['id']) {
                $playerId = $row['playerId'];
            }
        }

        if ($playerId === null) {
            return null;
        }

        // Rating: the 500-piece ladder when they are on it, else their first one - the place among the rated players
        $ratings = $this->getPlayerRatingRanking->allForPlayer($playerId);
        $pieces = isset($ratings[500]) ? 500 : array_key_first($ratings);
        $rating = $pieces === null ? null : [
            'pieces' => $pieces,
            'rating' => (int) round($ratings[$pieces]['elo_rating'] * 1000),
            'rank' => $ratings[$pieces]['rank'],
            'total' => $ratings[$pieces]['total'],
        ];

        try {
            // Who may see this card was decided above, for the link's viewer - not the session's
            $xp = $this->getXpProfile->byPlayerId($playerId);
            $level = $xp->optedOut ? null : $xp->level;
        } catch (PlayerNotFound) {
            return null;
        }

        return [
            'id' => $person['id'],
            'name' => $person['name'],
            'country' => $person['country'],
            'avatar' => $person['avatar'],
            'profileUrl' => $this->urlGenerator->generate('player_profile', ['playerId' => $playerId]),
            'level' => $level,
            'rating' => $rating,
        ];
    }

    /**
     * `stripChangesAtMs`: the next moment the strip's people may change by the clock alone (another round's start comes near) -
     * the page reads again then (people.js); null while nobody but the own team may be on it
     *
     * `cameraHostsOnly`: the round until whose end nobody but the hosts sees this person's own camera (AdvanceCamera) -
     * told to them alone, null for everybody else
     *
     * `camerasAfterRound` (only when it is so): the link's round is without the box picture and not over, so the page has nobody's
     * table to show yet and says why (LoungeAccess::roundsKeepingCameras())
     *
     * `callsAnswered`, `callsShown` (only in a round that shows cameras while people puzzle): whether this person, or their pair
     * or team, answered the question, and whether other puzzlers see them while they puzzle. Not why: a yes that does not count
     * because a team mate withdrew looks like that, and nobody is told who
     *
     * `asOfMs`: as of when the strip's people are true - the oldest of what they are worked out from, the cached directory
     * and the boards that say who is done (ApiPeopleController sends it as the answer's age)
     *
     * @return array{people: list<OnlinePerson>, hosts: list<OnlineHost>, self: string, cameraHostsOnly: null|string, camerasAfterRound?: true, callsAnswered?: bool, callsShown?: bool, stripChangesAtMs: null|int, asOfMs: int}
     */
    public function forParticipant(OnlineAccessContext $access): array
    {
        // First: what is read below is as new or newer
        $directoryAsOfMs = $this->directory->builtAtMs($access->competition->id->toString());
        $viewer = $access->participant->player?->id->toString();
        $self = strtolower($access->participant->id->toString());
        // One statement for the viewer's blocks both ways, their allow lists and follows - read once for the whole answer
        $relations = $viewer === null ? self::NO_RELATIONS : $this->getOnlinePeople->relationsOf(strtolower($viewer));

        // ... who blocked them among it: the strip (stripPeopleOf()) asks it from the same read, no statement more
        if ($viewer !== null) {
            $this->blockersOf[strtolower($viewer)] = $relations['blockers'];
        }

        $answer = $this->forViewer($access->competition->id->toString(), $access->round, $viewer === null ? null : strtolower($viewer), $relations);
        ['met' => $met, 'loungeCameras' => $loungeCameras, 'heard' => $heard] = $this->metBy($self, $access, [...$relations['blocked'], ...$relations['blockers']]);
        $day = $access->round === null ? null : $this->loungeDays->ofRound($access->round);
        $cameraOff = $this->cameraStaysOffAmong($access, $self, $day);
        ['people' => $strip, 'whilePuzzling' => $whilePuzzling, 'changesAtMs' => $stripChangesAtMs, 'boardsAsOfMs' => $boardsAsOfMs] = $this->stripPeopleOf($self, $access);
        $onTheBoard = $this->onTheBoardOf($access);
        $inTheLounge = $this->inTheLoungeOf($access, $day);
        $people = [];

        foreach ($answer['people'] as $person) {
            if (isset($met[$person['id']])) {
                $person = match ($strip[$person['id']] ?? null) {
                    null => $person,
                    false => [...$person, 'strip' => true],
                    true => [...$person, 'strip' => true, 'stripStays' => true],
                };

                if (isset($cameraOff[$person['id']])) {
                    // Drawn as anybody whose camera is off. While they talk the page needs their id to play them - then no
                    // connection of theirs is their camera, so it shows none (realtimekit_session.js `connectionOf`)
                    $people[] = isset($heard[$person['id']]) ? [...$person, 'cameraConnection' => null] : [...$person, 'video' => null];

                    continue;
                }

                if (isset($whilePuzzling[$person['id']])) {
                    $person['whilePuzzling'] = true;
                }

                // Only for whom the lounge shows this viewer: every other camera has no connection to go by
                $people[] = array_key_exists($person['id'], $loungeCameras) ? [...$person, 'cameraConnection' => $loungeCameras[$person['id']]] : $person;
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
            'cameraHostsOnly' => $this->loungeAccess->cameraStaysOffFor($access->participant),
            ...($this->camerasWaitForTheEnd($access, $day) ? ['camerasAfterRound' => true] : []),
            ...$this->ownAnswerAboutCalls($access, $self),
            'stripChangesAtMs' => $stripChangesAtMs,
            'asOfMs' => min($directoryAsOfMs, $boardsAsOfMs ?? $directoryAsOfMs),
        ];
    }

    private static function showsCalls(OnlineAccessContext $access): bool
    {
        return $access->onlineRound !== null && $access->onlineRound->callsWhilePuzzling !== OnlineCallsWhilePuzzling::Nobody;
    }

    /**
     * @return array{}|array{callsAnswered: bool, callsShown: bool}
     */
    private function ownAnswerAboutCalls(OnlineAccessContext $access, string $self): array
    {
        if ($access->round === null || !self::showsCalls($access)) {
            return [];
        }

        $roundId = strtolower($access->round->id->toString());
        $own = array_find($this->directory->of($access->competition->id->toString())['people'], static fn (array $row): bool => $row['id'] === $self);

        return [
            'callsAnswered' => isset($own['calls'][$roundId]),
            'callsShown' => $own !== null && OnlineCallsAnswers::isShown($own, $roundId),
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
    private function inTheLoungeOf(OnlineAccessContext $access, null|LoungeDay $day): array
    {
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
     * Whom the link's participant may meet in the video of the round: by participant id - and whose
     * lounge camera is among them, as which connection (loungeMetBy())
     *
     * @return array{met: array<string, true>, loungeCameras: array<string, null|string>, heard: array<string, true>} heard: who
     *                                                                                      has an open voice in the hall or
     *                                                                                      sits at the viewer's table (F3)
     * @param list<string> $blockedEitherWay player ids the viewer blocked or who blocked them - nobody at the viewer's
     *                                       table is met by it (a block counts both ways at a table)
     */
    private function metBy(string $self, OnlineAccessContext $access, array $blockedEitherWay = []): array
    {
        $met = [$self => true];
        $round = $access->round;

        if ($round === null) {
            return ['met' => $met, 'loungeCameras' => [], 'heard' => []];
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

        $heard = [];

        foreach ($this->getOnlinePeople->guestsOnAirOf($roundId) as $guest) {
            $met[$guest] = true;
            // On air they talk: whose camera stays off is still played
            $heard[$guest] = true;
        }

        // Heard by everybody in the hall (LiveVideoVoices) - by their number of the day (LiveVideoKeys::identityOf())
        $voices = $this->liveVideoVoiceRepository->voicesOf(LiveVideoScope::hall($round)->value);
        $day = LiveVideoScope::day($round);

        foreach ($people as $row) {
            if (isset($row['numbers'][$day]) && in_array($row['numbers'][$day], $voices, true)) {
                $heard[$row['id']] = true;
            }

            if (
                ($ownTeam !== null && ($row['teams'][$roundId] ?? null) === $ownTeam)
                || isset($heard[$row['id']])
                || ($seeEachOther && array_intersect($row['rounds'], $ownRounds) !== [])
            ) {
                $met[$row['id']] = true;
            }
        }

        // A camera the lounge of the link's day shows (F2, LoungeVenue - the cameras this viewer may see: nothing that might
        // show a puzzle they still solve today; their blocks are left out by forViewer() of this class): its picture needs
        // the video id - only for whom may be in the lounge now (somebody still solving meets nobody new by it: their
        // round's strip would show them)
        ['cameras' => $loungeCameras, 'tableMates' => $tableMates] = $this->loungeMetBy($self, $access, $round, $blockedEitherWay);

        foreach (array_keys($loungeCameras) as $id) {
            $met[$id] = true;
        }

        // The people at the viewer's lounge table (F3): the table's room plays and shows them by their video id - without it
        // the page knows nobody there and hears nobody (walks of 2026-12-20: 0 bytes at a table of two). Whom of them the page
        // hears or sees is still the venue's `me.table` (voices / cameras: blocks either way left out); a block of the
        // viewer's is missing here as everywhere (forViewer())
        foreach ($tableMates as $id) {
            $met[$id] = true;
            // Kept playable at the table: one whose camera stays off (AdvanceCamera) keeps the id, without a camera. Whether
            // they are in the table's room at all is the key's rule (the hall's: ApiTableVideoTokenController)
            $heard[$id] = true;
        }

        return ['met' => $met, 'loungeCameras' => $loungeCameras, 'heard' => $heard];
    }

    /**
     * The others of the event whose camera stays off: because of a round solved in advance (AdvanceCamera) - the same for
     * every viewer - or because their round is without the box picture and not over (LoungeAccess::roundsKeepingCameras()):
     * nobody sees their table, but their pair or team of that very round, whose table it is
     *
     * @return array<string, true> by participant id
     */
    private function cameraStaysOffAmong(OnlineAccessContext $access, string $self, null|LoungeDay $day): array
    {
        $off = [];
        $people = $this->directory->of($access->competition->id->toString())['people'];
        $keepingCameras = $day === null ? [] : $this->loungeAccess->roundsKeepingCameras($day);
        $ownTeams = array_find($people, static fn (array $row): bool => $row['id'] === $self)['teams'] ?? [];

        foreach ($people as $row) {
            if ($row['id'] === $self) {
                continue;
            }

            $keptBack = array_any(
                array_intersect($row['rounds'], $keepingCameras),
                static fn (string $roundId): bool => !isset($ownTeams[$roundId]) || ($row['teams'][$roundId] ?? null) !== $ownTeams[$roundId],
            );

            if ($keptBack || $this->advanceCamera->staysOffFor($row) !== null) {
                $off[$row['id']] = true;
            }
        }

        return $off;
    }

    /**
     * Would the page show the others of the link's round, were it not for the box picture they are without?
     */
    private function camerasWaitForTheEnd(OnlineAccessContext $access, null|LoungeDay $day): bool
    {
        return $day !== null
            && $access->round !== null
            && $access->onlineRound?->participantsSeeEachOther === true
            && $access->onlineRound->videoEnabled
            && in_array(strtolower($access->round->id->toString()), $this->loungeAccess->roundsKeepingCameras($day), true);
    }

    /**
     * Whom the strip of "other participants" on the link's page may show (compete_video.js hallPeople()): the rest of
     * their pair or team in the link's round and - only while its "Participants see each other" is on - whoever is entered
     * in the link's round. Never by a voice or a lounge camera: the strip shows a camera without asking the lounge, so a
     * solver of another round met in the lounge must not be on it (venue-parts.md §4 "As built: F2"). For the same reason
     * somebody of the link's round who is solving ANOTHER round of the day now (LoungeAccess::solvingRoundsAmong(): its
     * clock runs or starts within a minute) is left out until they are done there - never the own pair or team. Whose
     * camera stays off for a round solved in advance is marked like everybody else - one missing would say why
     * (cameraStaysOffAmong(): no video id, so there is nothing to show).
     *
     * The strip fails closed on the page (people.js onStrip()): when no newer answer comes, only whoever is marked true here
     * stays - the own pair or team and whoever solves the link's own round now; anybody else may have started another round.
     *
     * `whilePuzzling`: of them, whose camera the page may also show while the viewer puzzles - only in a round with the
     * setting (`callsWhilePuzzling`): the own pair or team, and who agreed to it (OnlineCallsAnswers). Who did not agree is
     * also off the strip while they puzzle themselves: only the hosts see them then, as the page told them.
     *
     * @return array{people: array<string, bool>, whilePuzzling: array<string, true>, changesAtMs: null|int, boardsAsOfMs: null|int} participant id => stays on an old answer
     */
    private function stripPeopleOf(string $self, OnlineAccessContext $access): array
    {
        $round = $access->round;

        if ($round === null) {
            return ['people' => [], 'whilePuzzling' => [], 'changesAtMs' => null, 'boardsAsOfMs' => null];
        }

        $roundId = strtolower($round->id->toString());
        $people = $this->directory->of($access->competition->id->toString())['people'];
        $ownTeam = null;

        foreach ($people as $row) {
            if ($row['id'] === $self) {
                $ownTeam = $row['teams'][$roundId] ?? null;
            }
        }

        $seeEachOther = $access->onlineRound?->participantsSeeEachOther === true;
        $showsCalls = self::showsCalls($access);
        $shown = [];
        $strip = [];
        $others = [];

        foreach ($people as $row) {
            if ($row['id'] === $self) {
                continue;
            }

            if ($ownTeam !== null && ($row['teams'][$roundId] ?? null) === $ownTeam) {
                $strip[$row['id']] = true;

                if ($showsCalls) {
                    $shown[$row['id']] = true;
                }
            } elseif ($seeEachOther && in_array($roundId, $row['rounds'], true)) {
                $others[] = $row['id'];

                if ($showsCalls && OnlineCallsAnswers::isShown($row, $roundId)) {
                    $shown[$row['id']] = true;
                }
            }
        }

        // A block works both ways on the strip, like a lounge camera (LoungeVenue::forViewer()): whom the viewer blocked is
        // not in `people` at all, whoever blocked the viewer is not put on it - with the rest of their pair or team, never
        // the viewer's own. One statement, only when somebody else could be on it
        $viewer = $access->participant->player?->id->toString();

        if ($others !== [] && $viewer !== null) {
            $blockers = $this->blockersOf(strtolower($viewer));
            $blockedBy = $blockers === [] ? [] : self::hiddenParticipants($people, $round, strtolower($viewer), $blockers);
            $others = array_values(array_filter($others, static fn (string $id): bool => !isset($blockedBy[$id])));
        }

        $day = $others === [] ? null : $this->loungeDays->ofRound($round);
        $boardsAsOfMs = $day === null ? null : $this->loungeAccess->boardsAsOfMs($day);
        $solving = $day === null ? [] : $this->loungeAccess->solvingRoundsAmong($day, $others);

        foreach ($others as $id) {
            $solvesThisRound = in_array($roundId, $solving[$id] ?? [], true);

            // Everybody of such a round is asked: who did not agree is seen by the hosts only while they puzzle
            if ($solvesThisRound && $showsCalls && !isset($shown[$id])) {
                continue;
            }

            if ($solvesThisRound || !isset($solving[$id])) {
                $strip[$id] = $solvesThisRound;
            }
        }

        return ['people' => $strip, 'whilePuzzling' => array_intersect_key($shown, $strip), 'changesAtMs' => $day === null ? null : $this->loungeAccess->nextChangeAt($day), 'boardsAsOfMs' => $boardsAsOfMs];
    }

    /**
     * Whose lounge camera the viewer may see, and as which connection (LoungeVenue) - on the strip too: it shows a person's
     * lounge camera from the device the lounge means, nobody else's
     *
     * The others at the table the viewer sits at now (F3, `tableMates`: LoungeVenue::tableOf(), the one read rule - their
     * seats count, the viewer's too; nobody while they knock) - both only while the viewer may be in the lounge, the
     * refusal asked once. Nobody blocked either way is a table mate (`$blockedEitherWay`: at a table a block counts both
     * ways - their id would let the page play them)
     *
     * @param list<string> $blockedEitherWay
     * @return array{cameras: array<string, null|string>, tableMates: list<string>}
     */
    private function loungeMetBy(string $self, OnlineAccessContext $access, CompetitionRound $round, array $blockedEitherWay = []): array
    {
        $loungeDay = $this->loungeDays->ofRound($round);

        if ($loungeDay === null) {
            return ['cameras' => [], 'tableMates' => []];
        }

        $key = $loungeDay->scope . '|' . $self;

        if (!isset($this->loungeMet[$key])) {
            $cameras = [];
            $tableMates = [];

            if ($this->loungeAccess->refusal($access, $loungeDay) === null) {
                $viewerPlayerId = $access->participant->player?->id->toString();

                // Blocks of the viewer are left out by this class; a camera of somebody who blocked them by forViewer()
                // (handed the blocks both ways, read with the viewer's relations - no statement more)
                foreach ($this->loungeVenue->forViewer($loungeDay, [], $self, $round, $viewerPlayerId, $blockedEitherWay)['cameras'] as $camera) {
                    $cameras[$camera['id']] = $camera['connection'];
                }

                $table = $this->loungeVenue->tableOf($loungeDay, $self, $blockedEitherWay, $round, $viewerPlayerId);

                if ($table !== null && $table['status'] === 'sitting') {
                    $tableMates = array_map(strval(...), array_keys($table['seats']));
                }
            }

            $this->loungeMet[$key] = ['cameras' => $cameras, 'tableMates' => $tableMates];
        }

        return $this->loungeMet[$key];
    }

    public function reset(): void
    {
        $this->loungeMet = [];
        $this->blockersOf = [];
    }

    /**
     * @return list<string>
     */
    private function blockersOf(string $viewer): array
    {
        return $this->blockersOf[$viewer] ??= $this->getOnlinePeople->blockersOf($viewer);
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
     * The public "Watch the stage" page of an event day (venue-parts.md §3 "As built: S"): the hosts by their video id and
     * the guests standing on the Stage now - nobody else's camera is ever named there. No participant id leaves: a guest is
     * `{id, video, name, country, avatar}` with `id` = the video id (people.js keys by it). `names` (participant id → the name shown) is for the server's own use - the
     * results the page shows are named by it, never sent as such.
     * - a guest or an entrant the viewer blocked, or who blocked the viewer, is missing (either way, as the lounge's
     *   cameras); a host keeps the one-way rule: missing only for whom the viewer blocked - a host speaks for the event;
     * - a private player has the name the official results show (the organiser's), a private host none;
     * - signed out (`$viewerPlayerId` null): what any visitor may see - no statement for relations.
     *
     * @param list<string> $guests participant ids standing on the Stage now (OnlineStageView's `guests`, server side)
     * @return array{people: list<array{id: string, video: string, name: string, country: null|string, avatar: null|string}>, hosts: list<OnlineHost>, names: array<string, string>}
     */
    public function forStageWatch(CompetitionRound $round, array $guests, null|string $viewerPlayerId): array
    {
        $competitionId = $round->competition->id->toString();
        $relations = $viewerPlayerId === null ? self::NO_RELATIONS : $this->getOnlinePeople->relationsOf($viewerPlayerId);
        $eitherWay = array_values(array_unique([...$relations['blocked'], ...$relations['blockers']]));
        // A public page reveals nobody, whoever is signed in: a private player keeps the organiser's name and no picture
        // also for the people she allowed (as the studio's watch page did - PrivateProfileCanaryTest)
        $relations['revealed'] = [];
        $answer = $this->forViewer($competitionId, $round, $viewerPlayerId, ['blocked' => $eitherWay] + $relations);
        $guests = array_map(strtolower(...), $guests);
        $people = [];
        $names = [];

        foreach ($answer['people'] as $person) {
            $names[strtolower($person['id'])] = $person['name'];

            if ($person['video'] !== null && in_array(strtolower($person['id']), $guests, true)) {
                $people[] = [
                    // people.js keys a person by an `id` - the video id here: no participant id leaves the event
                    'id' => $person['video'],
                    'video' => $person['video'],
                    'name' => $person['name'],
                    'country' => $person['country'],
                    'avatar' => $person['avatar'],
                ];
            }
        }

        return [
            'people' => $people,
            'hosts' => $this->hosts(
                $this->directory->of($competitionId),
                static fn (string $playerId): bool => $playerId === $viewerPlayerId,
                $relations['blocked'],
            ),
            'names' => $names,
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
                'following' => false,
                'card' => $row['playerId'] !== null && $row['isPrivate'] === false,
            ], $directory['people']),
            'hosts' => $this->hosts($directory, static fn (): bool => true, []),
        ];
    }

    /**
     * @param null|array{blocked: list<string>, revealed: list<string>, following: list<string>, blockers: list<string>} $relations
     *        already read for this viewer (null: read here)
     * @return OnlinePeopleAnswer
     */
    private function forViewer(string $competitionId, null|CompetitionRound $round, null|string $viewerPlayerId, null|array $relations = null): array
    {
        $directory = $this->directory->of($competitionId);
        $relations ??= $viewerPlayerId === null ? self::NO_RELATIONS : $this->getOnlinePeople->relationsOf($viewerPlayerId);
        $names = $this->getPublicParticipantNames->ofEvent($competitionId);
        $hidden = self::hiddenParticipants($directory['people'], $round, $viewerPlayerId, $relations['blocked']);
        $people = [];

        foreach ($directory['people'] as $row) {
            if (isset($hidden[$row['id']])) {
                continue;
            }

            // Nothing of a profile behind a name the organisers hid (hidden-names.md)
            $shown = $row['nameHidden'] === false && $row['playerId'] !== null
                && ($row['isPrivate'] === false || $row['playerId'] === $viewerPlayerId || in_array($row['playerId'], $relations['revealed'], true));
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
                $row['nameHidden'],
            );

            $people[] = [
                'id' => $row['id'],
                'name' => $entrant->playerName,
                'country' => $entrant->playerCountry?->name,
                'avatar' => $this->avatar($entrant->playerAvatar),
                'video' => $this->videoIdOf($row, $round),
                'following' => $shown && in_array($row['playerId'], $relations['following'], true),
                'card' => $shown,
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
        if ($this->liveVideoSettings->isAvailable() === false) {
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
        return $round === null ? null : ($row['numbers'][LiveVideoScope::day($round)] ?? null);
    }

    private function avatar(null|string $path): null|string
    {
        return $path === null ? null : $this->imageThumbnail->thumbnailUrl($path, self::AVATAR_PRESET);
    }

    /**
     * The Broadcast's program page (venue-parts.md §3 "As built: B", design stage-and-broadcast.md §7): no viewer - the
     * names a signed-out visitor sees (a private player masked as the official results mask them, also under a wall
     * camera), only of the participants the program may show (`$participantIds`: standing guests, the Live wall, the
     * results' top), never a card or a heart. `hosts` as everywhere: a private host without a name
     *
     * @param list<string> $participantIds
     * @return OnlinePeopleAnswer
     */
    public function forProgram(CompetitionRound $round, array $participantIds): array
    {
        $wanted = array_flip(array_map(strtolower(...), $participantIds));
        $answer = $this->forViewer($round->competition->id->toString(), $round, null);
        $people = [];

        foreach ($answer['people'] as $person) {
            if (isset($wanted[strtolower($person['id'])])) {
                $people[] = [...$person, 'following' => false, 'card' => false];
            }
        }

        return ['people' => $people, 'hosts' => $answer['hosts']];
    }
}
