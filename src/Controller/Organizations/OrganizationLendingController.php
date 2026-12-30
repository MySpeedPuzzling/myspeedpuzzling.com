<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Organizations;

use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Query\GetOrganization;
use SpeedPuzzling\Web\Query\GetOrganizationAsks;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Services\OrganizationCollections\LoansDeskAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Lending" of an organization (docs/features/collections/organization-collections.md O26): what people ask it for, in one
 * place for its whole team - to answer, to hand over, answered lately. A librarian whose collection lets them answer gets what is
 * asked for from it (O30). Anybody else, admins too, gets the 404 of an organization that is not there: the page tells who is on
 * the team, and who asks.
 */
final class OrganizationLendingController extends AbstractController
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
            'cs' => '/organizace/{slug}/pujcovani',
            'en' => '/en/organizations/{slug}/lending',
            'es' => '/es/organizaciones/{slug}/prestamos',
            'ja' => '/ja/団体/{slug}/lending',
            'fr' => '/fr/organisations/{slug}/prets',
            'de' => '/de/organisationen/{slug}/verleih',
        ],
        name: 'organization_lending',
        methods: ['GET'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(string $slug): Response
    {
        $organization = $this->getOrganization->bySlug($slug);
        $desk = $this->loansDeskAccess->of($organization);
        $asLibrarian = $desk->isTeam() === false;

        // Where the team answers alone, the page is not there for a librarian: the same 404 as for somebody who never was one
        if ($asLibrarian && $this->getOrganizationAsks->waitingFor($organization->id, $desk->playerId, asLibrarian: true) === null) {
            throw new OrganizationNotFound();
        }

        $asks = $this->getOrganizationAsks->shownOn($organization->id, $desk->playerId, $asLibrarian);
        $response = $this->render('organization_lending/page.html.twig', [
            'organization' => $organization,
            'desk' => $desk,
            'asks' => $asks,
            // As the number beside the links here counts them: requests, not puzzles
            'waiting' => count($asks->toAnswer),
            'total' => $asLibrarian
                ? $this->getOrganizationCollectionLoans->countOpen($organization->id, $desk->librarianId)
                : count($this->getOrganizationCollectionLoans->lentOut($organization->id)),
        ]);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
