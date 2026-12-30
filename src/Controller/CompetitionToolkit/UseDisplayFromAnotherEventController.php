<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\CompetitionToolkit;

use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Entity\CompetitionDisplay;
use SpeedPuzzling\Web\Exceptions\CompetitionDisplayLimitReached;
use SpeedPuzzling\Web\Exceptions\CompetitionDisplayNotFound;
use SpeedPuzzling\Web\Exceptions\DisplayPicturesNotCopied;
use SpeedPuzzling\Web\Message\CopyCompetitionDisplayToEvent;
use SpeedPuzzling\Web\Query\GetCompetitionDisplays;
use SpeedPuzzling\Web\Query\GetCompetitionEvents;
use SpeedPuzzling\Web\Results\CopiedCompetitionDisplay;
use SpeedPuzzling\Web\Security\CompetitionToolkitVoter;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayActions;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplaysPresence;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CopiedDisplayNotice;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Use a display from another event" (displays.md): a copy of the chosen display in this event, then straight into its
 * editor (303) with what to check in it. The voter is asked about both events: this one, and the one the display loaded
 * from the database belongs to - never an event id from the request.
 * "Use at another event" posts here too, with `from_display`: then the person comes from the other event, so the answers
 * name this one, and a refusal leads back to that page.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class UseDisplayFromAnotherEventController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionDisplays $getCompetitionDisplays,
        private readonly GetCompetitionEvents $getCompetitionEvents,
        private readonly MessageBusInterface $messageBus,
        private readonly TranslatorInterface $translator,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly CompetitionDisplaysPresence $displaysPresence,
        private readonly CopiedDisplayNotice $copiedDisplayNotice,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/sprava-obrazovek/{competitionId}/z-jine-udalosti',
            'en' => '/en/manage-displays/{competitionId}/from-another-event',
            'es' => '/es/manage-displays/{competitionId}/from-another-event',
            'ja' => '/ja/manage-displays/{competitionId}/from-another-event',
            'fr' => '/fr/manage-displays/{competitionId}/from-another-event',
            'de' => '/de/manage-displays/{competitionId}/from-another-event',
        ],
        name: 'use_display_from_another_event',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $competitionId): Response
    {
        $this->denyAccessUnlessGranted(CompetitionToolkitVoter::COMPETITION_TOOLKIT_MANAGE, $competitionId);

        if (!$this->isCsrfTokenValid(CompetitionDisplayActions::FROM_ANOTHER_EVENT_CSRF, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $sourceId = $request->request->getString('display');
        $copyId = $request->request->getString('copy');

        if (!Uuid::isValid($sourceId) || !Uuid::isValid($copyId)) {
            throw new CompetitionDisplayNotFound();
        }

        $source = $this->getCompetitionDisplays->byId($sourceId);
        $this->denyAccessUnlessGranted(CompetitionToolkitVoter::COMPETITION_TOOLKIT_MANAGE, $source->competitionId);

        $fromDisplay = $request->request->getBoolean('from_display');

        try {
            $copied = $this->messageBus->dispatch(new CopyCompetitionDisplayToEvent(
                sourceDisplayId: $source->id,
                targetCompetitionId: $competitionId,
                newDisplayId: Uuid::fromString($copyId),
                nameWhenTaken: $this->translator->trans('competition_display.copy_name', ['%name%' => $source->name]),
                showLiveResults: $request->request->getBoolean('live'),
                actorPlayerId: $this->retrieveLoggedUserProfile->getProfile()?->playerId,
            ))->last(HandledStamp::class)?->getResult();
        } catch (CompetitionDisplayLimitReached) {
            return $this->back($request, $competitionId, $source->id, $fromDisplay
                ? $this->translator->trans('competition_display.to_event.limit_reached', ['%event%' => $this->eventName($competitionId), '%max%' => CompetitionDisplay::MAX_PER_COMPETITION])
                : $this->translator->trans('competition_display.flash.limit_reached', ['%max%' => CompetitionDisplay::MAX_PER_COMPETITION]));
        } catch (DisplayPicturesNotCopied $e) {
            $this->logger->warning('The pictures of a display could not be copied to another event', ['exception' => $e]);

            return $this->back($request, $competitionId, $source->id, $this->translator->trans('competition_display.from_event.failed'));
        }

        // After the commit, as when a new display is added
        $this->displaysPresence->changed($competitionId);

        $added = $fromDisplay
            ? $this->translator->trans('competition_display.to_event.added', ['%name%' => $source->name, '%event%' => $this->eventName($competitionId)])
            : $this->translator->trans('competition_display.flash.added');

        if ($copied instanceof CopiedCompetitionDisplay && $copied->hasSomethingToCheck()) {
            $this->addFlash('stays', $this->copiedDisplayNotice->text($copied, $added));
        } else {
            $this->addFlash('success', $added);
        }

        return $this->redirectToRoute('edit_competition_display', ['displayId' => strtolower($copyId)], Response::HTTP_SEE_OTHER);
    }

    private function eventName(string $competitionId): string
    {
        return $this->getCompetitionEvents->byId($competitionId)->name;
    }

    private function back(Request $request, string $competitionId, string $sourceId, string $message): Response
    {
        $this->addFlash('danger', $message);

        if ($request->request->getBoolean('from_display')) {
            // The tick stays as it was
            return $this->redirectToRoute('competition_display_to_event', ['displayId' => $sourceId] + ($request->request->getBoolean('live') ? ['live' => 1] : []), Response::HTTP_SEE_OTHER);
        }

        return $this->redirect(
            ReturnUrl::tryFrom($request->request->getString('return'))->path
                ?? $this->generateUrl('competition_displays', ['competitionId' => $competitionId]),
            Response::HTTP_SEE_OTHER,
        );
    }
}
