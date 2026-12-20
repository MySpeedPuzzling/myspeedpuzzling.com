<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineRounds;

use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Exceptions\OnlineResultRefused;
use SpeedPuzzling\Web\MessageHandler\AddOnlineResultToProfileHandler;
use SpeedPuzzling\Web\Repository\OnlineEntryRepository;
use SpeedPuzzling\Web\Repository\OnlineProfileResultRepository;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What the profile row of the compete page shows (venue-parts.md §1 "As built: B", profile_panel.js) - the person's
 * own: the switch, what became of their result, the first-try answer and the photo that goes with it. The link is the
 * right; nothing of anybody else. `GET /api/compete/{token}/profile`.
 *
 * - `offered`: the row is proven to be an account's (CompetitionParticipant::isProvenToBeThePlayers()) - a guest or a
 *   name merely picked gets the sentence instead of the switch.
 * - `on`: the switch - never answered counts as on (Jan, 2026-12-18: "on at first, it goes to my profile by itself"),
 *   null only when not offered.
 * - `result`: what the profile has (OnlineProfileResult): `added` (+ its page), `hidden` (+ when it shows), `refused`
 *   (+ the reason), `waiting` (refused only for now - tried again at the reveal; the page says "on its way"), `removed`;
 *   null = nothing yet. On the profile of another member of the pair/team: `teammates` and nothing else, whatever became of
 *   it there (OnlineProfileResult::isTeammatesOf()) - no first try, no photo either: none of it is theirs to change.
 * - `photo`: the still that goes (or went) with the result, a 15-minute address of its object and the frame's bytes in
 *   it (a burst is one object) - only while the switch is on and the photo is not removed, and only for the one whose
 *   profile it goes to (OnlineProfileMembers::goesTo()).
 */
readonly final class OnlineProfileWindow
{
    private const string TEAMMATES = 'teammates';

    public function __construct(
        private OnlineProfileResultRepository $profileResultRepository,
        private OnlineEntryRepository $onlineEntryRepository,
        private OnlineProfileMembers $profileMembers,
        private OnlineResultPhotos $photos,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * @param null|CompetitionParticipantRound $earlier their own entry in the round the page still shows, when the link is at the
     *     next one already (README §5.4 "After a round")
     * @return array{offered: bool, on: null|bool, result: null|array{status: string, url: null|string, showsAtMs: null|int, reason: null|string}, firstTry: null|bool, photo: null|array{url: string, offset: null|int, length: null|int, kept: bool, public: bool}}
     */
    public function of(OnlineAccessContext $access, null|CompetitionParticipantRound $earlier = null): array
    {
        $entry = $earlier ?? $access->entry;
        $participant = $access->participant;
        $offered = $participant->isProvenToBeThePlayers() && $participant->player?->userId !== null;
        $answer = ['offered' => $offered, 'on' => $offered ? $participant->onlineResultToProfile ?? true : null, 'result' => null, 'firstTry' => null, 'photo' => null];

        if ($offered === false || $access->round === null || $entry === null) {
            return $answer;
        }

        try {
            $entryRef = OnlineResultConfirmation::entryRef($entry)->toString();
        } catch (OnlineResultRefused) {
            return $answer;
        }

        $link = $this->profileResultRepository->ofEntry($entry->round->id->toString(), $entryRef);
        $player = $participant->player;

        if ($link?->isTeammatesOf($player) === true) {
            $answer['result'] = ['status' => self::TEAMMATES, 'url' => null, 'showsAtMs' => null, 'reason' => null];

            return $answer;
        }

        if ($link !== null) {
            // Refused only for now (the hidden save's limits): on its way - tried again at the reveal
            $waiting = $link->status === OnlineProfileResultStatus::Refused && in_array($link->reason, AddOnlineResultToProfileHandler::WAITING_REFUSALS, true);
            $answer['result'] = [
                'status' => $waiting ? 'waiting' : $link->status->value,
                'url' => $link->status === OnlineProfileResultStatus::Added
                    ? $this->urlGenerator->generate('puzzle_result_detail', ['timeId' => $link->timeId->toString()])
                    : null,
                'showsAtMs' => $link->status === OnlineProfileResultStatus::Hidden && $link->revealsAt !== null ? $link->revealsAt->getTimestamp() * 1000 : null,
                'reason' => $link->status === OnlineProfileResultStatus::Refused && $waiting === false ? $link->reason : null,
            ];
        }

        $holder = OnlineEntryHolder::rowOf($entry);
        $onlineEntry = $holder !== null ? $this->onlineEntryRepository->ofEntry($holder->id->toString()) : null;

        if ($onlineEntry === null) {
            return $answer;
        }

        $answer['firstTry'] = $onlineEntry->resultFirstTry;

        if ($participant->onlineResultToProfile === false) {
            return $answer;
        }

        // Removed = gone from the window too (bringing it back is not built - venue-parts.md §1 "As built: B")
        $photoAnswers = $onlineEntry->photoAnswersOf($participant);
        $kept = $photoAnswers->isRemoved() === false;
        $theirs = ($link !== null && $link->status !== OnlineProfileResultStatus::Removed) || $this->profileMembers->goesTo($participant, $entry);
        $still = $kept && $theirs ? $this->photos->stillOf($onlineEntry, $holder->participant) : null;

        if ($still !== null) {
            $answer['photo'] = [
                'url' => $this->photos->addressOf($still),
                'offset' => $still->offset,
                'length' => $still->length,
                'kept' => $kept,
                'public' => $photoAnswers->public ?? $player->showNewResultPhotos,
            ];
        }

        return $answer;
    }
}
