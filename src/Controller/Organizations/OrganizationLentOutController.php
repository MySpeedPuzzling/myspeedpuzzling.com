<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Organizations;

use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Query\GetOrganization;
use SpeedPuzzling\Web\Query\GetOrganizationAsks;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Services\OrganizationCollections\LoansDeskAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The tab "Lent out" of an organization's page "Lending" (docs/features/collections/organization-collections.md O27): everything
 * that is out over all its collections, the longest first. For the team, and for a librarian the loans of their collections.
 */
final class OrganizationLentOutController extends AbstractController
{
    public function __construct(
        readonly private GetOrganization $getOrganization,
        readonly private GetOrganizationAsks $getOrganizationAsks,
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private LoansDeskAccess $loansDeskAccess,
    ) {
    }

    /**
     * @throws OrganizationNotFound
     */
    #[Route(
        path: [
            'cs' => '/organizace/{slug}/pujcovani/pujcene',
            'en' => '/en/organizations/{slug}/lending/lent-out',
            'es' => '/es/organizaciones/{slug}/prestamos/prestados',
            'ja' => '/ja/団体/{slug}/lending/lent-out',
            'fr' => '/fr/organisations/{slug}/prets/en-cours',
            'de' => '/de/organisationen/{slug}/verleih/verliehen',
        ],
        name: 'organization_lent_out',
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $slug): Response
    {
        $organization = $this->getOrganization->bySlug($slug);
        $desk = $this->loansDeskAccess->of($organization);
        $chosen = $desk->collectionOf($request->query->getString('collection'));
        $lentOut = $this->getOrganizationCollectionLoans->everyOpen($organization->id, $desk->librarianId, collectionId: $chosen?->id);

        $response = $this->render('organization_lending/lent_out.html.twig', [
            'organization' => $organization,
            'desk' => $desk,
            'chosen' => $chosen,
            'lent_out' => $lentOut,
            // The numbers on the tabs; null = a librarian who answers no requests
            'waiting' => $this->getOrganizationAsks->waitingFor($organization->id, $desk->playerId, $desk->isTeam() === false),
            'total' => $chosen === null ? count($lentOut) : $this->getOrganizationCollectionLoans->countOpen($organization->id, $desk->librarianId),
        ]);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
