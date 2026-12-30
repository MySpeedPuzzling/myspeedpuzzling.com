<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OrganizationCollection;

use Closure;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Entity\Organization;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Message\AttachCollectionToOrganization;
use SpeedPuzzling\Web\Message\DetachCollectionFromOrganization;
use SpeedPuzzling\Web\Message\HandOverOrganizationCollection;
use SpeedPuzzling\Web\Message\LetLibrariansAnswerRequests;
use SpeedPuzzling\Web\Message\ShowCollectionToFollowers;
use SpeedPuzzling\Web\Query\GetOrganizationCollectionLoans;
use SpeedPuzzling\Web\Query\GetOrganizations;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use SpeedPuzzling\Web\Entity\CollectionLibrarian;
use SpeedPuzzling\Web\FormData\ShareCollectionFormData;
use SpeedPuzzling\Web\FormType\ShareCollectionFormType;
use SpeedPuzzling\Web\Query\GetCollectionLibrarians;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Belongs to an organization" (docs/features/collections/organization-collections.md, decision 6): the holder attaches
 * their collection to an organization whose team they are on; the team chooses its librarians (O23), detaches it or hands
 * it over to another team member. Free (O11). The page asks first and says what moves; the handlers check everything again.
 */
final class OrganizationCollectionController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'organization_collection';

    public function __construct(
        readonly private CollectionRepository $collectionRepository,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CollectionAccess $collectionAccess,
        readonly private GetOrganizations $getOrganizations,
        readonly private GetOrganizationCollectionLoans $getOrganizationCollectionLoans,
        readonly private GetCollectionLibrarians $getCollectionLibrarians,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws CollectionNotFound
     */
    #[Route(
        path: [
            'cs' => '/kolekce/{collectionId}/organizace',
            'en' => '/en/collection/{collectionId}/organization',
            'es' => '/es/coleccion/{collectionId}/organizacion',
            'ja' => '/ja/collection/{collectionId}/organization',
            'fr' => '/fr/collection/{collectionId}/organisation',
            'de' => '/de/sammlung/{collectionId}/organisation',
        ],
        name: 'organization_collection',
        methods: ['GET', 'POST'],
    )]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request, string $collectionId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        $collection = $this->collectionRepository->get($collectionId);
        $collectionId = $collection->id->toString();
        $organization = $collection->organization;
        $isHolder = $collection->player->id->toString() === $player->playerId;

        // Not attached: the holder's page. Attached: the team's. Anybody else: it is not there
        if (
            ($organization === null && $isHolder === false)
            || ($organization !== null && $this->collectionAccess->isTeam($organization->id->toString()) === false)
        ) {
            throw new CollectionNotFound();
        }

        if ($request->isMethod('POST')) {
            return $this->act($request, $collection, $player->playerId);
        }

        if ($organization === null) {
            $choices = $this->getOrganizations->choicesForPlayer($player->playerId);
            $moving = [];

            foreach ($choices as $choice) {
                $moving[$choice->id] = count($this->getOrganizationCollectionLoans->movingOnAttach($collectionId, $player->playerId, $choice->id));
            }

            return $this->render('organization_collection/attach.html.twig', [
                'collection' => $collection,
                'choices' => $choices,
                'counts_as_mine' => $collection->type === CollectionType::Owned,
                'loans_moving' => $moving,
                'listings' => $this->getOrganizationCollectionLoans->listingsAmong($collectionId, $player->playerId),
            ]);
        }

        $organizationId = $organization->id->toString();
        $holderId = $collection->player->id->toString();

        return $this->render('organization_collection/manage.html.twig', [
            'collection' => $collection,
            'organization' => $organization,
            'is_holder' => $isHolder,
            'holder_name' => PlayerDisplayName::of($collection->player->name, $collection->player->code),
            'team' => $this->teamChoices($organization, $holderId),
            'librarians' => $this->getCollectionLibrarians->ofCollection($collectionId),
            'librarians_limit' => CollectionLibrarian::MAX_PER_COLLECTION,
            'librarians_form' => $this->createForm(ShareCollectionFormType::class, new ShareCollectionFormData()),
            'loans_going_back' => count($this->getOrganizationCollectionLoans->movingOnDetach($collectionId, $organizationId, $holderId)),
            'loans_blocking' => $this->getOrganizationCollectionLoans->blockingDetach($collectionId, $organizationId, $holderId),
        ]);
    }

    private function act(Request $request, Collection $collection, string $playerId): Response
    {
        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $collectionId = $collection->id->toString();
        $action = $request->request->getString('action');
        // Read before the handler changes the entity: a detached collection has no organization any more
        $organizationSlug = $collection->organization?->slug;

        if ($action === 'followers') {
            return $this->saveSwitch($request, $collectionId, fn () => $this->messageBus->dispatch(new ShowCollectionToFollowers($playerId, $collectionId, $request->request->getBoolean('shownToFollowers'))));
        }

        if ($action === 'librarians_answer') {
            return $this->saveSwitch($request, $collectionId, fn () => $this->messageBus->dispatch(new LetLibrariansAnswerRequests($playerId, $collectionId, $request->request->getBoolean('librariansAnswerRequests'))));
        }

        if (in_array($action, ['attach', 'detach', 'hand_over'], true) === false) {
            return $this->redirectToRoute('organization_collection', ['collectionId' => $collectionId]);
        }

        try {
            // One dispatch per message, so what each handler may throw is known here
            if ($action === 'attach') {
                $this->messageBus->dispatch(new AttachCollectionToOrganization($playerId, $collectionId, $request->request->getString('organizationId')));
            } elseif ($action === 'detach') {
                $this->messageBus->dispatch(new DetachCollectionFromOrganization($playerId, $collectionId));
            } else {
                $this->messageBus->dispatch(new HandOverOrganizationCollection($playerId, $collectionId, $request->request->getString('newHolderId')));
            }
        } catch (OrganizationCollectionNotPossible $refusal) {
            // An HTTP exception: the bus hands it over unwrapped (UnwrapHttpExceptionMiddleware)
            $this->addFlash('warning', $this->translator->trans('organization_collection.refused.' . $refusal->reason));

            return $this->redirectToRoute('organization_collection', ['collectionId' => $collectionId]);
        }

        $this->addFlash('success', $this->translator->trans('organization_collection.flash.' . $action));

        // Detached, the collection is the holder's again - a team member who is not the holder goes back to the
        // organization's page it has just left
        if ($action === 'detach' && $collection->player->id->toString() !== $playerId) {
            return $organizationSlug !== null
                ? $this->redirectToRoute('organization_detail', ['slug' => $organizationSlug])
                : $this->redirectToRoute('my_profile');
        }

        return $this->redirectToRoute('collection_detail', ['collectionId' => $collectionId]);
    }

    /**
     * A switch saves as it is flipped (settings_autosave_controller.js), without the script with its button
     */
    private function saveSwitch(Request $request, string $collectionId, Closure $save): Response
    {
        $autosave = SettingsAutosave::isAskedBy($request);

        try {
            $save();
        } catch (OrganizationCollectionNotPossible $refusal) {
            if ($autosave) {
                return SettingsAutosave::answer(false);
            }

            $this->addFlash('warning', $this->translator->trans('organization_collection.refused.' . $refusal->reason));

            return $this->redirectToRoute('organization_collection', ['collectionId' => $collectionId]);
        }

        if ($autosave) {
            return SettingsAutosave::answer(true);
        }

        $this->addFlash('success', $this->translator->trans('settings.saved_flash'));

        return $this->redirectToRoute('organization_collection', ['collectionId' => $collectionId]);
    }

    /**
     * The team members who may hold the collection instead: creator first, then the maintainers - never the holder.
     *
     * @return array<string, string> player id => display name
     */
    private function teamChoices(Organization $organization, string $holderId): array
    {
        $members = [];

        foreach ([$organization->addedByPlayer, ...$organization->maintainers->toArray()] as $member) {
            if ($member instanceof Player && $member->id->toString() !== $holderId) {
                $members[$member->id->toString()] = PlayerDisplayName::of($member->name, $member->code);
            }
        }

        return $members;
    }
}
