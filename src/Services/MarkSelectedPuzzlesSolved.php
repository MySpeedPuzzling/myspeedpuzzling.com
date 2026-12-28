<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\InvalidSolveDate;
use SpeedPuzzling\Web\Message\MarkPuzzlesSolved;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\MarkSolvedAttempt;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Value\MarkSolvedSelection;
use SpeedPuzzling\Web\Value\PuzzleSelection;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use SpeedPuzzling\Web\Value\SolveDate;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The one flow behind "Mark as solved…" of the collection pages' and the unsolved page's selection bar
 * (docs/features/collections/bulk-actions.md "Mark as solved"): the bar's post opens the modal (what would be
 * marked, the shared "When?"), the modal's own submit (`confirm`) marks them - or answers what is wrong with the date.
 */
readonly final class MarkSelectedPuzzlesSolved
{
    public function __construct(
        private GetUserPuzzleStatuses $getUserPuzzleStatuses,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
        private CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    /**
     * @param list<string> $puzzleIds
     * @throws AccessDeniedException a submit without a valid token
     */
    public function attempt(Request $request, PlayerProfile $player, array $puzzleIds): MarkSolvedAttempt
    {
        $selection = MarkSolvedSelection::of(
            $puzzleIds,
            $this->getUserPuzzleStatuses->byPlayerId($player->playerId),
            $this->secretPuzzleAccess->pendingRevealAmong($puzzleIds),
        );

        $year = mb_substr($request->request->getString('when_year'), 0, 4);
        $month = mb_substr($request->request->getString('when_month'), 0, 2);
        $day = mb_substr($request->request->getString('when_day'), 0, 2);

        $latestDay = SolveDate::latestDayOf($this->clock->now(), $player->timezone, $player->country);
        $latestYear = (int) $latestDay->format('Y');

        if ($request->request->getBoolean('confirm') === false || $selection->canMark() === false) {
            return new MarkSolvedAttempt($selection, $year, $month, $day, $latestYear);
        }

        if ($this->csrfTokenManager->isTokenValid(new CsrfToken(PuzzleSelection::CSRF_TOKEN_ID, $request->request->getString('_token'))) === false) {
            throw new AccessDeniedException('Invalid CSRF token.');
        }

        try {
            $when = SolveDate::fromParts($year, $month, $day, $latestDay);
        } catch (InvalidSolveDate $invalid) {
            return new MarkSolvedAttempt($selection, $year, $month, $day, $latestYear, error: $invalid->reason);
        }

        $outcome = $this->messageBus
            ->dispatch(new MarkPuzzlesSolved($player->playerId, $selection->toMark, $when))
            ->last(HandledStamp::class)
            ?->getResult();
        assert($outcome instanceof SelectedPuzzlesOutcome);

        $toast = $this->translator->trans('mark_solved.done', ['%count%' => $outcome->changed]);
        $alreadySolved = $selection->alreadySolved + $outcome->alreadyThere;

        if ($alreadySolved > 0) {
            $toast .= ' ' . $this->translator->trans('mark_solved.already_solved', ['%count%' => $alreadySolved]);
        }

        if ($selection->unavailable > 0) {
            $toast .= ' ' . $this->translator->trans('puzzle_selection.done.skipped', ['%count%' => $selection->unavailable]);
        }

        return new MarkSolvedAttempt($selection, $year, $month, $day, $latestYear, toast: $toast, outcome: $outcome);
    }
}
