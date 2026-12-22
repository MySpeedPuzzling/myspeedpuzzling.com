<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\FindPuzzlesByScannedEan;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\GetScannedBarcodeMeaning;
use SpeedPuzzling\Web\Results\AddFormSameBoxState;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "It comes in one box with …" of a new puzzle in the add form, and "Add the next puzzle" after it
 * (docs/features/multi-box/README.md "The add form"). Beside the form like the artists (AddFormArtists): plain values
 * no form child knows, saved after the result by a step that never throws, a kill switch (BOXES_IN_ADD_FORM).
 *
 * What the player says is a suggestion - a moderator makes the box official.
 */
readonly final class AddFormSameBox
{
    public const string INPUT = 'same_box';
    public const string WITH = 'box_with';

    private const string SESSION_KEY = 'add_form_same_box';

    /** Puzzles remembered for "Add the next puzzle" - more than anybody adds in one sitting */
    private const int REMEMBERED = 30;

    public function __construct(
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private GetPuzzleOverview $getPuzzleOverview,
        private FindPuzzlesByScannedEan $findPuzzlesByScannedEan,
        private GetScannedBarcodeMeaning $getScannedBarcodeMeaning,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
        #[Autowire(param: 'boxesInAddForm')]
        private bool $enabled,
    ) {
    }

    /**
     * The line as the form opens with it, null = switched off
     */
    public function forForm(Request $request): null|AddFormSameBoxState
    {
        if ($this->enabled === false) {
            return null;
        }

        return new AddFormSameBoxState(
            with: $this->puzzleBefore($request),
            // "Add the next puzzle" comes with the answer, a refused save keeps what was ticked
            checked: $request->isMethod('POST')
                ? self::text($request, self::INPUT) === '1'
                : $request->query->getString(self::WITH) !== '',
        );
    }

    /**
     * The puzzle of the box added before this one: its brand, pieces and barcode open the form. Null for anything the
     * player may not see - the form then opens empty.
     */
    public function puzzleBefore(Request $request): null|PuzzleOverview
    {
        $puzzleId = $request->isMethod('POST') ? self::text($request, self::WITH) : $request->query->getString(self::WITH);

        if ($this->enabled === false || Uuid::isValid($puzzleId) === false) {
            return null;
        }

        try {
            if ($this->secretPuzzleAccess->isHiddenFromViewer($puzzleId, alsoWhileImageHidden: true)) {
                return null;
            }

            return $this->getPuzzleOverview->byId($puzzleId);
        } catch (PuzzleNotFound) {
            return null;
        }
    }

    /**
     * After the result (and the new puzzle) is saved. $newPuzzleId = the puzzle this submit created, null for an
     * existing one - then nothing happens. Never throws.
     *
     * @param list<string> $eans
     */
    public function saveSubmitted(Request $request, null|string $newPuzzleId, array $eans): void
    {
        if ($this->enabled === false || $newPuzzleId === null || self::text($request, self::INPUT) !== '1') {
            return;
        }

        try {
            $playerId = $this->retrieveLoggedUserProfile->getProfile()?->playerId;

            if ($playerId === null) {
                return;
            }

            $this->remember($request, $newPuzzleId);
            $others = array_values(array_diff($this->othersInTheBox($request, $eans, $newPuzzleId), [$newPuzzleId]));

            // "2 of 4" with nothing else of the box in the catalogue yet: the next puzzle brings the pair
            if ($others === []) {
                return;
            }

            try {
                $this->messageBus->dispatch(new SuggestPuzzleBox($playerId, [$newPuzzleId, ...$others]));
            } catch (HttpExceptionInterface $refusal) {
                // Known already, told apart by a moderator, still secret: the player's answer adds nothing, no issue
                $this->logger->info('The box of a new puzzle was not suggested', ['exception' => $refusal]);
            }
        } catch (\Throwable $exception) {
            try {
                $this->logger->warning('The box of a new puzzle from the add form could not be suggested', [
                    'puzzleId' => $newPuzzleId,
                    'exception' => $exception,
                ]);
            } catch (\Throwable) {
                // The result is saved - nothing about a box may get in its way
            }
        }
    }

    /**
     * Whether this browser just added the puzzle as one of a box - its result page then offers the next one
     */
    public function asksForNext(Request $request, string $puzzleId): bool
    {
        return $this->enabled
            && $request->hasPreviousSession()
            && in_array($puzzleId, self::remembered($request), true);
    }

    /**
     * @param list<string> $eans
     * @return list<string>
     */
    private function othersInTheBox(Request $request, array $eans, string $newPuzzleId): array
    {
        $before = $this->puzzleBefore($request);

        if ($before !== null) {
            return [$before->puzzleId];
        }

        foreach ($eans as $ean) {
            // The new puzzle carries the code by now - the question is what was said about the others
            $puzzles = array_values(array_filter(
                $this->findPuzzlesByScannedEan->byEan($ean)->puzzles,
                static fn (PuzzleOverview $puzzle): bool => $puzzle->puzzleId !== $newPuzzleId,
            ));
            $meaning = $this->getScannedBarcodeMeaning->of($ean, $puzzles);

            // The box the line named, also when the code is on a puzzle outside it as well
            if (count($meaning->boxes) === 1) {
                return $meaning->boxes[0]->puzzleIds();
            }

            // Separate boxes, or two of them: the code does not say which one, and nobody is asked again
            if ($meaning->toldApart || $meaning->boxes !== []) {
                continue;
            }

            if ($puzzles !== []) {
                return array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $puzzles);
            }
        }

        return [];
    }

    private function remember(Request $request, string $puzzleId): void
    {
        $request->getSession()->set(self::SESSION_KEY, array_slice(
            array_values(array_unique([...self::remembered($request), $puzzleId])),
            -self::REMEMBERED,
        ));
    }

    /**
     * @return list<string>
     */
    private static function remembered(Request $request): array
    {
        $remembered = $request->getSession()->get(self::SESSION_KEY);

        return is_array($remembered) ? array_values(array_filter($remembered, is_string(...))) : [];
    }

    private static function text(Request $request, string $name): string
    {
        $value = $request->request->all()[$name] ?? null;

        return is_string($value) ? $value : '';
    }
}
