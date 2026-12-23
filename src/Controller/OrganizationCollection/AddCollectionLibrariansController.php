<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use SpeedPuzzling\Web\Entity\CollectionLibrarian;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\FormData\ShareCollectionFormData;
use SpeedPuzzling\Web\FormType\ShareCollectionFormType;
use SpeedPuzzling\Web\Message\AddCollectionLibrarian;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Security\CollectionVoter;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The organization's team gives one of its collections librarians (organization-collections.md O23), from the form of
 * OrganizationCollectionController's page - always back to it.
 */
final class AddCollectionLibrariansController extends AbstractController
{
    public function __construct(
        readonly private CollectionRepository $collectionRepository,
        readonly private PlayerRepository $playerRepository,
        readonly private PrivateProfileAccess $privateProfileAccess,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: '/{_locale}/collection/{collectionId}/librarians/add',
        name: 'collection_librarians_add',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();
        $collection = $this->collectionRepository->get($collectionId);

        if ($player === null || $this->isGranted(CollectionVoter::GOVERN, $collection) === false) {
            throw new CollectionNotFound();
        }

        $data = new ShareCollectionFormData();
        $form = $this->createForm(ShareCollectionFormType::class, $data);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $added = [];
            $refused = [];

            foreach ($data->players as $librarianId) {
                try {
                    $this->messageBus->dispatch(new AddCollectionLibrarian($player->playerId, $collection->id->toString(), $librarianId));
                    $added[] = $this->nameOf($librarianId, $player->playerId);
                } catch (OrganizationCollectionNotPossible $refusal) {
                    // One sentence for each person on the team already - a full list is said once
                    $refused[] = $this->translator->trans('organization_collection.refused.' . $refusal->reason, [
                        '%limit%' => CollectionLibrarian::MAX_PER_COLLECTION,
                        '%name%' => $this->nameOf($librarianId, $player->playerId),
                    ]);
                }
            }

            foreach (array_unique($refused) as $sentence) {
                $this->addFlash('warning', $sentence);
            }

            if ($added !== []) {
                $this->addFlash('success', $this->translator->trans('organization_collection.librarians.added', ['%names%' => implode(', ', $added)]));
            }
        } else {
            foreach ($form->getErrors(true) as $error) {
                $this->addFlash('danger', $error->getMessage());

                break;
            }
        }

        return $this->redirectToRoute('organization_collection', ['collectionId' => $collection->id->toString()]);
    }

    /**
     * Somebody private to the team member is their #code, as next to the masked row of the list
     */
    private function nameOf(string $playerId, string $viewerId): string
    {
        $person = $this->playerRepository->get($playerId);
        $id = $person->id->toString();
        $isPrivate = $person->isPrivate && $id !== $viewerId && $this->privateProfileAccess->isRevealed($id) === false;

        return PlayerDisplayName::of($isPrivate ? null : $person->name, $person->code);
    }
}
