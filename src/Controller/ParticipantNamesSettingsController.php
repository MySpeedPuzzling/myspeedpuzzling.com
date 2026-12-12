<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\FormData\ParticipantNamesFormData;
use SpeedPuzzling\Web\FormType\ParticipantNamesFormType;
use SpeedPuzzling\Web\Message\ChangeParticipantNames;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Query\GetParticipantNamesSettings;
use SpeedPuzzling\Web\Security\CompetitionEditVoter;
use SpeedPuzzling\Web\Services\Standings\PublicStandingSnapshots;
use SpeedPuzzling\Web\Value\ParticipantNames\ParticipantNamesPreview;
use SpeedPuzzling\Web\Value\ParticipantNamesShown;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Names in public results" of one event (docs/features/competitions-management/participant-names-privacy.md): full
 * names, or "Jan M." after the event or always, and which word of the organiser's names is the last name - with a
 * preview of the event's own names. Every organiser of the event (COMPETITION_EDIT).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ParticipantNamesSettingsController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly GetParticipantNamesSettings $getParticipantNamesSettings,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly PublicStandingSnapshots $publicStandingSnapshots,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/jmena-ve-vysledcich/{competitionId}',
            'en' => '/en/names-in-results/{competitionId}',
            'es' => '/es/names-in-results/{competitionId}',
            'ja' => '/ja/names-in-results/{competitionId}',
            'fr' => '/fr/names-in-results/{competitionId}',
            'de' => '/de/names-in-results/{competitionId}',
        ],
        name: 'participant_names_settings',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        // Loaded before the access check: a missing event (a deleted draft) is 404, not 403
        $competition = $this->getCompetitionEvents->byId($competitionId);
        $this->denyAccessUnlessGranted(CompetitionEditVoter::COMPETITION_EDIT, $competitionId);

        $settings = $this->getParticipantNamesSettings->of($competitionId);

        $form = $this->createForm(
            ParticipantNamesFormType::class,
            ParticipantNamesFormData::fromStored($settings['shown'], $settings['order']),
            ['action' => $request->getRequestUri()],
        );
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();

            // An event without a date never ends - "after the event" would never shorten a name
            if ($data->toShown() === ParticipantNamesShown::ShortenedAfterEvent && $settings['dated'] === false) {
                $form->get('shown')->addError(new FormError($this->translator->trans('participant_names.needs_date')));
            } else {
                $this->messageBus->dispatch(new ChangeParticipantNames($competitionId, $data->toShown(), $data->toOrder()));
                // Committed: cached standings (and the leagues keyed by their generation) show the new names at once
                $this->publicStandingSnapshots->changed($competitionId);

                $this->addFlash('success', $this->translator->trans('participant_names.saved'));

                return $this->redirect($request->getRequestUri());
            }
        }

        // A refused form answers 422 (render() sets it when handed the form itself)
        return $this->render('participant_names_settings.html.twig', [
            'competition' => $competition,
            'form' => $form,
            'dated' => $settings['dated'],
            'preview' => ParticipantNamesPreview::of($settings['names']),
        ]);
    }
}
