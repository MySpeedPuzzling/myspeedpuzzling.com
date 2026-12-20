<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineAdvance;

use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineResultRefused;
use SpeedPuzzling\Web\MessageHandler\AddOnlineResultToProfileHandler;
use SpeedPuzzling\Web\Repository\HiddenResultRepository;
use SpeedPuzzling\Web\Repository\OnlineProfileResultRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultConfirmation;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What became of a released recording on the player's profile, as far as "Was this your first try?" goes (venue-parts.md §7
 * "First try"). From the moment there is something to say the answer of the recording changes nothing any more - the result
 * itself is the place - so the page says what the result says now, read from it, instead of asking.
 */
final readonly class AdvanceRunOnProfile
{
    public const string FIRST = 'first';
    public const string NOT_FIRST = 'not_first';
    // Answered Yes, but a first try of this puzzle was recorded before
    public const string TAKEN = 'taken';
    // The player deleted it
    public const string GONE = 'gone';
    // The add said no for good
    public const string REFUSED = 'refused';
    // A pair's/team's, on somebody else's profile: the one thing said, whatever became of it there
    public const string TEAMMATES = 'teammates';

    public function __construct(
        private OnlineProfileResultRepository $profileResultRepository,
        private PuzzleSolvingTimeRepository $solvingTimeRepository,
        private HiddenResultRepository $hiddenResultRepository,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Null while nothing has gone to a profile yet (or it is tried again, or was taken off - the next one may be theirs): the
     * answer still counts. What the result says is told to its own player only: a pair's goes to one profile, and "deleted",
     * "a first try was recorded before" or a hidden one would tell the others about that player's results.
     *
     * @return null|array{says: string, url: null|string}
     */
    public function of(OnlineAdvanceRun $run, CompetitionParticipant $participant): null|array
    {
        if ($run->releasedAt === null) {
            return null;
        }

        try {
            $entryRef = OnlineResultConfirmation::entryRef($run->onlineEntry->entry)->toString();
        } catch (OnlineResultRefused) {
            return null;
        }

        $link = $this->profileResultRepository->ofEntry($run->onlineEntry->entry->round->id->toString(), $entryRef);

        if ($link === null || $link->status === OnlineProfileResultStatus::Removed) {
            return null;
        }

        if ($participant->player === null || $link->player->id->equals($participant->player->id) === false) {
            return ['says' => self::TEAMMATES, 'url' => null];
        }

        if ($link->status === OnlineProfileResultStatus::Refused) {
            return in_array($link->reason, AddOnlineResultToProfileHandler::WAITING_REFUSALS, true) ? null : ['says' => self::REFUSED, 'url' => null];
        }

        [$firstTry, $url] = $this->resultOf($link->timeId);

        if ($firstTry === null) {
            return ['says' => self::GONE, 'url' => null];
        }

        $taken = $link->reason === AddOnlineResultToProfileHandler::FIRST_TRY_TAKEN && $run->onlineEntry->resultFirstTry === true;

        return [
            'says' => $firstTry ? self::FIRST : ($taken ? self::TAKEN : self::NOT_FIRST),
            'url' => $url,
        ];
    }

    /**
     * The result as it is now - hidden until the puzzle is out, it waits in "Hidden for now" on the player's own profile
     *
     * @return array{null|bool, null|string}
     */
    private function resultOf(UuidInterface $timeId): array
    {
        $time = $this->solvingTimeRepository->findById($timeId);

        if ($time !== null) {
            return [$time->firstAttempt, $this->urlGenerator->generate('puzzle_result_detail', ['timeId' => $timeId->toString()])];
        }

        $payload = $this->hiddenResultRepository->find($timeId->toString())?->readablePayload();

        return $payload === null ? [null, null] : [$payload->firstAttempt, $this->urlGenerator->generate('my_profile', ['_fragment' => 'hidden-results'])];
    }
}
