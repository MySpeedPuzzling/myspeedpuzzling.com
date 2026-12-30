<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Organizations;

use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Query\GetOrganization;
use SpeedPuzzling\Web\Query\GetOrganizationLoanHistory;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Services\OrganizationCollections\LoansDeskAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Who had one puzzle of an organization, behind "Lent 5 times" on its card (organization-collections.md O28). A window; the address
 * alone opens the same as a page.
 */
final class OrganizationPuzzleHistoryController extends AbstractController
{
    public function __construct(
        readonly private GetOrganization $getOrganization,
        readonly private GetOrganizationLoanHistory $getOrganizationLoanHistory,
        readonly private GetPuzzleOverview $getPuzzleOverview,
        readonly private LoansDeskAccess $loansDeskAccess,
        readonly private SecretPuzzleAccess $secretPuzzleAccess,
    ) {
    }

    /**
     * @throws OrganizationNotFound
     * @throws PuzzleNotFound
     */
    #[Route(
        path: '/{_locale}/organizations/{slug}/lending/history/{puzzleId}',
        name: 'organization_puzzle_history',
        requirements: ['puzzleId' => Requirement::UID_RFC4122],
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $slug, string $puzzleId): Response
    {
        $organization = $this->getOrganization->bySlug($slug);
        $desk = $this->loansDeskAccess->of($organization);
        $this->secretPuzzleAccess->assertVisible($puzzleId);

        $response = $this->render(
            $request->headers->get('Turbo-Frame') === 'modal-frame' ? 'organization_lending/puzzle_history_modal.html.twig' : 'organization_lending/puzzle_history.html.twig',
            [
                'organization' => $organization,
                'puzzle' => $this->getPuzzleOverview->byId($puzzleId),
                'history' => $this->getOrganizationLoanHistory->ofPuzzle($organization->id, $desk->librarianId, strtolower($puzzleId)),
            ],
        );
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
