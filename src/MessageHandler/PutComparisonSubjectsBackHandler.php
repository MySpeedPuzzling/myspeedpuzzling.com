<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\ComparisonSubject;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzlingTeamNotFound;
use SpeedPuzzling\Web\Message\PutComparisonSubjectsBack;
use SpeedPuzzling\Web\Repository\ComparisonSubjectRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzlingTeamRepository;
use SpeedPuzzling\Web\Services\ComparisonSubjectVisibility;
use SpeedPuzzling\Web\Services\PeopleWhoComeBack;
use SpeedPuzzling\Web\Value\ComparisonSubjectBack;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Undo in the comparison (docs/features/undo.md "People"): whoever left the line-up stands in their old place again - it is
 * sorted by the day and the id. All of them or none; everything is checked before anything is changed. It is not an add: the owner
 * does not come along, nobody is swapped out.
 */
#[AsMessageHandler]
readonly final class PutComparisonSubjectsBackHandler
{
    public function __construct(
        private ComparisonSubjectRepository $comparisonSubjectRepository,
        private PlayerRepository $playerRepository,
        private PuzzlingTeamRepository $puzzlingTeamRepository,
        private ComparisonSubjectVisibility $comparisonSubjectVisibility,
        private PeopleWhoComeBack $peopleWhoComeBack,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzlingTeamNotFound
     * @throws CanNotBePutBack
     */
    public function __invoke(PutComparisonSubjectsBack $message): void
    {
        $owner = $this->playerRepository->get($message->playerId);
        $lineUps = $this->comparisonSubjectRepository->listByOwner($owner);
        $missing = [];

        foreach ($message->subjects as $subject) {
            // Undo tapped twice, or added again somewhere else
            if (array_any($lineUps, static fn (ComparisonSubject $row): bool => $row->ref()->equals($subject->ref)) === false) {
                $missing[$subject->ref->toString()] = $subject;
            }
        }

        if ($missing === []) {
            return;
        }

        $refs = array_values(array_map(static fn (ComparisonSubjectBack $subject) => $subject->ref, $missing));
        $kind = $this->comparisonSubjectVisibility->availableKind($message->playerId, $refs[0]);

        if ($kind === null) {
            throw new CanNotBePutBack();
        }

        $lineUp = array_filter($lineUps, static fn (ComparisonSubject $row): bool => $row->kind() === $kind);

        if ($this->peopleWhoComeBack->toComparison($message->playerId, $kind, $refs, count($lineUp) + count($missing)) === false) {
            throw new CanNotBePutBack();
        }

        $subjects = array_map(
            fn (ComparisonSubjectBack $subject) => $subject->ref->isPlayer()
                ? $this->playerRepository->get($subject->ref->id)
                : $this->puzzlingTeamRepository->get($subject->ref->id),
            $missing,
        );

        foreach ($missing as $key => $subject) {
            $id = $this->comparisonSubjectRepository->freeId($subject->rowId);
            $addedAt = min($subject->addedAt, $this->clock->now());
            $who = $subjects[$key];

            $this->comparisonSubjectRepository->save($who instanceof Player
                ? ComparisonSubject::ofPlayer($id, $owner, $who, $addedAt)
                : ComparisonSubject::ofTeam($id, $owner, $who, $addedAt));
        }
    }
}
