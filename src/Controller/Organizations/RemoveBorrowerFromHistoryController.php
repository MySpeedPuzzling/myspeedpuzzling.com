<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Organizations;

use SpeedPuzzling\Web\Controller\OrganizationCollection\OrganizationCollectionController;
use SpeedPuzzling\Web\Exceptions\BorrowerStillHasPuzzle;
use SpeedPuzzling\Web\Exceptions\OrganizationNotFound;
use SpeedPuzzling\Web\Message\RemoveBorrowerFromHistory;
use SpeedPuzzling\Web\Query\GetOrganization;
use SpeedPuzzling\Web\Services\OrganizationCollections\LoansDeskAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Remove the name…" on the tab "History": the team, for a name that was typed (organization-collections.md O28)
 */
final class RemoveBorrowerFromHistoryController extends AbstractController
{
    public function __construct(
        readonly private GetOrganization $getOrganization,
        readonly private LoansDeskAccess $loansDeskAccess,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws OrganizationNotFound
     */
    #[Route(
        path: '/{_locale}/organizations/{slug}/lending/history/remove-name',
        name: 'organization_loan_history_remove_name',
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $slug): Response
    {
        $organization = $this->getOrganization->bySlug($slug);
        $desk = $this->loansDeskAccess->of($organization);

        // A librarian reads the history, the names in it are the team's
        if ($desk->isTeam() === false) {
            throw new OrganizationNotFound();
        }

        if ($this->isCsrfTokenValid(OrganizationCollectionController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $name = trim($request->request->getString('name'));

        try {
            $this->messageBus->dispatch(new RemoveBorrowerFromHistory($organization->id, $desk->playerId, $name));
            $this->addFlash('success', $this->translator->trans('organization_lending.history.name_removed'));
        } catch (BorrowerStillHasPuzzle) {
            $this->addFlash('warning', $this->translator->trans('organization_lending.history.still_has_puzzle', ['%name%' => $name]));
        }

        // The reader stays at the row they were at
        if ($request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('_refresh_in_place_stream.html.twig');
        }

        $collection = $desk->collectionOf($request->request->getString('collection'));
        $page = $request->request->getInt('page');

        return $this->redirectToRoute('organization_loan_history', [
            'slug' => $organization->slug,
            ...($collection !== null ? ['collection' => $collection->id] : []),
            ...($page > 1 ? ['page' => $page] : []),
        ], Response::HTTP_SEE_OTHER);
    }
}
