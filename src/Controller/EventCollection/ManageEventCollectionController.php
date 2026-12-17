<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\EventCollection;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\EventCollectionPerson;
use SpeedPuzzling\Web\Exceptions\EventCollectionPeopleLimitReached;
use SpeedPuzzling\Web\FormData\EventCollectionFormData;
use SpeedPuzzling\Web\FormData\ShareCollectionFormData;
use SpeedPuzzling\Web\FormType\EventCollectionFormType;
use SpeedPuzzling\Web\FormType\ShareCollectionFormType;
use SpeedPuzzling\Web\Message\ChooseEventCollectionPeople;
use SpeedPuzzling\Web\Message\SaveEventCollection;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetCompetitionSeries;
use SpeedPuzzling\Web\Query\GetEventCollection;
use SpeedPuzzling\Web\Query\GetEventCollectionPeople;
use SpeedPuzzling\Web\Query\GetEventCollectionPuzzles;
use SpeedPuzzling\Web\Results\EventCollection\EventCollectionView;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Security\CompetitionSeriesEditVoter;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\EventCollectionAdders;
use SpeedPuzzling\Web\Value\EventCollectionHome;
use SpeedPuzzling\Web\Value\EventCollectionViewers;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The organiser's page of an event's or a series' collection (docs/features/collections/event-collections.md): the switch
 * with its two questions, and - once somebody has to be chosen - the people. Never a step of the wizard, off by default.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ManageEventCollectionController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetCompetitionSeries $getCompetitionSeries,
        private readonly GetEventCollection $getEventCollection,
        private readonly GetEventCollectionPeople $getEventCollectionPeople,
        private readonly GetEventCollectionPuzzles $getEventCollectionPuzzles,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni-puzzle-na-akci/{competitionId}',
            'en' => '/en/manage-event-puzzle-list/{competitionId}',
            'es' => '/es/manage-event-puzzle-list/{competitionId}',
            'ja' => '/ja/manage-event-puzzle-list/{competitionId}',
            'fr' => '/fr/manage-event-puzzle-list/{competitionId}',
            'de' => '/de/manage-event-puzzle-list/{competitionId}',
        ],
        name: 'manage_event_collection',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    #[Route(
        path: [
            'cs' => '/nastaveni-puzzle-serie/{seriesId}',
            'en' => '/en/manage-series-puzzle-list/{seriesId}',
            'es' => '/es/manage-series-puzzle-list/{seriesId}',
            'ja' => '/ja/manage-series-puzzle-list/{seriesId}',
            'fr' => '/fr/manage-series-puzzle-list/{seriesId}',
            'de' => '/de/manage-series-puzzle-list/{seriesId}',
        ],
        name: 'manage_series_collection',
        requirements: ['seriesId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, null|string $competitionId = null, null|string $seriesId = null): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        if ($seriesId !== null) {
            $isOnline = $this->getCompetitionSeries->byId($seriesId)->isOnline;
            $this->denyAccessUnlessGranted(CompetitionSeriesEditVoter::COMPETITION_SERIES_EDIT, $seriesId);
            $home = EventCollectionHome::series($seriesId);
        } else {
            $competitionId = (string) $competitionId;
            $event = $this->getCompetitionEvents->byId($competitionId);
            // An edition is online when its series is
            $isOnline = $event->seriesId !== null ? $this->getCompetitionSeries->byId($event->seriesId)->isOnline : $event->isOnline;
            $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);
            $home = EventCollectionHome::competition($competitionId);
        }

        $player = $this->retrieveLoggedUserProfile->getProfile() ?? throw $this->createAccessDeniedException();
        $collection = $this->getEventCollection->ofHome($home, $player->playerId);

        $form = $this->createForm(EventCollectionFormType::class, EventCollectionFormData::of($collection));
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            return $this->save($request, $form, $player, $home);
        }

        // The people are asked for only where an answer is "Chosen people"
        $choosesPeople = $collection !== null && $collection->enabled
            && ($collection->whoCanAdd === EventCollectionAdders::Chosen || $collection->whoCanSee === EventCollectionViewers::Chosen);
        $peopleForm = null;

        if ($choosesPeople) {
            $peopleForm = $this->createForm(ShareCollectionFormType::class, new ShareCollectionFormData());
            $peopleForm->handleRequest($request);

            if ($peopleForm->isSubmitted() && $peopleForm->isValid()) {
                return $this->choose($request, $peopleForm, $player, $collection);
            }
        }

        // A refused form answers 422 (render() sets it when handed the form itself)
        return $this->render('event_collection/manage.html.twig', [
            'home' => $home,
            'is_online' => $isOnline,
            'collection' => $collection,
            'form' => $form,
            'people_form' => $peopleForm,
            'people' => $choosesPeople ? $this->getEventCollectionPeople->of($collection->collectionId) : [],
            'people_limit' => EventCollectionPerson::MAX_PER_COLLECTION,
            'kept' => $collection !== null && $collection->enabled === false ? $this->getEventCollectionPuzzles->countKept($collection->collectionId) : 0,
            // A date without its own shows its series' - turning one on here takes its place on this date
            'series_collection' => $home->competitionId !== null && $collection?->enabled !== true
                ? $this->getEventCollection->shownOnEvent($home->competitionId, $player->playerId)
                : null,
        ]);
    }

    /**
     * @param FormInterface<EventCollectionFormData> $form
     */
    private function save(Request $request, FormInterface $form, PlayerProfile $player, EventCollectionHome $home): Response
    {
        $data = $form->getData();

        $this->messageBus->dispatch(new SaveEventCollection(
            playerId: $player->playerId,
            home: $home,
            enabled: $data->enabled,
            whoCanAdd: $data->whoCanAdd,
            whoCanSee: $data->whoCanSee,
        ));

        $choosesPeople = $data->enabled
            && ($data->whoCanAdd === EventCollectionAdders::Chosen || $data->whoCanSee === EventCollectionViewers::Chosen);
        $this->addFlash('success', $this->translator->trans('event_collection.settings.' . ($choosesPeople ? 'saved_choose' : ($data->enabled ? 'saved_on' : 'saved_off'))));

        return $this->redirect($request->getRequestUri(), Response::HTTP_SEE_OTHER);
    }

    /**
     * @param FormInterface<ShareCollectionFormData> $form
     */
    private function choose(Request $request, FormInterface $form, PlayerProfile $player, EventCollectionView $collection): Response
    {
        $data = $form->getData();

        try {
            $this->messageBus->dispatch(new ChooseEventCollectionPeople($player->playerId, $collection->collectionId, array_values($data->players)));
            $this->addFlash('success', $this->translator->trans('collection_sharing.added'));
        } catch (HandlerFailedException $exception) {
            if (!$exception->getPrevious() instanceof EventCollectionPeopleLimitReached) {
                throw $exception;
            }

            $this->addFlash('warning', $this->translator->trans('event_collection.people.limit', ['%count%' => EventCollectionPerson::MAX_PER_COLLECTION]));
        }

        return $this->redirect($request->getRequestUri(), Response::HTTP_SEE_OTHER);
    }
}
