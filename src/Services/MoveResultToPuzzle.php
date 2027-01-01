<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\PuzzleAddMode;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The way of a result to another puzzle of the same box (docs/features/multi-box/README.md "A result on the wrong puzzle
 * of the box"): edit time with the puzzle list open, the add form for a puzzle we do not have yet, and back to edit time
 * with that puzzle chosen. It only leads there - the result moves when the player saves the edit, like any other.
 *
 * What was added waits in the session, not in the address: the page to come back to is then the very one the apps have
 * below the form, and they go back to it instead of laying a second one over it.
 */
readonly final class MoveResultToPuzzle
{
    /** `/en/edit-time/{timeId}?move=1`: the list of puzzles is open */
    public const string OPEN_PICKER = 'move';

    /** `/en/puzzle-add?…&move_result={timeId}&return=…`: the puzzle added there is for that result */
    public const string FOR_RESULT = 'move_result';

    private const string SESSION_KEY = 'move_result_to_puzzle';

    /** An edit opened again on another day starts with the result's own puzzle */
    private const int WAITS_SECONDS = 3600;

    public function __construct(
        private GetPuzzleOverview $getPuzzleOverview,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        #[Autowire(param: 'boxesInAddForm')]
        private bool $boxesInAddForm,
    ) {
    }

    public function opensPicker(Request $request): bool
    {
        return $request->isMethod('GET') && $request->query->getString(self::OPEN_PICKER) === '1';
    }

    /**
     * The add form for the puzzle that is missing in the list, filled in from the one it shares the box with. Null while
     * that one is secret for the player, or boxes are switched off in the form.
     */
    public function addMissingUrl(Request $editPage, string $timeId, string $puzzleId): null|string
    {
        if ($this->boxesInAddForm === false || $this->secretPuzzleAccess->isHiddenFromViewer($puzzleId, alsoWhileImageHidden: true)) {
            return null;
        }

        return $this->urlGenerator->generate('puzzle_add', [
            // No time is asked for: the result has one
            'mode' => PuzzleAddMode::Collection->value,
            AddFormSameBox::WITH => $puzzleId,
            self::FOR_RESULT => $timeId,
            'return' => $editPage->getRequestUri(),
        ]);
    }

    /**
     * Where the add form leads once the puzzle is there - null for every form opened in any other way
     */
    public function wayBack(Request $addForm): null|string
    {
        return $addForm->query->getString('mode') === PuzzleAddMode::Collection->value && Uuid::isValid($addForm->query->getString(self::FOR_RESULT))
            ? ReturnUrl::tryFrom($addForm->query->getString('return'))?->path
            : null;
    }

    /**
     * The add form saved the puzzle: it waits for its result
     */
    public function rememberAdded(Request $addForm, string $puzzleId): void
    {
        $addForm->getSession()->set(self::SESSION_KEY, [
            'timeId' => $addForm->query->getString(self::FOR_RESULT),
            'puzzleId' => $puzzleId,
            'page' => $this->wayBack($addForm),
            'until' => $this->clock->now()->getTimestamp() + self::WAITS_SECONDS,
        ]);
    }

    /**
     * The puzzle that was added for this result a moment ago - on the very page it was added from: the edit opened from
     * anywhere else starts with the result's own puzzle. Null when it is the puzzle the result stands on already
     */
    public function addedFor(Request $editPage, string $timeId, string $ownPuzzleId): null|PuzzleOverview
    {
        $added = $editPage->hasPreviousSession() ? $editPage->getSession()->get(self::SESSION_KEY) : null;

        if (
            is_array($added) === false
            || ($added['timeId'] ?? null) !== $timeId
            || ($added['until'] ?? 0) < $this->clock->now()->getTimestamp()
            || ($added['page'] ?? null) !== $editPage->getRequestUri()
            || is_string($added['puzzleId'] ?? null) === false
            || $added['puzzleId'] === $ownPuzzleId
            || $this->secretPuzzleAccess->isHiddenFromViewer($added['puzzleId'])
        ) {
            return null;
        }

        try {
            return $this->getPuzzleOverview->byId($added['puzzleId']);
        } catch (PuzzleNotFound) {
            return null;
        }
    }

    public function forget(Request $editPage, string $timeId): void
    {
        $added = $editPage->getSession()->get(self::SESSION_KEY);

        if (is_array($added) && ($added['timeId'] ?? null) === $timeId) {
            $editPage->getSession()->remove(self::SESSION_KEY);
        }
    }
}
