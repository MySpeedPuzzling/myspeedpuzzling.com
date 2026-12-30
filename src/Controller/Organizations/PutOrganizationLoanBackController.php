<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Organizations;

use SpeedPuzzling\Web\Controller\OrganizationCollection\OrganizationCollectionController;
use SpeedPuzzling\Web\Exceptions\CanNotBePutBack;
use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleLentAgain;
use SpeedPuzzling\Web\Message\PutClubLoanBack;
use SpeedPuzzling\Web\Query\GetOrganization;
use SpeedPuzzling\Web\Services\OrganizationCollections\LentOutAnswer;
use SpeedPuzzling\Web\Services\OrganizationCollections\LoansDeskAccess;
use SpeedPuzzling\Web\Services\OrganizationCollections\ReturnedClubLoans;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Undo of "Returned" on the tab "Lent out" (docs/features/undo.md "The return of a club's loan"). What the loan was waits in the
 * session of whoever recorded the return.
 */
final class PutOrganizationLoanBackController extends AbstractController
{
    public function __construct(
        readonly private GetOrganization $getOrganization,
        readonly private LoansDeskAccess $loansDeskAccess,
        readonly private LentOutAnswer $lentOutAnswer,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws OrganizationNotFound
     */
    #[Route(
        path: '/{_locale}/organizations/{slug}/lending/{loanId}/put-back',
        name: 'organization_loan_put_back',
        requirements: ['loanId' => Requirement::UUID],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $slug, string $loanId): Response
    {
        $organization = $this->getOrganization->bySlug($slug);
        $desk = $this->loansDeskAccess->of($organization);
        $was = ReturnedClubLoans::find($request->getSession(), $loanId, $desk->playerId);

        if (
            $was === null
            || $was->organizationId !== $organization->id
            || UndoOffer::isFor($request, $desk->playerId) === false
            || $this->isCsrfTokenValid(OrganizationCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false
        ) {
            return $this->lentOutAnswer->notPutBack($request, $organization, $desk);
        }

        try {
            $this->messageBus->dispatch(new PutClubLoanBack($desk->playerId, $was));
        } catch (PuzzleLentAgain) {
            return $this->lentOutAnswer->lentAgain($request, $organization, $desk, $was);
        } catch (CanNotBePutBack) {
            return $this->lentOutAnswer->notPutBack($request, $organization, $desk);
        }

        ReturnedClubLoans::forget($request->getSession(), $was->loanId);

        return $this->lentOutAnswer->putBack($request, $organization, $desk, $was->loanId);
    }
}
