<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Component;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\FormData\BorrowPuzzleFormData;
use SpeedPuzzling\Web\FormType\BorrowPuzzleFormType;
use SpeedPuzzling\Web\Query\GetBorrowedPuzzles;
use SpeedPuzzling\Web\Query\GetFavoritePlayers;
use SpeedPuzzling\Web\Results\BoxLoan;
use SpeedPuzzling\Web\Results\PlayerIdentification;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\WholeBoxLending;
use SpeedPuzzling\Web\Value\MultiscanAction;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Live Component for borrow puzzle form UI.
 * Provides favorite player selection. Nothing is checked while somebody types, only when the form is sent.
 * Form submission is handled by BorrowPuzzleController which returns Turbo Streams.
 */
#[AsLiveComponent]
final class BorrowPuzzleForm extends AbstractController
{
    use DefaultActionTrait;
    use ComponentWithFormTrait;

    #[LiveProp]
    public string $puzzleId = '';

    #[LiveProp]
    public string $context = 'detail';

    // The collection page the modal was opened from - its card is replaced after borrowing (context collection-detail)
    #[LiveProp]
    public string $collectionId = '';

    // The box picked in a refused form, or the one whose page the window was opened from (context box)
    // Writable: what is picked in the window is a field of this form (data-model in puzzle/_box_choice.html.twig)
    #[LiveProp(writable: true)]
    public string $boxId = '';

    /** @var null|list<BoxLoan> What the controller asked already. Null when the component draws itself again */
    public null|array $askedBoxLoans = null;

    /** @var null|list<BoxLoan> */
    private null|array $boxLoans = null;

    public function __construct(
        readonly private GetBorrowedPuzzles $getBorrowedPuzzles,
        readonly private GetFavoritePlayers $getFavoritePlayers,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private WholeBoxLending $wholeBoxLending,
    ) {
    }

    /**
     * @return array<PlayerIdentification>
     */
    public function getFavoritePlayers(): array
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return [];
        }

        try {
            return $this->getFavoritePlayers->forPlayerId($player->playerId);
        } catch (PlayerNotFound) {
            return [];
        }
    }

    /**
     * @return FormInterface<BorrowPuzzleFormData>
     */
    protected function instantiateForm(): FormInterface
    {
        $formData = new BorrowPuzzleFormData();

        return $this->createForm(BorrowPuzzleFormType::class, $formData);
    }

    /**
     * Nothing in this form is drawn anew when a field changes: the server would forget what the controller refused
     * ("Player not found"). The marks go with the field they belong to (refused_field_controller.js)
     */
    private function getDataModelValue(): string
    {
        return 'norender|*';
    }

    public function isLoggedIn(): bool
    {
        return $this->retrieveLoggedUserProfile->getProfile() !== null;
    }

    public function hasMembership(): bool
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        return $player !== null && $player->activeMembership;
    }

    public function isPuzzleAlreadyBorrowed(): bool
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return false;
        }

        return $this->getBorrowedPuzzles->isPuzzleBorrowedByHolder($player->playerId, $this->puzzleId);
    }

    /**
     * "Just this puzzle / The whole box" - asked for members only, the others see the glass
     *
     * @return list<BoxLoan>
     */
    public function getBoxLoans(): array
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || $this->hasMembership() === false) {
            return [];
        }

        return $this->boxLoans ??= $this->askedBoxLoans ?? $this->wholeBoxLending->offered(MultiscanAction::Borrow, $player->playerId, $this->puzzleId, $this->context);
    }

    public function getChosenLoan(): null|BoxLoan
    {
        return WholeBoxLending::chosen($this->getBoxLoans(), $this->boxId);
    }

    public function isNothingInBox(): bool
    {
        return $this->context === WholeBoxLending::FROM_BOX && $this->getChosenLoan()?->isPossible() !== true;
    }
}
