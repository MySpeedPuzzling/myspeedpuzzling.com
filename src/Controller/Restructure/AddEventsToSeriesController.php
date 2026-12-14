<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Restructure;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\MoveEventsToSeries;
use SpeedPuzzling\Web\Query\GetMovableEvents;
use SpeedPuzzling\Web\Repository\CompetitionSeriesRepository;
use SpeedPuzzling\Web\Results\MovableEvent;
use SpeedPuzzling\Web\Security\CompetitionSeriesEditVoter;
use SpeedPuzzling\Web\Services\Restructuring\MoveRefusalText;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * "Add existing events" of a series (docs/features/organizations/README.md "Restructuring tools"): the organiser ticks the
 * one-time events that are its dates and they move together (MoveEventsToSeries - all or none). Offers only the events
 * the viewer may edit; a refusal comes back on the list (422) with the ticks as sent.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class AddEventsToSeriesController extends AbstractController
{
    public const string CSRF_TOKEN_PREFIX = 'add_events_to_series_';

    public function __construct(
        readonly private CompetitionSeriesRepository $competitionSeriesRepository,
        readonly private GetMovableEvents $getMovableEvents,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private MoveRefusalText $moveRefusalText,
    ) {
    }

    #[Route(
        path: '/{_locale}/add-events-to-series/{seriesId}',
        name: 'add_events_to_series',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'seriesId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $seriesId): Response
    {
        $series = $this->competitionSeriesRepository->get($seriesId);
        $this->denyAccessUnlessGranted(CompetitionSeriesEditVoter::COMPETITION_SERIES_EDIT, $seriesId);

        // The page is not linked from a rejected series
        if ($series->isRejected()) {
            throw $this->createNotFoundException();
        }

        $profile = $this->retrieveLoggedUserProfile->getProfile();
        assert($profile !== null);

        $events = $this->getMovableEvents->forPlayer($profile->playerId);
        $selected = [];
        $error = null;

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_PREFIX . $seriesId, $request->request->getString('_token')) === false) {
                throw $this->createAccessDeniedException();
            }

            $sent = $request->request->all('selected');
            // Only what the list offers - an event moved or deleted meanwhile is simply no longer on it
            $selected = array_values(array_filter(
                array_map(static fn (MovableEvent $event): string => $event->competitionId, $events),
                static fn (string $id): bool => in_array($id, $sent, true),
            ));

            if ($selected === []) {
                $error = $this->translator->trans('restructure.add_events.none_selected');
            } else {
                try {
                    $this->messageBus->dispatch(new MoveEventsToSeries(
                        competitionIds: $selected,
                        targetSeriesId: $seriesId,
                        actingPlayerId: $profile->playerId,
                    ));

                    $this->addFlash('success', $this->translator->trans('restructure.add_events.flash.moved', ['%count%' => count($selected)]));

                    return $this->redirectToRoute('manage_competition_series', ['seriesId' => $seriesId], Response::HTTP_SEE_OTHER);
                } catch (Throwable $failure) {
                    $error = $this->moveRefusalText->of($failure) ?? throw $failure;
                }
            }
        }

        return $this->render('restructure/add_events_to_series.html.twig', [
            'series' => $series,
            'events' => $events,
            'selected' => $selected,
            'error' => $error,
            'csrf_token_id' => self::CSRF_TOKEN_PREFIX . $seriesId,
        ], new Response(status: $error !== null ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
