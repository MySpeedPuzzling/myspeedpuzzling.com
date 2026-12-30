<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Organizations;

use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Query\GetOrganization;
use SpeedPuzzling\Web\Query\GetOrganizationAsks;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Query\GetOrganizationLoanHistory;
use SpeedPuzzling\Web\Services\OrganizationCollections\LoansDeskAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The tab "History" of an organization's page "Lending" (docs/features/collections/organization-collections.md O28): who had which
 * puzzle, from when to when. For the team, and for a librarian what was lent from their collections.
 */
final class OrganizationLoanHistoryController extends AbstractController
{
    public function __construct(
        readonly private GetOrganization $getOrganization,
        readonly private GetOrganizationAsks $getOrganizationAsks,
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private GetOrganizationLoanHistory $getOrganizationLoanHistory,
        readonly private LoansDeskAccess $loansDeskAccess,
    ) {
    }

    /**
     * @throws OrganizationNotFound
     */
    #[Route(
        path: [
            'cs' => '/organizace/{slug}/pujcovani/historie',
            'en' => '/en/organizations/{slug}/lending/history',
            'es' => '/es/organizaciones/{slug}/prestamos/historial',
            'ja' => '/ja/団体/{slug}/lending/history',
            'fr' => '/fr/organisations/{slug}/prets/historique',
            'de' => '/de/organisationen/{slug}/verleih/verlauf',
        ],
        name: 'organization_loan_history',
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $slug): Response
    {
        $organization = $this->getOrganization->bySlug($slug);
        $desk = $this->loansDeskAccess->of($organization);
        $chosen = $desk->collectionOf($request->query->getString('collection'));
        $page = max(1, $request->query->getInt('page', 1));
        $history = $this->getOrganizationLoanHistory->page($organization->id, $desk->librarianId, $chosen?->id, $page);

        // A page past the end (the list got shorter, a typed address): its first one
        if ($history->loans === [] && $page > 1) {
            return $this->redirectToRoute('organization_loan_history', ['slug' => $organization->slug, ...($chosen !== null ? ['collection' => $chosen->id] : [])]);
        }

        $response = $this->render('organization_lending/history.html.twig', [
            'organization' => $organization,
            'desk' => $desk,
            'chosen' => $chosen,
            'history' => $history,
            'page' => $page,
            'pages' => max(1, (int) ceil($history->total / GetOrganizationLoanHistory::PER_PAGE)),
            // The numbers on the other tabs
            'waiting' => $this->getOrganizationAsks->waitingFor($organization->id, $desk->playerId, $desk->isTeam() === false),
            'total' => $this->getOrganizationCollectionLoans->countOpen($organization->id, $desk->librarianId),
        ]);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
