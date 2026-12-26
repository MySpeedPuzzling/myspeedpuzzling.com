<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Controller\UndoRemoveComparisonSubjectController;
use SpeedPuzzling\Web\Results\ComparisonLineUpItem;
use SpeedPuzzling\Web\Value\ComparisonSubjectBack;
use SpeedPuzzling\Web\Value\ReturnUrl;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Undo for one or all of a comparison line-up (docs/features/undo.md "People"): on the compare page itself and after "Remove from
 * comparison" anywhere else.
 */
readonly final class ComparisonUndoOffer
{
    public function __construct(
        private PeopleWhoComeBack $peopleWhoComeBack,
        private UrlGeneratorInterface $urlGenerator,
        private CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    /**
     * @param list<ComparisonLineUpItem> $leaving of one kind
     * @param int $lineUpBefore how many the line-up had with them
     * @param null|ReturnUrl $returnUrl where Undo goes back to
     * @return null|UndoOffer null = somebody of them could not come back
     */
    public function of(string $playerId, array $leaving, int $lineUpBefore, null|ReturnUrl $returnUrl, bool $onComparePage = false): null|UndoOffer
    {
        if ($this->canComeBack($playerId, $leaving, $lineUpBefore) === false) {
            return null;
        }

        return new UndoOffer($this->urlGenerator->generate('comparison_remove_undo'), $playerId, [
            '_token' => $this->csrfTokenManager->getToken(UndoRemoveComparisonSubjectController::CSRF_TOKEN_ID)->getValue(),
            'subjects' => array_map(static fn (ComparisonLineUpItem $item): string => ComparisonSubjectBack::of($item)->toField(), $leaving),
            ...($onComparePage ? ['context' => UndoRemoveComparisonSubjectController::COMPARE_PAGE] : ['return' => $returnUrl->path ?? '']),
        ]);
    }

    /**
     * @param list<ComparisonLineUpItem> $leaving of one kind
     */
    public function canComeBack(string $playerId, array $leaving, int $lineUpBefore): bool
    {
        return $leaving !== [] && $this->peopleWhoComeBack->toComparison(
            $playerId,
            $leaving[0]->kind,
            array_map(static fn (ComparisonLineUpItem $item) => $item->ref, $leaving),
            $lineUpBefore,
        );
    }
}
