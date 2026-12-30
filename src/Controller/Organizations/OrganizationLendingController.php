<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Organizations;

use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Query\GetOrganization;
use SpeedPuzzling\Web\Query\GetOrganizationAsks;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Services\CollectionAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Lending" of an organization (docs/features/collections/organization-collections.md O26): what people ask it for, in one
 * place for its whole team - to answer, to hand over, answered lately. Anybody else, admins and librarians too, gets the 404
 * of an organization that is not there: the page tells who is on the team, and who asks.
 */
final class OrganizationLendingController extends AbstractController
{
    public function __construct(
        readonly private GetOrganization $getOrganization,
        readonly private GetOrganizationAsks $getOrganizationAsks,
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private CollectionAccess $collectionAccess,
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
        $viewerId = $this->collectionAccess->viewerId();

        if ($viewerId === null || $this->collectionAccess->isTeam($organization->id) === false) {
            throw new OrganizationNotFound();
        }

        $asks = $this->getOrganizationAsks->forTeamMember($organization->id, $viewerId);
        $response = $this->render('organization_lending/page.html.twig', [
            'organization' => $organization,
            'asks' => $asks,
            // As the number beside the links here counts them: requests, not puzzles
            'waiting' => count($asks->toAnswer),
            'total' => count($this->getOrganizationCollectionLoans->lentOut($organization->id)),
        ]);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
