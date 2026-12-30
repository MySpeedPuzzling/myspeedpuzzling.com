<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Organizations;

use SpeedPuzzling\Web\Controller\OrganizationCollection\OrganizationCollectionController;
use SpeedPuzzling\Web\Exceptions\LentPuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Message\ReturnLentPuzzle;
use SpeedPuzzling\Web\Query\GetOrganization;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Services\OrganizationCollections\LentOutAnswer;
use SpeedPuzzling\Web\Services\OrganizationCollections\LoansDeskAccess;
use SpeedPuzzling\Web\Services\OrganizationCollections\ReturnedClubLoans;
use SpeedPuzzling\Web\Value\ClubLoanAsItWas;
use SpeedPuzzling\Web\Value\UndoOffer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Returned" on the tab "Lent out": no question before it, the row stays with an Undo (organization-collections.md O27). The same
 * message as "Returned" on a card.
 */
final class ReturnOrganizationLoanController extends AbstractController
{
    public function __construct(
        readonly private GetOrganization $getOrganization,
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private LoansDeskAccess $loansDeskAccess,
        readonly private LentOutAnswer $lentOutAnswer,
        readonly private MessageBusInterface $messageBus,
        readonly private CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    /**
     * @throws OrganizationNotFound
     */
    #[Route(
        path: '/{_locale}/organizations/{slug}/lending/{loanId}/returned',
        name: 'organization_loan_returned',
        requirements: ['loanId' => Requirement::UUID],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $slug, string $loanId): Response
    {
        $organization = $this->getOrganization->bySlug($slug);
        $desk = $this->loansDeskAccess->of($organization);

        if ($this->isCsrfTokenValid(OrganizationCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        // Read first: the return deletes the loan. A loan the viewer may not record is not among them
        $row = $this->getOrganizationCollectionLoans->everyOpen($organization->id, $desk->librarianId, loanId: $loanId)[0] ?? null;

        try {
            $was = $row === null
                ? throw new LentPuzzleNotFound()
                : $this->messageBus->dispatch(new ReturnLentPuzzle($row->loan->loanId, $desk->playerId))->last(HandledStamp::class)?->getResult();
        } catch (LentPuzzleNotFound) {
            return $this->lentOutAnswer->gone($request, $organization, $desk, $loanId);
        }

        assert($was instanceof ClubLoanAsItWas);
        ReturnedClubLoans::remember($request->getSession(), $was);

        return $this->lentOutAnswer->returned($request, $organization, $desk, $row, new UndoOffer(
            $this->generateUrl('organization_loan_put_back', ['slug' => $organization->slug, 'loanId' => $was->loanId]),
            $desk->playerId,
            ['_token' => $this->csrfTokenManager->getToken(OrganizationCollectionController::CSRF_TOKEN_ID)->getValue()],
        ));
    }
}
