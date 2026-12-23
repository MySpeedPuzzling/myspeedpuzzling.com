<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxAlreadyKnown;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Query\GetPuzzleBoxAnswers;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxSuggestions;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SuggestPuzzleBoxHandler
{
    public function __construct(
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private PuzzleBoxSuggestions $suggestions,
        private GetPuzzleBoxAnswers $getPuzzleBoxAnswers,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
    ) {
    }

    /**
     * @return string The card's id
     *
     * @throws PlayerNotFound
     * @throws PuzzleNotFound
     * @throws PuzzleIsStillSecret
     * @throws PuzzleBoxAlreadyKnown
     * @throws InvalidPuzzleBox
     */
    public function __invoke(SuggestPuzzleBox $message): string
    {
        $player = $this->playerRepository->get($message->playerId);
        $puzzleIds = array_values(array_unique(array_map(strtolower(...), $message->puzzleIds)));

        if (count($puzzleIds) < 2 || count($puzzleIds) > PuzzleBox::MAX_PUZZLES) {
            throw new InvalidPuzzleBox(sprintf('Pick 2 to %d puzzles.', PuzzleBox::MAX_PUZZLES));
        }

        // Whoever may not see a secret puzzle does not learn it exists (404), its organisers wait for the reveal (409)
        foreach ($puzzleIds as $puzzleId) {
            $this->puzzleRepository->get($puzzleId);
            $this->secretPuzzleAccess->assertUsableBy($puzzleId, $message->playerId, alsoWhileImageHidden: true);

            if ($this->isPuzzleKeptSecret->byId($puzzleId)) {
                throw new PuzzleIsStillSecret($puzzleId);
            }
        }

        $boxName = $this->getPuzzleBoxAnswers->boxOfAll($puzzleIds);

        $isAnswered = $this->getPuzzleBoxAnswers->areSeparate($puzzleIds) || $this->getPuzzleBoxAnswers->areOnAnAnsweredCard($puzzleIds);

        if ($boxName !== null || ($isAnswered && $message->asModerator === false)) {
            throw new PuzzleBoxAlreadyKnown($boxName);
        }

        return $this->suggestions->suggest($puzzleIds, $message->source, $player)->id->toString();
    }
}
